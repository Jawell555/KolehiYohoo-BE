<?php

declare(strict_types=1);

use App\Models\Review;
use App\Services\RedditReviewService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $service = new RedditReviewService;
        $reviews = Review::where('source', 'reddit')
            ->whereNotNull('source_url')
            ->get();

        foreach ($reviews as $review) {
            $estimated = $service->estimateDateFromRedditUrl($review->source_url);
            if ($estimated) {
                Review::where('review_id', $review->review_id)->update([
                    'created_at' => $estimated,
                    'updated_at' => $estimated,
                ]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // No-op
    }
};
