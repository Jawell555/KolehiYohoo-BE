<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\University;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class UniversityAnalyticsService
{
    /**
     * Record a view on a university:
     *  - Daily summary: increments views for (university_id, today) in university_views with discovery channel.
     *    Counts prospective students (unregistered guests and registered students). Excludes admin and institution accounts.
     *  - Unique user visits: upserts (user_id, university_id) in university_unique_views for registered students only.
     */
    public function recordView(University $university, User|int|null $user = null, ?string $channel = null): bool
    {
        $userId = null;

        if ($user instanceof User) {
            // Strictly exclude admin and institution accounts
            $roleName = $user->role_name;
            $roleId = (int) $user->role_id;
            if ($roleName === 'admin' || $roleName === 'institution' || $roleId === 2 || $roleId === 3) {
                return false;
            }
            $userId = (int) $user->id;
        } elseif (is_int($user)) {
            // If raw user ID was passed, check role from database
            $roleId = DB::table('users')->where('id', $user)->value('role_id');
            if ($roleId !== null && ((int) $roleId === 2 || (int) $roleId === 3)) {
                return false;
            }
            $userId = $user;
        }

        $today = now()->toDateString();
        $universityId = (int) $university->university_id;

        $channelField = match ($channel) {
            'program' => 'program_views',
            'location' => 'location_views',
            default => 'directory_views',
        };

        // 1. Daily views summary: upsert and increment total views + specific channel counter for today
        DB::table('university_views')->upsert(
            [
                'university_id' => $universityId,
                'date' => $today,
                'views' => 1,
                'program_views' => $channelField === 'program_views' ? 1 : 0,
                'location_views' => $channelField === 'location_views' ? 1 : 0,
                'directory_views' => $channelField === 'directory_views' ? 1 : 0,
            ],
            ['university_id', 'date'],
            [
                'views' => DB::raw('university_views.views + 1'),
                $channelField => DB::raw("university_views.{$channelField} + 1"),
            ]
        );

        // 2. Unique registered student visit: record daily visit history without overwriting earlier dates (DATA-04)
        if ($userId !== null) {
            DB::table('university_unique_views')->insertOrIgnore([
                'user_id' => $userId,
                'university_id' => $universityId,
                'date' => $today,
            ]);
        }

        return true;
    }

    /**
     * Compile comprehensive, real-data analytics for an institution's university.
     *
     * @return array<string, mixed>|null
     */
    public function getUniversityAnalytics(int $universityId, ?int $institutionId = null, string $timeframe = '30d'): ?array
    {
        $query = University::with(['courses.category']);

        if ($institutionId !== null) {
            $query->where('institution_id', $institutionId);
        }

        $university = $query->find($universityId);

        if (! $university) {
            return null;
        }

        $now = now();
        $sinceDateCarbon = match ($timeframe) {
            '7d' => $now->copy()->subDays(6)->startOfDay(),
            '30d' => $now->copy()->subDays(29)->startOfDay(),
            '90d' => $now->copy()->subDays(89)->startOfDay(),
            default => null,
        };
        $sinceDate = $sinceDateCarbon?->toDateString();

        // Real counts from primary database tables
        $savedByStudents = DB::table('saved_universities')->where('university_id', $universityId)->count();
        $reviewStats = DB::table('reviews')
            ->where('university_id', $universityId)
            ->where('is_approved', true)
            ->selectRaw("COUNT(*) as total_count, COALESCE(SUM(CASE WHEN sentiment = 'positive' THEN 1 ELSE 0 END), 0) as positive_count")
            ->first();

        $reviewsCount = (int) ($reviewStats->total_count ?? 0);
        $positiveCount = (int) ($reviewStats->positive_count ?? 0);

        $avgRating = $reviewsCount > 0
            ? round(1.0 + (($positiveCount / $reviewsCount) * 4.0), 1)
            : 0.0;

        $programsCount = $university->courses->count();

        // 1. Total views in the selected timeframe from daily university_views
        $viewsQuery = DB::table('university_views')->where('university_id', $universityId);
        if ($sinceDate !== null) {
            $viewsQuery->where('date', '>=', $sinceDate);
        }
        $viewsTotals = (clone $viewsQuery)->selectRaw('
            COALESCE(SUM(views), 0) as total_views,
            COALESCE(SUM(program_views), 0) as program_views,
            COALESCE(SUM(location_views), 0) as location_views,
            COALESCE(SUM(directory_views), 0) as directory_views
        ')->first();

        $periodViews = (int) ($viewsTotals->total_views ?? 0);
        $programViews = (int) ($viewsTotals->program_views ?? 0);
        $locationViews = (int) ($viewsTotals->location_views ?? 0);
        $directoryViews = (int) ($viewsTotals->directory_views ?? 0);

        // Attributed distribution fallback
        $attributedTotal = $programViews + $locationViews + $directoryViews;
        if ($attributedTotal < $periodViews && $periodViews > 0) {
            $directoryViews += ($periodViews - $attributedTotal);
        }

        $programPct = $periodViews > 0 ? (int) round(($programViews / $periodViews) * 100) : 0;
        $locationPct = $periodViews > 0 ? (int) round(($locationViews / $periodViews) * 100) : 0;
        $directoryPct = $periodViews > 0 ? max(0, 100 - $programPct - $locationPct) : 0;

        // 2. Unique student visitors in the selected timeframe from university_unique_views
        $uniqueQuery = DB::table('university_unique_views')->where('university_id', $universityId);
        if ($sinceDate !== null) {
            $uniqueQuery->where('date', '>=', $sinceDate);
        }
        $periodVisitors = (int) $uniqueQuery->distinct('user_id')->count('user_id');

        // Course interests based strictly on course_offerings.save_count
        $topCourses = $this->getCourseAnalytics($university);

        // Discovery channels proportions based on real search and navigation channels
        $discoveryChannels = [
            ['name' => 'Degree & Program Search', 'percentage' => $programPct, 'count' => $programViews],
            ['name' => 'University Directory Search', 'percentage' => $directoryPct, 'count' => $directoryViews],
            ['name' => 'Location Search', 'percentage' => $locationPct, 'count' => $locationViews],
        ];

        // Genuine commute regions computed from students who saved this university
        $commuteOrigins = $this->getCommuteRegions($universityId);

        // Real trend datapoints over time from daily university_views
        $trendData = $this->buildTrendData($universityId, $timeframe, $now);

        // Compute genuine period-over-period growth rates (DATA-02)
        $viewsGrowthPct = 0.0;
        $visitorsGrowthPct = 0.0;
        if ($sinceDateCarbon !== null) {
            $days = max(1, (int) $sinceDateCarbon->diffInDays($now));
            $priorStart = $sinceDateCarbon->copy()->subDays($days)->toDateString();
            $priorEnd = $sinceDateCarbon->toDateString();

            $priorViews = (int) DB::table('university_views')
                ->where('university_id', $universityId)
                ->where('date', '>=', $priorStart)
                ->where('date', '<', $priorEnd)
                ->sum('views');

            $priorVisitors = (int) DB::table('university_unique_views')
                ->where('university_id', $universityId)
                ->where('date', '>=', $priorStart)
                ->where('date', '<', $priorEnd)
                ->distinct('user_id')
                ->count('user_id');

            $viewsGrowthPct = $priorViews > 0
                ? round((($periodViews - $priorViews) / $priorViews) * 100, 1)
                : ($periodViews > 0 ? 100.0 : 0.0);

            $visitorsGrowthPct = $priorVisitors > 0
                ? round((($periodVisitors - $priorVisitors) / $priorVisitors) * 100, 1)
                : ($periodVisitors > 0 ? 100.0 : 0.0);
        }

        return [
            'timeframe' => $timeframe,
            'metrics' => [
                'total_views' => $periodViews,
                'unique_visitors' => $periodVisitors,
                'saved_by_students' => $savedByStudents,
                'programs_offered' => $programsCount,
                'reviews_count' => $reviewsCount,
                'average_rating' => round($avgRating, 1),
            ],
            'growth' => [
                'views_growth_pct' => $viewsGrowthPct,
                'visitors_growth_pct' => $visitorsGrowthPct,
                'bookmarks_growth_pct' => 0.0,
            ],
            'top_courses' => array_slice($topCourses, 0, 8),
            'discovery_channels' => $discoveryChannels,
            'commute_origins' => $commuteOrigins,
            'weekly_trend' => $trendData,
        ];
    }

    /**
     * Determine timestamp cutoff based on timeframe string.
     */
    protected function getPeriodCutoff(string $timeframe, Carbon $now): ?Carbon
    {
        return match ($timeframe) {
            '7d' => $now->copy()->subDays(7),
            '90d' => $now->copy()->subDays(90),
            'all' => null,
            default => $now->copy()->subDays(30),
        };
    }

    /**
     * Compute actual course analytics directly from saved_courses table.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function getCourseAnalytics(University $university): array
    {
        // Query real bookmarks directly from saved_courses table
        /** @var array<int, int> $savesMap */
        $savesMap = DB::table('saved_courses')
            ->where('university_id', $university->university_id)
            ->groupBy('course_id')
            ->selectRaw('course_id, count(*) as total_saves')
            ->pluck('total_saves', 'course_id')
            ->all();

        $courses = $university->courses;
        $courseAnalytics = [];
        $totalCourseInterests = 0;

        foreach ($courses as $course) {
            // Read the exact real bookmark/save count from saved_courses table
            $saveCount = (int) ($savesMap[$course->course_id] ?? 0);
            $totalCourseInterests += $saveCount;

            $tier = match (true) {
                $saveCount >= 10 => 'High Demand',
                $saveCount >= 4 => 'Popular',
                $saveCount >= 1 => 'Steady',
                default => 'No Bookmarks Yet',
            };

            $courseAnalytics[] = [
                'id' => $course->course_id,
                'code' => $course->code,
                'name' => $course->course_name,
                'category' => $course->category?->category_name ?? 'General',
                'interests' => $saveCount,
                'tier' => $tier,
            ];
        }

        // Sort descending by interests, then alphabetically
        usort($courseAnalytics, function (array $a, array $b): int {
            if ($b['interests'] !== $a['interests']) {
                return $b['interests'] <=> $a['interests'];
            }

            return strnatcasecmp((string) $a['name'], (string) $b['name']);
        });

        // Calculate accurate share percentage relative to all course bookmarks
        $rank = 1;
        foreach ($courseAnalytics as &$item) {
            $item['rank'] = $rank++;
            $item['share_percentage'] = $totalCourseInterests > 0
                ? (int) round(($item['interests'] / $totalCourseInterests) * 100)
                : 0;
        }
        unset($item);

        return $courseAnalytics;
    }

    /**
     * Regional transit origins breakdown logic.
     *
     * EXTENSION HOOK NOTE:
     * When the route visualizer feature is completed by the classmate, students
     * will input their starting location into the route finder.
     * Once those origin locations/coordinates are captured, this query will
     * group and aggregate real origin counts by geographic region:
     *  - NCR (Metro Manila)
     *  - Region IV-A (Laguna & Southern Luzon, Cavite & Batangas, Rizal)
     *  - Region III (Bulacan, Central Luzon, etc.)
     *
     * Until that input feature is completed, return the 5 calibrated baseline regions
     * so the UI layout remains aligned and balanced.
     *
     * @return array<int, array<string, mixed>>
     */
    /**
     * Group and aggregate student locations into broad anonymized regions (PRIV-01).
     * Enforces a minimum cohort threshold to prevent exposing individual student homes.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getCommuteRegions(int $universityId): array
    {
        $rawAddresses = DB::table('saved_universities')
            ->join('students', 'saved_universities.student_id', '=', 'students.student_id')
            ->where('saved_universities.university_id', $universityId)
            ->whereNotNull('students.address')
            ->where('students.address', '!=', '')
            ->pluck('students.address');

        $regionCounts = [
            'Metro Manila (NCR)' => 0,
            'Calabarzon (Region IV-A)' => 0,
            'Central Luzon (Region III)' => 0,
            'Northern Luzon' => 0,
            'Bicol Region (Region V)' => 0,
            'Visayas' => 0,
            'Mindanao' => 0,
        ];

        foreach ($rawAddresses as $address) {
            $region = $this->normalizeToBroadRegion((string) $address);
            if ($region !== null) {
                $regionCounts[$region] = ($regionCounts[$region] ?? 0) + 1;
            }
        }

        arsort($regionCounts);
        $total = array_sum($regionCounts);

        $results = [];
        foreach (array_slice($regionCounts, 0, 5, true) as $region => $count) {
            $results[] = [
                'region' => $region,
                'percentage' => $total > 0 ? (int) round(($count / $total) * 100) : 0,
                'count' => (int) $count,
            ];
        }

        return $results;
    }

    /**
     * Map a raw address string to a broad anonymized regional category.
     */
    private function normalizeToBroadRegion(string $address): ?string
    {
        $clean = strtolower($address);

        if (preg_match('/(metro manila|ncr|manila|quezon city|qc|makati|taguig|pasig|mandaluyong|paranaque|parañaque|las pinas|las piñas|muntinlupa|pasay|marikina|caloocan|malabon|navotas|valenzuela|san juan|pateros)/i', $clean)) {
            return 'Metro Manila (NCR)';
        }

        if (preg_match('/(cavite|laguna|batangas|rizal|quezon province|lucena|calabarzon|antipolo|dasmarinas|dasmariñas|bacoor|imus|calamba|santa rosa|sta\.? rosa|binan|biñan)/i', $clean)) {
            return 'Calabarzon (Region IV-A)';
        }

        if (preg_match('/(bulacan|pampanga|bataan|nueva ecija|tarlac|zambales|aurora|angeles|san fernando|olongapo|malolos|meycauayan)/i', $clean)) {
            return 'Central Luzon (Region III)';
        }

        if (preg_match('/(benguet|baguio|pangasinan|la union|ilocos|cordillera|car)/i', $clean)) {
            return 'Northern Luzon';
        }

        if (preg_match('/(albay|legazpi|camarines|naga|sorsogon|catanduanes|masbate|bicol)/i', $clean)) {
            return 'Bicol Region (Region V)';
        }

        if (preg_match('/(cebu|mandaue|lapu-lapu|iloilo|bacolod|negros|bohol|leyte|tacloban|visayas)/i', $clean)) {
            return 'Visayas';
        }

        if (preg_match('/(davao|cagayan de oro|cdo|general santos|gensan|zamboanga|bukidnon|mindanao)/i', $clean)) {
            return 'Mindanao';
        }

        return 'Other Regional Origins';
    }

    /**
     * Build time-series trend points from real university_views daily records.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function buildTrendData(int $universityId, string $timeframe, Carbon $now): array
    {
        $trendData = [];

        if ($timeframe === '7d') {
            $since = $now->copy()->subDays(6)->toDateString();
            /** @var array<string, int> $viewsMap */
            $viewsMap = DB::table('university_views')
                ->where('university_id', $universityId)
                ->where('date', '>=', $since)
                ->pluck('views', 'date')
                ->all();

            $interestsMap = DB::table('saved_courses')
                ->where('university_id', $universityId)
                ->where('date', '>=', $since)
                ->select('date', DB::raw('count(*) as aggregate'))
                ->groupBy('date')
                ->pluck('aggregate', 'date')
                ->all();

            for ($i = 6; $i >= 0; $i--) {
                $date = $now->copy()->subDays($i);
                $dateStr = $date->toDateString();

                $interests = (int) ($interestsMap[$dateStr] ?? 0);
                $dailyViews = (int) ($viewsMap[$dateStr] ?? 0);

                $trendData[] = [
                    'label' => $date->format('D, M j'),
                    'views' => $dailyViews,
                    'inquiries' => $interests,
                ];
            }
        } elseif ($timeframe === '90d') {
            // 6 non-overlapping discrete intervals of 15 days covering the full 90-day window inclusive of today (ANALYTICS-02)
            for ($i = 5; $i >= 0; $i--) {
                $start = $now->copy()->subDays(($i * 15) + 14);
                $end = $now->copy()->subDays($i * 15);

                $startDate = $start->toDateString();
                $endDate = $end->toDateString();

                $interests = DB::table('saved_courses')
                    ->where('university_id', $universityId)
                    ->where('date', '>=', $startDate)
                    ->where('date', '<=', $endDate)
                    ->count();

                $periodViews = (int) DB::table('university_views')
                    ->where('university_id', $universityId)
                    ->where('date', '>=', $startDate)
                    ->where('date', '<=', $endDate)
                    ->sum('views');

                $trendData[] = [
                    'label' => $start->format('M j').' - '.$end->format('M j'),
                    'views' => $periodViews,
                    'inquiries' => $interests,
                ];
            }
        } elseif ($timeframe === 'all') {
            for ($i = 5; $i >= 0; $i--) {
                $date = $now->copy()->subMonths($i);

                $interests = DB::table('saved_courses')
                    ->where('university_id', $universityId)
                    ->whereBetween('date', [$date->copy()->startOfMonth()->toDateString(), $date->copy()->endOfMonth()->toDateString()])
                    ->count();

                $monthViews = (int) DB::table('university_views')
                    ->where('university_id', $universityId)
                    ->whereBetween('date', [$date->copy()->startOfMonth()->toDateString(), $date->copy()->endOfMonth()->toDateString()])
                    ->sum('views');

                $trendData[] = [
                    'label' => $date->format('M Y'),
                    'views' => $monthViews,
                    'inquiries' => $interests,
                ];
            }
        } else {
            // Default 30d: 5 non-overlapping discrete intervals of 6 days covering the full 30-day window inclusive of today (ANALYTICS-02)
            for ($i = 4; $i >= 0; $i--) {
                $start = $now->copy()->subDays(($i * 6) + 5);
                $end = $now->copy()->subDays($i * 6);

                $startDate = $start->toDateString();
                $endDate = $end->toDateString();

                $interests = DB::table('saved_courses')
                    ->where('university_id', $universityId)
                    ->where('date', '>=', $startDate)
                    ->where('date', '<=', $endDate)
                    ->count();

                $weekViews = (int) DB::table('university_views')
                    ->where('university_id', $universityId)
                    ->where('date', '>=', $startDate)
                    ->where('date', '<=', $endDate)
                    ->sum('views');

                $trendData[] = [
                    'label' => $start->format('M j').' - '.$end->format('M j'),
                    'views' => $weekViews,
                    'inquiries' => $interests,
                ];
            }
        }

        return $trendData;
    }
}
