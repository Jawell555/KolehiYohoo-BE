<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\University;
use App\Services\RedditReviewService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SyncUniversityReviewsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Timeout must not exceed queue retry_after (90s) to prevent duplicate worker reservation collisions.
     */
    public int $timeout = 85;

    /**
     * Allow 1 delayed retry when Groq hits a per-minute rate limit.
     */
    public int $tries = 2;

    /**
     * Seconds before the per-university unique lock expires.
     */
    public int $uniqueFor = 1800;

    public function __construct(public readonly int $universityId) {}

    public function uniqueId(): string
    {
        return (string) $this->universityId;
    }

    public function handle(RedditReviewService $service): void
    {
        $university = University::where('is_approved', true)->find($this->universityId);
        if (! $university) {
            return;
        }

        try {
            $saved = $service->syncUniversityReviews($university);
            Log::info("Queued review sync complete for {$university->name}: ".count($saved).' new review(s).');
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            if ($this->attempts() < $this->tries && str_contains(strtolower($msg), 'groq') && str_contains($msg, '429')) {
                Log::warning("Groq rate limit hit for {$university->name}; re-queueing in 65 seconds.");
                $this->release(65);

                return;
            }

            Log::error("Queued review sync failed for {$university->name}: {$msg}");
        }
    }
}
