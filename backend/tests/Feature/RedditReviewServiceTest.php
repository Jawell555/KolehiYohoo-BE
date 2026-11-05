<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Review;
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
        $dlsuReview = Review::where('source', 'reddit')
            ->where('source_url', 'like', '%l9xavp%')
            ->first();

        if ($dlsuReview) {
            $this->assertSame(2021, $dlsuReview->created_at->year);
        }
    }
}
