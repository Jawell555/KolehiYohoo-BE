<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\University;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SyncAllReviewsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Pacing interval (seconds) between per-university jobs to stay within Groq's 8K TPM limit.
     */
    private const STAGGER_SECONDS = 15;

    /**
     * Fan-out job only enqueues per-university jobs, finishing well under retry_after (90s).
     */
    public int $timeout = 60;

    /**
     * The number of seconds after which the job's unique lock will be released.
     */
    public int $uniqueFor = 300;

    public function handle(): void
    {
        $dispatched = 0;

        University::where('is_approved', true)
            ->select('university_id')
            ->orderBy('university_id')
            ->chunkById(100, function ($universities) use (&$dispatched): void {
                foreach ($universities as $university) {
                    SyncUniversityReviewsJob::dispatch((int) $university->university_id)
                        ->delay(now()->addSeconds($dispatched * self::STAGGER_SECONDS));
                    $dispatched++;
                }
            }, 'university_id');

        Log::info("Async review sync queued {$dispatched} per-university jobs spaced ".self::STAGGER_SECONDS.'s apart.');
    }
}
