<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SyncAllReviewsJob;
use App\Jobs\SyncUniversityReviewsJob;
use App\Models\Review;
use App\Models\University;
use App\Services\RedditReviewService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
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
        $university = University::create(['name' => 'Backfill fixture']);
        $review = Review::create([
            'university_id' => $university->university_id,
            'source' => 'reddit',
            'source_url' => 'https://www.reddit.com/r/dlsu/comments/l9xavp/dlsu_laguna',
            'created_at' => now(),
        ]);
        $migration = require database_path('migrations/2026_11_06_001000_backfill_reddit_review_created_at_timestamps.php');
        $migration->up();
        $this->assertSame(2021, $review->fresh()->created_at->year);
    }

    public function test_fetch_discussions_filters_excluded_domains_and_short_snippets(): void
    {
        config()->set('services.tavily.api_key', 'test-tavily-key');

        Http::fake([
            'https://api.tavily.com/search' => Http::response([
                'results' => [
                    [
                        'url' => 'https://www.admu.edu.ph/admissions',
                        'title' => 'Official Admissions',
                        'content' => str_repeat('Official university admissions page content. ', 3),
                    ],
                    [
                        'url' => 'https://www.quora.com/stub',
                        'title' => 'Short',
                        'content' => 'Too short.',
                    ],
                    [
                        'url' => 'https://www.quora.com/What-is-it-like-at-ADMU',
                        'title' => 'Student Life at ADMU',
                        'content' => 'Supportive professors, active student orgs, and great library facilities on campus.',
                    ],
                ],
            ], 200),
        ]);

        $service = new RedditReviewService;
        $discussions = $service->fetchRedditDiscussions('Ateneo de Manila University', 'ADMU');

        $this->assertCount(1, $discussions);
        $this->assertSame('https://www.quora.com/What-is-it-like-at-ADMU', $discussions[0]['url']);

        Http::assertSent(function ($request): bool {
            $domains = $request['include_domains'] ?? [];

            return $request['search_depth'] === 'basic'
                && in_array('eduopinions.com', $domains, true);
        });
    }

    public function test_fetch_discussions_falls_back_to_open_web_when_primary_returns_empty(): void
    {
        config()->set('services.tavily.api_key', 'test-tavily-key');

        Http::fake([
            'https://api.tavily.com/search' => Http::sequence()
                ->push(['results' => []], 200)
                ->push([
                    'results' => [
                        [
                            'url' => 'https://www.eduopinions.com/universities/up-diliman/reviews',
                            'title' => 'UP Diliman Reviews',
                            'content' => 'Great academic freedom and diverse student community across all colleges.',
                        ],
                    ],
                ], 200),
        ]);

        $service = new RedditReviewService;
        $discussions = $service->fetchRedditDiscussions('University of the Philippines Diliman', 'UP Diliman');

        $this->assertCount(1, $discussions);
        $this->assertSame('https://www.eduopinions.com/universities/up-diliman/reviews', $discussions[0]['url']);
        Http::assertSentCount(2);
    }

    public function test_analyze_sentiment_with_groq_throws_on_api_error(): void
    {
        config()->set('services.groq.api_key', 'test-groq-key');

        Http::fake([
            'https://api.groq.com/openai/v1/chat/completions' => Http::response([
                'error' => ['message' => 'Model unavailable'],
            ], 500),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Groq sentiment analysis failed (HTTP 500): Model unavailable');

        $service = new RedditReviewService;
        $service->analyzeSentimentWithGroq('Ateneo de Manila University', [
            [
                'url' => 'https://www.quora.com/What-is-it-like-at-ADMU',
                'title' => 'Student Life',
                'content' => 'Supportive faculty and active campus organizations throughout the semester.',
            ],
        ]);
    }

    public function test_sync_university_reviews_normalizes_urls_classifies_web_source_and_clamps_fields(): void
    {
        config()->set('services.tavily.api_key', 'test-tavily-key');
        config()->set('services.groq.api_key', 'test-groq-key');

        $university = University::create([
            'name' => 'Ateneo de Manila University',
            'abbreviation' => 'ADMU',
            'is_approved' => true,
        ]);

        $platformReview = Review::create([
            'university_id' => $university->university_id,
            'title' => 'Direct Student Review',
            'content' => 'Submitted directly on platform.',
            'sentiment' => 'positive',
            'source' => 'platform',
            'is_approved' => true,
            'created_at' => now()->subYears(2),
            'updated_at' => now()->subYears(2),
        ]);

        Http::fake([
            'https://api.tavily.com/search' => Http::response([
                'results' => [
                    [
                        'url' => 'https://www.quora.com/What-is-it-like-at-ADMU',
                        'title' => 'ADMU Experience',
                        'content' => 'Challenging academics with supportive professors and well-kept campus grounds.',
                    ],
                ],
            ], 200),
            'https://api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [
                    [
                        'finish_reason' => 'stop',
                        'message' => [
                            'content' => json_encode([
                                'reviews' => [
                                    [
                                        'title' => str_repeat('T', 300),
                                        'content' => 'Challenging academics with supportive professors.',
                                        'sentiment' => 'positive',
                                        'author_role' => str_repeat('R', 80),
                                        'academic_program' => str_repeat('P', 150),
                                        'year_level' => str_repeat('Y', 80),
                                        'tags' => ['Academics', 'Faculty'],
                                        'source_url' => 'https://www.quora.com/What-is-it-like-at-ADMU/',
                                        'posted_at' => '2025-05-01',
                                    ],
                                ],
                            ]),
                        ],
                    ],
                ],
            ], 200),
        ]);

        $service = new RedditReviewService;
        $created = $service->syncUniversityReviews($university);

        $this->assertCount(1, $created);
        $this->assertSame('web', $created[0]->source);
        $this->assertSame('https://www.quora.com/What-is-it-like-at-ADMU', $created[0]->source_url);
        $this->assertSame(255, mb_strlen($created[0]->title));
        $this->assertSame(50, mb_strlen($created[0]->author_role));
        $this->assertSame(120, mb_strlen((string) $created[0]->academic_program));
        $this->assertSame(50, mb_strlen((string) $created[0]->year_level));
        $this->assertNotNull($platformReview->fresh());
    }

    public function test_sync_all_reviews_job_fans_out_per_approved_university(): void
    {
        Queue::fake();

        $u1 = University::create(['name' => 'Approved Uni 1', 'is_approved' => true]);
        $u2 = University::create(['name' => 'Approved Uni 2', 'is_approved' => true]);
        $u3 = University::create(['name' => 'Pending Uni', 'is_approved' => false]);

        (new SyncAllReviewsJob)->handle();

        Queue::assertPushed(SyncUniversityReviewsJob::class, 2);
        Queue::assertPushed(SyncUniversityReviewsJob::class, fn (SyncUniversityReviewsJob $job): bool => $job->universityId === $u1->university_id);
        Queue::assertPushed(SyncUniversityReviewsJob::class, fn (SyncUniversityReviewsJob $job): bool => $job->universityId === $u2->university_id);
        Queue::assertNotPushed(SyncUniversityReviewsJob::class, fn (SyncUniversityReviewsJob $job): bool => $job->universityId === $u3->university_id);
    }
}
