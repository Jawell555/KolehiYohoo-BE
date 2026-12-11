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
     * Timeout must stay well below queue retry_after (90s) to avoid reservation collisions.
     */
    public int $timeout = 60;

    public int $tries = 2;

    public int $backoff = 10;

    public int $uniqueFor = 300;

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
            Log::info("Async review sync finished for {$university->name}: ".count($saved).' new reviews saved.');
        } catch (\Throwable $e) {
            Log::error("Async review sync failed for {$university->name}: ".$e->getMessage());

            if (str_contains($e->getMessage(), '429') || str_contains($e->getMessage(), 'limit')) {
                $this->fail($e);

                return;
            }

            throw $e;
        }
    }
}
