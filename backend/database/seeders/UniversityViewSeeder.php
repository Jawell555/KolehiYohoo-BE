<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\University;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class UniversityViewSeeder extends Seeder
{
    /**
     * Seed initial daily analytics and unique visitor records.
     */
    public function run(): void
    {
        $universities = University::where('is_approved', true)->get();
        if ($universities->isEmpty()) {
            return;
        }

        $allUserIds = User::pluck('id')->all();
        $totalUsers = count($allUserIds);

        foreach ($universities as $university) {
            $univId = (int) $university->university_id;

            // 1. Seed daily views summary across the last 30 days
            for ($d = 29; $d >= 0; $d--) {
                $day = now()->subDays($d)->toDateString();
                $dailyViews = rand(8, 28);
                $progViews = (int) round($dailyViews * (rand(40, 60) / 100));
                $locViews = (int) round(($dailyViews - $progViews) * (rand(30, 60) / 100));
                $dirViews = max(0, $dailyViews - $progViews - $locViews);

                DB::table('university_views')->insertOrIgnore([
                    'university_id' => $univId,
                    'date' => $day,
                    'views' => $dailyViews,
                    'program_views' => $progViews,
                    'location_views' => $locViews,
                    'directory_views' => $dirViews,
                ]);
            }

            // 2. Seed unique user views for real registered users
            $sampleSize = min($totalUsers, rand(4, 9));
            $sampleUsers = array_slice($allUserIds, 0, $sampleSize);

            foreach ($sampleUsers as $uid) {
                DB::table('university_unique_views')->insertOrIgnore([
                    'user_id' => $uid,
                    'university_id' => $univId,
                    'date' => now()->subDays(rand(0, 20))->toDateString(),
                ]);
            }
        }
    }
}
