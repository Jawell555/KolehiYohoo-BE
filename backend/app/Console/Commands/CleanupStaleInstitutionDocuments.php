<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Institution;
use App\Services\InstitutionDocumentService;
use Illuminate\Console\Command;

class CleanupStaleInstitutionDocuments extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'institutions:cleanup-stale-docs
                            {--days=30 : Delete documents for rejected institutions older than this many days}
                            {--dry-run : List stale documents that would be deleted without modifying storage or database}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Deletes stored verification and appeal documents for institutions rejected more than N days ago';

    /**
     * Execute the console command.
     */
    public function handle(InstitutionDocumentService $documentService): int
    {
        $days = max(1, (int) $this->option('days'));
        $isDryRun = (bool) $this->option('dry-run');
        $cutoff = now()->subDays($days);

        $this->info("Scanning for rejected institution documents older than {$days} day(s) (before {$cutoff->toDateTimeString()})...");

        $deletedCount = 0;
        $failedCount = 0;

        Institution::with('appeals')
            ->where('is_approved', false)
            ->where('status', 'rejected')
            ->whereNotNull('rejected_at')
            ->where('rejected_at', '<=', $cutoff)
            ->where(function ($query) {
                $query->whereNotNull('document_path')
                    ->orWhereHas('appeals', function ($appealQuery) {
                        $appealQuery->whereNotNull('document_path');
                    });
            })
            ->chunkById(100, function ($institutions) use ($documentService, $isDryRun, &$deletedCount, &$failedCount) {
                foreach ($institutions as $institution) {
                    if (! empty($institution->document_path)) {
                        if ($isDryRun) {
                            $this->line(" - [Institution #{$institution->institution_id}] {$institution->document_path}");
                            $deletedCount++;
                        } elseif ($documentService->deletePath($institution->document_path)) {
                            $institution->forceFill(['document_path' => null])->save();
                            $deletedCount++;
                        } else {
                            $failedCount++;
                        }
                    }

                    foreach ($institution->appeals as $appeal) {
                        if (empty($appeal->document_path)) {
                            continue;
                        }

                        if ($isDryRun) {
                            $this->line(" - [Appeal #{$appeal->id} / Institution #{$institution->institution_id}] {$appeal->document_path}");
                            $deletedCount++;
                        } elseif ($documentService->deletePath($appeal->document_path)) {
                            $appeal->forceFill(['document_path' => null])->save();
                            $deletedCount++;
                        } else {
                            $failedCount++;
                        }
                    }
                }
            }, 'institution_id');

        if ($isDryRun) {
            $this->warn("[Dry Run] Found {$deletedCount} stale document(s). No files were deleted.");

            return self::SUCCESS;
        }

        $this->info("Deleted {$deletedCount} stale document(s).".($failedCount > 0 ? " {$failedCount} failed." : ''));

        return $failedCount > 0 ? self::FAILURE : self::SUCCESS;
    }
}
