<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\University;
use App\Services\RedditReviewService;
use Illuminate\Console\Command;

class SyncRedditReviews extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'reviews:sync {university_id? : The specific university ID to sync (syncs all approved if empty)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Search Reddit via Tavily and analyze sentiment via Groq for universities';

    public function handle(RedditReviewService $service): int
    {
        $universityId = $this->argument('university_id');

        if ($universityId) {
            $university = University::where('is_approved', true)->find((int) $universityId);
            if (! $university) {
                $this->error("Approved university with ID {$universityId} not found.");

                return self::FAILURE;
            }

            $this->info("Fetching and analyzing Reddit discussions for: {$university->name} ({$university->abbreviation})...");
            $saved = $service->syncUniversityReviews($university);
            $this->info('Successfully saved '.count($saved).' reviews to Supabase!');

            return self::SUCCESS;
        }

        $universities = University::where('is_approved', true)->get();
        $this->info("Starting review sync for {$universities->count()} approved universities...");

        foreach ($universities as $u) {
            $this->line("Processing: {$u->name}...");
            try {
                $saved = $service->syncUniversityReviews($u);
                $this->info(' -> Saved '.count($saved).' reviews.');
                sleep(15); // Stay within Groq free-tier 8K TPM during bulk CLI runs
            } catch (\Throwable $e) {
                $this->error(" -> Failed for {$u->name}: ".$e->getMessage());
            }
        }

        $this->info('Review sync complete!');

        return self::SUCCESS;
    }
}
