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

class SyncAllReviewsJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Timeout must not exceed queue retry_after (90s) to prevent duplicate worker reservation collisions (QUEUE-01).
     */
    public int $timeout = 85;

    /**
     * The number of seconds after which the job's unique lock will be released.
     */
    public int $uniqueFor = 3600;

    public function handle(RedditReviewService $service): void
    {
        $universities = University::where('is_approved', true)->get();
        $totalSynced = 0;

        foreach ($universities as $u) {
            try {
                $saved = $service->syncUniversityReviews($u);
                $totalSynced += count($saved);
                usleep(1500000);
            } catch (\Throwable $e) {
                Log::error("Async review sync failed for {$u->name}: ".$e->getMessage());
                if (str_contains($e->getMessage(), '429') || str_contains($e->getMessage(), 'limit')) {
                    Log::warning("Async review sync paused due to rate limits after {$totalSynced} reviews.");
                    break;
                }
            }
        }

        Log::info("Async review sync complete: {$totalSynced} reviews synced across {$universities->count()} universities.");
    }
}

