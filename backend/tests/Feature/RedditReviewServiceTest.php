<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Review;
use App\Models\University;
use App\Services\RedditReviewService;
use Tests\TestCase;

class RedditReviewServiceTest extends TestCase
{
    public function test_estimate_date_from_reddit_url(): void
    {
        $service = new RedditReviewService;

        // 2021 post
        $date1 = $service->estimateDateFromRedditUrl('https://www.reddit.com/r/dlsu/comments/l9xavp/dlsu_laguna');
        $this->assertNotNull($date1);
        $this->assertSame(2021, $date1->year);

        // 2025 post
        $date2 = $service->estimateDateFromRedditUrl('https://www.reddit.com/r/SintangPaaralan/comments/1kqwpa0/college_vs_pup?tl=en');
        $this->assertNotNull($date2);
        $this->assertSame(2025, $date2->year);

        // Invalid url
        $date3 = $service->estimateDateFromRedditUrl('https://example.com/not-reddit');
        $this->assertNull($date3);
    }

    public function test_existing_reddit_reviews_have_backfilled_creation_dates(): void
    {
        $university = University::create(['name' => 'Backfill fixture']);
        $review = Review::create([
            'university_id' => $university->university_id,
            'source' => 'reddit',
            'source_url' => 'https://www.reddit.com/r/dlsu/comments/l9xavp/dlsu_laguna',
            'created_at' => now(),
        ]);
        $migration = require database_path('migrations/2026_11_06_001000_backfill_reddit_review_created_at_timestamps.php');
        $migration->up();
        $this->assertSame(2021, $review->fresh()->created_at->year);
    }
}
