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
     * Fan-out job only enqueues per-university jobs, finishing well under retry_after (90s).
     */
    public int $timeout = 60;

    /**
     * The number of seconds after which the job's unique lock will be released.
     */
    public int $uniqueFor = 300;

    public function handle(): void
    {
        $universityIds = University::where('is_approved', true)
            ->orderBy('university_id')
            ->pluck('university_id')
            ->values();

        foreach ($universityIds as $index => $universityId) {
            SyncUniversityReviewsJob::dispatch((int) $universityId)
                ->delay(now()->addSeconds($index * 2));
        }

        Log::info("Async review sync queued {$universityIds->count()} per-university jobs.");
    }
}
