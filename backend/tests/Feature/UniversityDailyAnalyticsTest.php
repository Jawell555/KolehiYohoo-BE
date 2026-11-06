<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\University;
use App\Models\User;
use App\Services\UniversityAnalyticsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UniversityDailyAnalyticsTest extends TestCase
{
    use DatabaseTransactions;

    private University $university;

    private User $user;

    private UniversityAnalyticsService $analyticsService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->analyticsService = app(UniversityAnalyticsService::class);

        $this->university = University::create([
            'name' => 'Analytics Test University '.uniqid(),
            'is_approved' => true,
        ]);

        $this->user = User::create([
            'email' => 'analytics_user_'.uniqid().'@kolehiyoohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 1,
            'is_active' => true,
        ]);
    }

    public function test_record_view_aggregates_into_daily_views_row(): void
    {
        $today = now()->toDateString();
        $univId = (int) $this->university->university_id;

        // View 1
        $this->analyticsService->recordView($this->university, null);
        // View 2
        $this->analyticsService->recordView($this->university, null);

        $dailyRow = DB::table('university_views')
            ->where('university_id', $univId)
            ->where('date', $today)
            ->first();

        $this->assertNotNull($dailyRow);
        $this->assertSame(2, (int) $dailyRow->views);

        // Assert exactly 1 row exists for this university and date
        $rowsCount = DB::table('university_views')
            ->where('university_id', $univId)
            ->where('date', $today)
            ->count();
        $this->assertSame(1, $rowsCount);
    }

    public function test_record_view_stores_and_updates_unique_user_date(): void
    {
        $univId = (int) $this->university->university_id;
        $userId = (int) $this->user->id;
        $pastDate = now()->subDays(5)->toDateString();
        $today = now()->toDateString();

        // Simulate an initial visit 5 days ago
        DB::table('university_unique_views')->insert([
            'user_id' => $userId,
            'university_id' => $univId,
            'date' => $pastDate,
        ]);

        // User views again today
        $this->analyticsService->recordView($this->university, $userId);

        // Row count must remain 1 (no duplicate row)
        $count = DB::table('university_unique_views')
            ->where('user_id', $userId)
            ->where('university_id', $univId)
            ->count();
        $this->assertSame(1, $count);

        // Date must be updated to today
        $row = DB::table('university_unique_views')
            ->where('user_id', $userId)
            ->where('university_id', $univId)
            ->first();
        $this->assertSame($today, $row->date);
    }

    public function test_analytics_returns_real_aggregated_numbers_for_timeframe(): void
    {
        $univId = (int) $this->university->university_id;
        $today = now()->toDateString();
        $threeDaysAgo = now()->subDays(3)->toDateString();

        DB::table('university_views')->insert([
            ['university_id' => $univId, 'date' => $today, 'views' => 15],
            ['university_id' => $univId, 'date' => $threeDaysAgo, 'views' => 10],
        ]);

        DB::table('university_unique_views')->insert([
            'user_id' => $this->user->id,
            'university_id' => $univId,
            'date' => $today,
        ]);

        $analytics = $this->analyticsService->getUniversityAnalytics($univId, null, '7d');

        $this->assertNotNull($analytics);
        $this->assertSame(25, $analytics['metrics']['total_views']);
        $this->assertSame(1, $analytics['metrics']['unique_visitors']);
    }

    public function test_discovery_channels_track_real_search_methods(): void
    {
        $univId = (int) $this->university->university_id;

        // 2 program search views, 1 location search view, 1 directory view
        $this->analyticsService->recordView($this->university, null, 'program');
        $this->analyticsService->recordView($this->university, null, 'program');
        $this->analyticsService->recordView($this->university, null, 'location');
        $this->analyticsService->recordView($this->university, null, 'directory');

        $analytics = $this->analyticsService->getUniversityAnalytics($univId, null, '7d');

        $this->assertNotNull($analytics);
        $channels = collect($analytics['discovery_channels'])->keyBy('name');

        $this->assertSame(2, $channels['Degree & Program Search']['count']);
        $this->assertSame(1, $channels['Location Search']['count']);
        $this->assertSame(1, $channels['University Directory Search']['count']);
        $this->assertSame(50, $channels['Degree & Program Search']['percentage']);
    }

    public function test_record_view_only_counts_students_and_unregistered_guests_excluding_admin_and_institution(): void
    {
        $univId = (int) $this->university->university_id;
        $today = now()->toDateString();

        $admin = User::create([
            'email' => 'admin_'.uniqid().'@kolehiyoohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 3,
            'is_active' => true,
        ]);

        $institution = User::create([
            'email' => 'institution_'.uniqid().'@kolehiyoohoo.test',
            'hash_password' => bcrypt('password123'),
            'role_id' => 2,
            'is_active' => true,
        ]);

        // 1. Admin view -> should be ignored completely
        $adminResult = $this->analyticsService->recordView($this->university, $admin);
        $this->assertFalse($adminResult);

        // 2. Institution view -> should be ignored completely
        $instResult = $this->analyticsService->recordView($this->university, $institution);
        $this->assertFalse($instResult);

        // Verify no rows created in university_views or university_unique_views
        $viewsAfterStaff = DB::table('university_views')->where('university_id', $univId)->count();
        $uniqueAfterStaff = DB::table('university_unique_views')->where('university_id', $univId)->count();
        $this->assertSame(0, $viewsAfterStaff);
        $this->assertSame(0, $uniqueAfterStaff);

        // 3. Unregistered guest view (null user) -> counts in daily views, NOT in unique views
        $guestResult = $this->analyticsService->recordView($this->university, null);
        $this->assertTrue($guestResult);

        $guestRow = DB::table('university_views')->where('university_id', $univId)->where('date', $today)->first();
        $this->assertNotNull($guestRow);
        $this->assertSame(1, (int) $guestRow->views);
        $this->assertSame(0, DB::table('university_unique_views')->where('university_id', $univId)->count());

        // 4. Registered student view -> increments daily views AND records in unique views
        $studentResult = $this->analyticsService->recordView($this->university, $this->user);
        $this->assertTrue($studentResult);

        $studentRow = DB::table('university_views')->where('university_id', $univId)->where('date', $today)->first();
        $this->assertSame(2, (int) $studentRow->views);

        $uniqueStudent = DB::table('university_unique_views')
            ->where('university_id', $univId)
            ->where('user_id', $this->user->id)
            ->first();
        $this->assertNotNull($uniqueStudent);
        $this->assertSame($today, $uniqueStudent->date);
    }
}
