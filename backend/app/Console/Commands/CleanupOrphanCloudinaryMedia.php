<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\CloudinaryService;
use Illuminate\Console\Command;

class CleanupOrphanCloudinaryMedia extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'cloudinary:cleanup-temp
                            {--days=1 : Age threshold in days (assets older than this will be removed)}
                            {--tag=temp_upload : The tag identifying unconfirmed uploads}
                            {--dry-run : List assets that would be deleted without actually deleting them}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Deletes unconfirmed Cloudinary uploads tagged as temporary';

    /**
     * Execute the console command.
     */
    public function handle(CloudinaryService $cloudinary): int
    {
        if (! $cloudinary->isConfigured()) {
            $this->warn('Cloudinary credentials (CLOUDINARY_CLOUD_NAME, CLOUDINARY_API_KEY, CLOUDINARY_API_SECRET) are not configured.');

            return self::FAILURE;
        }

        $days = (int) $this->option('days');
        $tag = (string) $this->option('tag');
        $isDryRun = (bool) $this->option('dry-run');

        $olderThan = "{$days}d";

        $this->info("Scanning Cloudinary for assets with tag '{$tag}' older than {$olderThan}...");

        $orphanedIds = $cloudinary->getOrphanedAssets($tag, $olderThan, 100);

        if (empty($orphanedIds)) {
            $this->info('No orphaned Cloudinary assets found.');

            return self::SUCCESS;
        }

        $this->line('Found '.count($orphanedIds).' orphaned asset(s):');
        foreach ($orphanedIds as $id) {
            $this->line(" - {$id}");
        }

        if ($isDryRun) {
            $this->warn('[Dry Run] No assets were deleted.');

            return self::SUCCESS;
        }

        $this->info('Deleting orphaned assets from Cloudinary...');
        $results = $cloudinary->deleteAssets($orphanedIds);

        $deletedCount = 0;
        foreach ($results as $id => $status) {
            if ($status === 'deleted') {
                $deletedCount++;
            }
        }

        $this->info("Successfully deleted {$deletedCount} orphaned asset(s).");

        return self::SUCCESS;
    }
}
