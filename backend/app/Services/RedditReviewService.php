<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Review;
use App\Models\University;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class RedditReviewService
{
    private string $tavilyApiKey;

    private string $groqApiKey;

    public function __construct()
    {
        $this->tavilyApiKey = (string) config('services.tavily.api_key', '');
        $this->groqApiKey = (string) config('services.groq.api_key', '');
    }

    /**
     * Build an effective search query for Philippine university discussions on Reddit.
     */
    public function buildSearchQuery(string $universityName, ?string $abbreviation = null): string
    {
        $terms = [];

        if ($abbreviation) {
            $terms[] = $abbreviation;
            $noHyphen = str_replace('-', ' ', $abbreviation);
            if ($noHyphen !== $abbreviation) {
                $terms[] = $noHyphen;
            }
        }

        // Extract campus/location if present after a dash (e.g. "– Biñan Campus" -> "Biñan")
        if (preg_match('/[–—\-]\s*([a-zA-Z\x{00C0}-\x{017F}\s]+?)(?:\s+Campus)?$/u', $universityName, $matches)) {
            $campus = trim($matches[1]);
            if ($campus && $abbreviation) {
                $baseAbbr = explode('-', $abbreviation)[0];
                $terms[] = "{$baseAbbr} {$campus}";
            }
        }

        // Common well-known names on Philippine Reddit
        if (str_contains($universityName, 'De La Salle')) {
            $terms[] = 'DLSU Laguna';
            $terms[] = 'La Salle Laguna';
        } elseif (str_contains($universityName, 'Perpetual Help')) {
            $terms[] = 'UPHSL';
            $terms[] = 'Perpetual Biñan';
        } elseif (str_contains($universityName, 'Polytechnic University')) {
            $terms[] = 'PUP Biñan';
        } elseif (str_contains($universityName, 'Cavite State')) {
            $terms[] = 'CvSU Carmona';
        }

        // Clean campus name (strip special dashes and punctuation)
        $cleanName = preg_replace('/\s+/', ' ', trim(str_replace(['–', '—', '-', '’', '\''], ' ', $universityName)));
        if ($cleanName) {
            $terms[] = $cleanName;
        }

        // Format into quoted terms and include ASCII unaccented variants
        $quotedTerms = [];
        foreach ($terms as $t) {
            $t = trim($t);
            if ($t !== '') {
                $quotedTerms[] = '"'.$t.'"';
                $ascii = iconv('UTF-8', 'ASCII//TRANSLIT', $t);
                if ($ascii && $ascii !== $t) {
                    $quotedTerms[] = '"'.$ascii.'"';
                }
            }
        }

        $uniqueTerms = array_values(array_unique($quotedTerms));
        $termsQuery = implode(' OR ', $uniqueTerms);

        return "site:reddit.com ({$termsQuery}) (Philippines OR Laguna OR Cavite OR Biñan OR Carmona OR college OR student OR prof OR campus)";
    }

    /**
     * Search Tavily for public Reddit discussions about a university.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchRedditDiscussions(string $universityName, ?string $abbreviation = null): array
    {
        if ($this->tavilyApiKey === '') {
            throw new \RuntimeException('Tavily API key is not configured.');
        }

        $query = $this->buildSearchQuery($universityName, $abbreviation);

        $response = Http::withHeaders([
            'Content-Type' => 'application/json',
        ])->timeout(20)->post('https://api.tavily.com/search', [
            'api_key' => $this->tavilyApiKey,
            'query' => $query,
            'search_depth' => 'advanced',
            'include_answer' => false,
            'max_results' => 8,
        ]);

        if ($response->status() === 429) {
            throw new \RuntimeException('Tavily monthly search limit reached (HTTP 429). Review sync paused until next cycle.');
        }

        if (! $response->successful()) {
            Log::warning("Tavily search query failed for {$universityName}", [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return [];
        }

        $results = (array) ($response->json('results') ?? []);

        // Filter results: ensure only genuine Reddit discussion comment threads are kept
        return array_values(array_filter($results, function (array $item): bool {
            $url = (string) ($item['url'] ?? '');

            return (str_starts_with($url, 'https://www.reddit.com/r/') || str_starts_with($url, 'https://reddit.com/r/'))
                && str_contains($url, '/comments/');
        }));
    }

    /**
     * Use Groq to analyze discussions and synthesize genuine, verifiable student reviews.
     *
     * @param  array<int, array<string, mixed>>  $discussions
     * @param  array<int, string>  $offeredPrograms
     * @return array<int, array<string, mixed>>
     */
    public function analyzeSentimentWithGroq(
        string $universityName,
        array $discussions,
        array $offeredPrograms = [],
        int $maxReviews = 5
    ): array {
        if ($this->groqApiKey === '') {
            throw new \RuntimeException('Groq API key is not configured.');
        }

        // Strictly return empty if no discussions found; NEVER fabricate reviews
        if (empty($discussions)) {
            return [];
        }

        $compiledSnippets = [];
        $validUrls = [];
        $urlDateMap = [];
        foreach ($discussions as $index => $item) {
            $title = trim((string) ($item['title'] ?? ''));
            $content = trim((string) ($item['content'] ?? ''));
            $url = trim((string) ($item['url'] ?? ''));
            $pubDate = trim((string) ($item['published_date'] ?? $item['publishedDate'] ?? ''));

            if ($url !== '') {
                $validUrls[] = $url;
                if ($pubDate !== '') {
                    $urlDateMap[$url] = $pubDate;
                }
            }

            $dateHeader = $pubDate !== '' ? "Published Date: {$pubDate}\n" : '';
            $compiledSnippets[] = "[POST #{$index}]\nURL: {$url}\n{$dateHeader}Title: {$title}\nDiscussion: {$content}";
        }

        $rawDiscussions = implode("\n\n---\n\n", $compiledSnippets);

        $systemPrompt = <<<'EOT'
You are a factual, strict Reddit review extractor for KolehiYohoo, a Philippine university guide platform.
Your objective: Convert authentic student forum posts into structured, verifiable campus reviews.

CRITICAL INTEGRITY RULES:
1. CAMPUS SPECIFICITY: Only summarize discussions that are genuinely about the specified Philippine university campus.
   - Discard discussions about completely different universities, foreign colleges (e.g. American or Canadian universities), or unrelated topics.
2. 1-to-1 FAITHFUL SUMMARY: Each review MUST be a direct, faithful summary of what the author in THAT specific [POST #] actually shared.
   - Summarize the exact topic discussed (e.g. if the post discusses campus dress code, registration lines, dorm life, or professor grading, summarize THAT topic).
   - NEVER invent or hallucinate praise, complaints, or courses that were not mentioned in the post snippet.
   - If a post is just asking a question (e.g. "when is the entrance exam?") or has no substantive feedback, SKIP IT. Do not produce a review for it.
3. SOURCE URL MATCHING:
   - "source_url" MUST be the exact URL of the post you summarized.
   - NEVER attach an unrelated URL or guess a link.
4. COURSE IDENTIFICATION:
   - If the student explicitly named their degree/course (e.g. "BS Computer Science", "BSIT", "Nursing", "Psychology"), set "academic_program" to that course.
   - If no course is stated or the feedback is campus-wide, set "academic_program": null. Do NOT assume or guess a course.
5. AUTHOR ROLE: Set to "Anonymous Student" or "Anonymous Alumnus". Never include Reddit usernames or handles.
6. SENTIMENT: Classify strictly as "positive" or "constructive".
7. TAGS: Choose 2-3 accurate tags from ["Academics", "Faculty", "Facilities", "Campus Life", "Administration", "Workload", "Organizations", "Enrollment", "Commute", "Dorm & Living"].
8. POST DATE: Extract or preserve the discussion's post date into "posted_at" in YYYY-MM-DD or ISO 8601 format (e.g. "2024-03-15"). If Published Date is in the snippet header, use it; if text mentions relative time (e.g. 'posted 1 year ago'), approximate the date; otherwise null.
9. Return JSON ONLY with key "reviews".
EOT;

        $userPrompt = <<<EOT
Here are recent public student forum discussions regarding {$universityName}:

{$rawDiscussions}

Analyze the discussions and extract up to {$maxReviews} authentic, distinct student reviews.
Each review must faithfully represent the points made in its corresponding post URL.

Respond ONLY with valid JSON in this structure:
{
  "reviews": [
    {
      "title": "Concise headline describing the specific topic (e.g. 'Supportive Faculty in Coding Labs')",
      "content": "2 to 3 sentences faithfully summarizing the student's actual shared feedback.",
      "sentiment": "positive",
      "author_role": "Anonymous Student",
      "academic_program": null,
      "year_level": null,
      "tags": ["Academics", "Faculty"],
      "source_url": "https://www.reddit.com/r/...",
      "posted_at": "2024-03-15"
    }
  ]
}
EOT;

        $response = Http::withToken($this->groqApiKey)
            ->timeout(25)
            ->post('https://api.groq.com/openai/v1/chat/completions', [
                'model' => 'openai/gpt-oss-120b',
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
                'temperature' => 0.2,
                'response_format' => ['type' => 'json_object'],
            ]);

        // Fallback to 20b model if 120b is temporarily rate limited
        if ($response->status() === 429) {
            $response = Http::withToken($this->groqApiKey)
                ->timeout(25)
                ->post('https://api.groq.com/openai/v1/chat/completions', [
                    'model' => 'openai/gpt-oss-20b',
                    'messages' => [
                        ['role' => 'system', 'content' => $systemPrompt],
                        ['role' => 'user', 'content' => $userPrompt],
                    ],
                    'temperature' => 0.2,
                    'response_format' => ['type' => 'json_object'],
                ]);
        }

        if ($response->status() === 429) {
            throw new \RuntimeException('Groq API rate limit reached (HTTP 429). Please wait a moment.');
        }

        if (! $response->successful()) {
            Log::error('Groq sentiment analysis failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return [];
        }

        $json = $response->json();
        $content = $json['choices'][0]['message']['content'] ?? '{}';
        $decoded = json_decode($content, true);
        $extracted = (array) ($decoded['reviews'] ?? []);

        // Filter: strictly require non-empty title/content and valid source_url from the Tavily search
        $verifiedReviews = [];
        foreach ($extracted as $rev) {
            $url = (string) ($rev['source_url'] ?? '');
            $title = trim((string) ($rev['title'] ?? ''));
            $body = trim((string) ($rev['content'] ?? ''));

            if ($title === '' || $body === '' || ! in_array($url, $validUrls, true)) {
                continue;
            }

            // Fallback to urlDateMap or estimate from Reddit URL if posted_at was not returned
            if (empty($rev['posted_at'])) {
                if (isset($urlDateMap[$url])) {
                    $rev['posted_at'] = $urlDateMap[$url];
                } else {
                    $estimated = $this->estimateDateFromRedditUrl($url);
                    if ($estimated) {
                        $rev['posted_at'] = $estimated->toDateString();
                    }
                }
            }

            $verifiedReviews[] = $rev;
        }

        return $verifiedReviews;
    }

    /**
     * Chronologically estimate the creation date of a Reddit discussion post based on its canonical base-36 ID.
     */
    public function estimateDateFromRedditUrl(?string $url): ?Carbon
    {
        if (! $url || ! preg_match('#/comments/([a-z0-9]+)#i', $url, $matches)) {
            return null;
        }

        $base36Id = strtolower($matches[1]);
        $dec = (int) base_convert($base36Id, 36, 10);
        if ($dec <= 0) {
            return null;
        }

        // Bounding anchors of Reddit post ID progression (approximate Jan 1 of each year)
        $anchors = [
            ['dec' => (int) base_convert('b80000', 36, 10), 'ts' => 1546300800],   // 2019-01-01
            ['dec' => (int) base_convert('ei0000', 36, 10), 'ts' => 1577836800],   // 2020-01-01
            ['dec' => (int) base_convert('ko0000', 36, 10), 'ts' => 1609459200],   // 2021-01-01
            ['dec' => (int) base_convert('ru0000', 36, 10), 'ts' => 1640995200],   // 2022-01-01
            ['dec' => (int) base_convert('1000000', 36, 10), 'ts' => 1672531200],  // 2023-01-01
            ['dec' => (int) base_convert('18w0000', 36, 10), 'ts' => 1704067200],  // 2024-01-01
            ['dec' => (int) base_convert('1h00000', 36, 10), 'ts' => 1735689600],  // 2025-01-01
        ];

        for ($i = 0; $i < count($anchors) - 1; $i++) {
            $a1 = $anchors[$i];
            $a2 = $anchors[$i + 1];
            if ($dec >= $a1['dec'] && $dec <= $a2['dec']) {
                $ratio = ($dec - $a1['dec']) / max(1, ($a2['dec'] - $a1['dec']));
                $ts = (int) ($a1['ts'] + $ratio * ($a2['ts'] - $a1['ts']));

                return Carbon::createFromTimestampUTC($ts);
            }
        }

        if ($dec > end($anchors)['dec']) {
            $last = end($anchors);
            $secondLast = $anchors[count($anchors) - 2];
            $rate = ($last['dec'] - $secondLast['dec']) / max(1, ($last['ts'] - $secondLast['ts']));
            $ts = (int) ($last['ts'] + ($dec - $last['dec']) / max(1, $rate));
            $ts = min($ts, Carbon::now()->timestamp);

            return Carbon::createFromTimestampUTC($ts);
        }

        $first = $anchors[0];
        $second = $anchors[1];
        $rate = ($second['dec'] - $first['dec']) / max(1, ($second['ts'] - $first['ts']));
        $ts = (int) ($first['ts'] - ($first['dec'] - $dec) / max(1, $rate));
        $ts = max($ts, Carbon::create(2005, 1, 1)->timestamp);

        return Carbon::createFromTimestampUTC($ts);
    }

    /**
     * Smart Review Retention & Recycling:
     * - Keeps reviews that users voted helpful (never discards community-valued feedback)
     * - Keeps recent reviews created in the last 1 year (365 days)
     * - Prunes outdated reviews (>1 year old with 0 helpful votes)
     * - Inserts fresh reviews up to a healthy university cap
     *
     * @return array<int, Review>
     */
    public function syncUniversityReviews(University $university, int $maxNewReviews = 5): array
    {
        $university->loadMissing('courses');
        $offeredPrograms = $university->courses->pluck('course_name')->filter()->unique()->values()->all();

        $discussions = $this->fetchRedditDiscussions($university->name, $university->abbreviation);

        // If no discussions found, do not hallucinate
        if (empty($discussions)) {
            Log::info("No Reddit discussions found for {$university->name}");

            return [];
        }

        $newReviewsData = $this->analyzeSentimentWithGroq($university->name, $discussions, $offeredPrograms, $maxNewReviews);

        if (empty($newReviewsData)) {
            return [];
        }

        $now = Carbon::now();
        $oneYearAgo = $now->copy()->subDays(365);

        // Fetch existing reviews for this university
        $existingReviews = Review::where('university_id', $university->university_id)->get();

        // Separate reviews to KEEP vs reviews eligible for retirement
        $retainedIds = [];
        $existingTitles = [];
        $existingUrls = [];

        foreach ($existingReviews as $existing) {
            $existingTitles[] = strtolower(trim($existing->title));
            if ($existing->source_url) {
                $existingUrls[] = $existing->source_url;
            }

            $hasCommunityVotes = (int) $existing->helpful_count > 0 ||
                DB::table('review_helpful_votes')->where('review_id', $existing->review_id)->exists();

            $isRecent = $existing->created_at && $existing->created_at->greaterThan($oneYearAgo);

            // RETENTION RULE:
            // 1. Keep if it has community helpful votes
            // 2. Keep if it was posted within the past 1 year
            if ($hasCommunityVotes || $isRecent) {
                $retainedIds[] = $existing->review_id;
            }
        }

        // PRUNING RULE:
        // Delete only old Reddit reviews (>1 year old AND 0 votes)
        Review::where('university_id', $university->university_id)
            ->where('source', 'reddit')
            ->whereNotIn('review_id', $retainedIds)
            ->delete();

        // INSERTION RULE:
        // Add new reviews while avoiding duplicate titles or duplicate thread URLs
        $createdReviews = [];
        foreach ($newReviewsData as $item) {
            $title = (string) ($item['title'] ?? 'Campus Review');
            $sourceUrl = ! empty($item['source_url']) ? (string) $item['source_url'] : null;

            if (in_array(strtolower(trim($title)), $existingTitles, true)) {
                continue; // Skip duplicate title
            }

            if ($sourceUrl && in_array($sourceUrl, $existingUrls, true)) {
                continue; // Skip duplicate Reddit thread URL
            }

            $sentiment = in_array(strtolower((string) ($item['sentiment'] ?? '')), ['positive', 'constructive'], true)
                ? strtolower((string) $item['sentiment'])
                : 'positive';

            $tags = is_array($item['tags'] ?? null) ? $item['tags'] : ['Campus Life'];
            $program = ! empty($item['academic_program']) && $item['academic_program'] !== 'General / Campus-wide'
                ? (string) $item['academic_program']
                : null;

            $postDate = null;
            if (! empty($item['posted_at'])) {
                try {
                    $parsed = Carbon::parse((string) $item['posted_at']);
                    if ($parsed->year >= 2005 && $parsed->year <= Carbon::now()->year + 1) {
                        $postDate = $parsed->isFuture() ? Carbon::now() : $parsed;
                    }
                } catch (\Throwable $e) {
                    // Fall back
                }
            }

            if (! $postDate && $sourceUrl) {
                $postDate = $this->estimateDateFromRedditUrl($sourceUrl);
            }

            $reviewTimestamp = $postDate ?? $now;

            $created = Review::create([
                'university_id' => $university->university_id,
                'title' => $title,
                'content' => (string) ($item['content'] ?? ''),
                'sentiment' => $sentiment,
                'author_role' => (string) ($item['author_role'] ?? 'Anonymous Student'),
                'academic_program' => $program,
                'year_level' => ! empty($item['year_level']) ? (string) $item['year_level'] : null,
                'tags' => array_values($tags),
                'helpful_count' => 0,
                'source' => 'reddit',
                'source_url' => $sourceUrl,
                'is_approved' => true,
                'created_at' => $reviewTimestamp,
                'updated_at' => $reviewTimestamp,
            ]);

            $createdReviews[] = $created;
            $existingTitles[] = strtolower(trim($title));
            if ($sourceUrl) {
                $existingUrls[] = $sourceUrl;
            }
        }

        // ENFORCE MAXIMUM REVIEWS CAP (default 5):
        // Retain the top reviews prioritizing community votes, then newest timestamps
        $allRedditReviews = Review::where('university_id', $university->university_id)
            ->where('source', 'reddit')
            ->orderByDesc('helpful_count')
            ->orderByDesc('created_at')
            ->get();

        if ($allRedditReviews->count() > $maxNewReviews) {
            $excessIds = $allRedditReviews->slice($maxNewReviews)->pluck('review_id')->all();
            Review::whereIn('review_id', $excessIds)->delete();
        }

        return $createdReviews;
    }
}
