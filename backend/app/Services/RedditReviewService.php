<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Review;
use App\Models\University;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class RedditReviewService
{
    private const TAVILY_MAX_RESULTS = 8;

    private const TITLE_MAX_CHARS = 160;

    private const SNIPPET_MAX_CHARS = 480;

    private const GROQ_MAX_TOKENS = 2500;

    /**
     * Discussion, Q&A, video review, and education domains that host student experiences.
     *
     * @var array<int, string>
     */
    private const DISCUSSION_DOMAINS = [
        'quora.com',
        'youtube.com',
        'reddit.com',
        'edukasyon.ph',
        'eduopinions.com',
        'finduniversity.ph',
        'medium.com',
        'wordpress.com',
        'blogspot.com',
    ];

    /**
     * Domains and URL paths that rarely contain student-authored campus reviews.
     *
     * @var array<int, string>
     */
    private const EXCLUDED_URL_FRAGMENTS = [
        '.gov.ph',
        '.edu.ph',
        'wikipedia.org',
        'scribd.com',
        'studocu.com',
        'coursehero.com',
        'linkedin.com',
        'jobstreet.',
        'indeed.com',
        'kalibrr.com',
        'rappler.com',
        'gmanetwork.com',
        'inquirer.net',
        'abs-cbn.com',
        'philstar.com',
        'mb.com.ph',
        'tribunephl',
        'studentportal.ph',
        'phonlinehelp.com',
        'findglocal.com',
        '/login',
        '/enroll',
    ];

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

        // Format into quoted terms and include clean ASCII unaccented variants (ñ -> n)
        $quotedTerms = [];
        foreach ($terms as $t) {
            $t = trim($t);
            if ($t !== '') {
                $quotedTerms[] = '"'.$t.'"';
                $ascii = Str::ascii($t);
                if ($ascii !== '' && $ascii !== $t) {
                    $quotedTerms[] = '"'.$ascii.'"';
                }
            }
        }

        $uniqueTerms = array_values(array_unique($quotedTerms));
        $termsQuery = implode(' OR ', $uniqueTerms);

        return "({$termsQuery}) (review OR experience OR \"what is it like\" OR \"pros and cons\" OR campus life)";
    }

    /**
     * Filter out non-review URLs and stub snippets before sending payloads to Groq.
     *
     * @param  array<string, mixed>  $item
     */
    private function isRelevantStudentDiscussion(array $item): bool
    {
        $url = strtolower(trim((string) ($item['url'] ?? '')));
        $content = trim((string) ($item['content'] ?? ''));

        if ($url === '' || mb_strlen($content) < 40) {
            return false;
        }

        foreach (self::EXCLUDED_URL_FRAGMENTS as $fragment) {
            if (str_contains($url, $fragment)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Execute a single Tavily search (basic depth, capped results) and pre-filter results.
     *
     * @param  array<int, string>  $includeDomains
     * @return array<int, array<string, mixed>>
     */
    private function runTavilySearch(string $query, string $universityName, array $includeDomains = []): array
    {
        $payload = [
            'api_key' => $this->tavilyApiKey,
            'query' => $query,
            'search_depth' => 'basic',
            'include_answer' => false,
            'max_results' => self::TAVILY_MAX_RESULTS,
        ];

        if (! empty($includeDomains)) {
            $payload['include_domains'] = $includeDomains;
        }

        $response = Http::withHeaders([
            'Content-Type' => 'application/json',
        ])->timeout(20)->post('https://api.tavily.com/search', $payload);

        if ($response->status() === 429) {
            throw new \RuntimeException('Tavily monthly search limit reached (HTTP 429). Review sync paused until next cycle.');
        }

        if (! $response->successful()) {
            Log::warning("Tavily search query failed for {$universityName}", [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            $detail = (string) ($response->json('detail.error') ?? $response->json('detail') ?? $response->json('error') ?? '');
            $suffix = $detail !== '' ? ": {$detail}" : '';

            throw new \RuntimeException("Tavily search failed (HTTP {$response->status()}){$suffix}");
        }

        $results = array_slice((array) ($response->json('results') ?? []), 0, self::TAVILY_MAX_RESULTS);
        $filtered = array_values(array_filter($results, fn (array $item): bool => $this->isRelevantStudentDiscussion($item)));

        if (empty($filtered)) {
            Log::info("Tavily returned 0 usable student discussions for query on {$universityName}", [
                'query' => $query,
                'include_domains' => $includeDomains,
                'raw_count' => count($results),
            ]);
        }

        return $filtered;
    }

    /**
     * Search Tavily for public student reviews and discussions about a university.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchRedditDiscussions(string $universityName, ?string $abbreviation = null): array
    {
        if ($this->tavilyApiKey === '') {
            throw new \RuntimeException('Tavily API key is not configured.');
        }

        $primaryQuery = $this->buildSearchQuery($universityName, $abbreviation);
        $discussions = $this->runTavilySearch($primaryQuery, $universityName, self::DISCUSSION_DOMAINS);

        if (! empty($discussions)) {
            return $discussions;
        }

        // Single simpler open-web fallback query (caps total Tavily cost at <= 2 basic searches per university)
        $cleanAbbr = $abbreviation
            ? trim(Str::ascii(str_replace(['–', '—', '-', '.'], ' ', $abbreviation)))
            : '';
        $cleanName = preg_replace(
            '/\s+/',
            ' ',
            trim(Str::ascii(str_replace(['–', '—', '-', '.', '’', '\'', 'Campus'], ' ', $universityName))),
        );
        $fallbackTarget = $cleanAbbr !== '' ? $cleanAbbr : ($cleanName ?: $universityName);
        $fallbackQuery = trim("{$fallbackTarget} honest review student life campus pros cons");

        if ($fallbackQuery !== '' && $fallbackQuery !== $primaryQuery) {
            return $this->runTavilySearch($fallbackQuery, $universityName);
        }

        return [];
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
        $validUrlMap = [];
        $urlDateMap = [];
        foreach (array_slice($discussions, 0, self::TAVILY_MAX_RESULTS) as $index => $item) {
            $title = mb_substr(trim((string) ($item['title'] ?? '')), 0, self::TITLE_MAX_CHARS);
            $content = mb_substr(trim(preg_replace('/\s+/', ' ', (string) ($item['content'] ?? ''))), 0, self::SNIPPET_MAX_CHARS);
            $url = trim((string) ($item['url'] ?? ''));
            $normalizedUrl = $this->normalizeUrl($url);
            $pubDate = trim((string) ($item['published_date'] ?? $item['publishedDate'] ?? ''));

            if ($normalizedUrl !== '') {
                $validUrlMap[$normalizedUrl] = $url;
                if ($pubDate !== '') {
                    $urlDateMap[$normalizedUrl] = $pubDate;
                }
            }

            $dateHeader = $pubDate !== '' ? "Published Date: {$pubDate}\n" : '';
            $compiledSnippets[] = "[POST #{$index}]\nURL: {$url}\n{$dateHeader}Title: {$title}\nDiscussion: {$content}";
        }

        $rawDiscussions = implode("\n\n---\n\n", $compiledSnippets);

        $systemPrompt = <<<'EOT'
You are a factual, strict student review extractor for KolehiYohoo, a Philippine university guide platform.
Your objective: Convert authentic public student discussions, reviews, forum posts, or vlogs into structured, verifiable campus reviews.

CRITICAL INTEGRITY RULES:
1. CAMPUS SPECIFICITY: Only summarize discussions that are genuinely about the specified Philippine university (or its main/sister campus when applicable).
   - Discard completely unrelated universities, foreign colleges, or unrelated news.
2. 1-to-1 FAITHFUL SUMMARY: Each review MUST summarize the actual campus experience, student life, pros/cons, academics, facilities, or community insights shared in THAT specific [POST #] (including YouTube vlogs, Quora answers, blogs, and education reviews).
   - NEVER invent or hallucinate praise, complaints, or courses that were not mentioned in the snippet.
   - Only skip a snippet if it has zero opinion/feedback (e.g., an isolated class suspension notice or login portal page).
3. SOURCE URL MATCHING:
   - "source_url" MUST be the exact URL of the post you summarized.
   - NEVER attach an unrelated URL or guess a link.
4. COURSE IDENTIFICATION:
   - If a degree/course is explicitly named (e.g. "BS Computer Science", "BSIT", "Nursing", "Psychology"), set "academic_program" to that course.
   - If no course is stated or the feedback is campus-wide, set "academic_program": null. Do NOT assume or guess a course.
5. AUTHOR ROLE: Set to "Anonymous Student" or "Anonymous Alumnus". Never include personal usernames or handles.
6. SENTIMENT: Classify strictly as "positive" or "constructive".
7. TAGS: Choose 2-3 accurate tags from ["Academics", "Faculty", "Facilities", "Campus Life", "Administration", "Workload", "Organizations", "Enrollment", "Commute", "Dorm & Living"].
8. POST DATE: Extract or preserve the discussion's post date into "posted_at" in YYYY-MM-DD or ISO 8601 format (e.g. "2024-03-15"). If Published Date is in the snippet header, use it; otherwise null.
9. Return JSON ONLY with key "reviews".
EOT;

        $userPrompt = <<<EOT
Here are public student discussions and reviews regarding {$universityName}:

{$rawDiscussions}

Analyze the sources and extract up to {$maxReviews} authentic, distinct student reviews.
Each review must faithfully represent the points made in its corresponding source URL.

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
      "source_url": "https://...",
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
                'max_tokens' => self::GROQ_MAX_TOKENS,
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
                    'max_tokens' => self::GROQ_MAX_TOKENS,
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

            $detail = (string) ($response->json('error.message') ?? $response->json('error') ?? '');
            $suffix = $detail !== '' ? ": {$detail}" : '';

            throw new \RuntimeException("Groq sentiment analysis failed (HTTP {$response->status()}){$suffix}");
        }

        $json = $response->json();
        $finishReason = (string) ($json['choices'][0]['finish_reason'] ?? '');
        $content = $json['choices'][0]['message']['content'] ?? '{}';
        $decoded = json_decode($content, true);
        $extracted = is_array($decoded) ? (array) ($decoded['reviews'] ?? []) : [];

        // Filter: strictly require non-empty title/content and valid source_url from the Tavily search
        $verifiedReviews = [];
        foreach ($extracted as $rev) {
            $rawUrl = trim((string) ($rev['source_url'] ?? ''));
            $normalizedUrl = $this->normalizeUrl($rawUrl);
            $title = trim((string) ($rev['title'] ?? ''));
            $body = trim((string) ($rev['content'] ?? ''));

            if ($title === '' || $body === '' || ! isset($validUrlMap[$normalizedUrl])) {
                continue;
            }

            $canonicalUrl = $validUrlMap[$normalizedUrl];
            $rev['source_url'] = $canonicalUrl;

            // Fallback to urlDateMap or estimate from Reddit URL if posted_at was not returned
            if (empty($rev['posted_at'])) {
                if (isset($urlDateMap[$normalizedUrl])) {
                    $rev['posted_at'] = $urlDateMap[$normalizedUrl];
                } else {
                    $estimated = $this->estimateDateFromRedditUrl($canonicalUrl);
                    if ($estimated) {
                        $rev['posted_at'] = $estimated->toDateString();
                    }
                }
            }

            $verifiedReviews[] = $rev;
        }

        if (empty($verifiedReviews)) {
            Log::info("Groq returned 0 verified reviews for {$universityName}", [
                'discussions_count' => count($discussions),
                'finish_reason' => $finishReason,
                'json_error' => json_last_error_msg(),
                'extracted_count' => count($extracted),
                'sample_urls' => array_slice(array_values($validUrlMap), 0, 5),
            ]);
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
        // Delete only old aggregated reviews (>1 year old AND 0 votes); never touch student-submitted platform reviews
        Review::where('university_id', $university->university_id)
            ->where('source', '!=', 'platform')
            ->whereNotIn('review_id', $retainedIds)
            ->delete();

        // INSERTION RULE:
        // Add new reviews while avoiding duplicate titles or duplicate source URLs
        $createdReviews = [];
        foreach ($newReviewsData as $item) {
            $title = mb_substr(trim((string) ($item['title'] ?? 'Campus Review')), 0, 255);
            $sourceUrl = ! empty($item['source_url']) ? trim((string) $item['source_url']) : null;

            if (in_array(strtolower($title), $existingTitles, true)) {
                continue; // Skip duplicate title
            }

            if ($sourceUrl && in_array($sourceUrl, $existingUrls, true)) {
                continue; // Skip duplicate source URL
            }

            $sentiment = in_array(strtolower((string) ($item['sentiment'] ?? '')), ['positive', 'constructive'], true)
                ? strtolower((string) $item['sentiment'])
                : 'positive';

            $tags = is_array($item['tags'] ?? null) ? $item['tags'] : ['Campus Life'];
            $program = ! empty($item['academic_program']) && $item['academic_program'] !== 'General / Campus-wide'
                ? mb_substr(trim((string) $item['academic_program']), 0, 120)
                : null;
            $authorRole = mb_substr(trim((string) ($item['author_role'] ?? 'Anonymous Student')), 0, 50) ?: 'Anonymous Student';
            $yearLevel = ! empty($item['year_level']) ? mb_substr(trim((string) $item['year_level']), 0, 50) : null;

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
            $sourceType = $this->resolveSourceType($sourceUrl);

            $created = Review::create([
                'university_id' => $university->university_id,
                'title' => $title,
                'content' => (string) ($item['content'] ?? ''),
                'sentiment' => $sentiment,
                'author_role' => $authorRole,
                'academic_program' => $program,
                'year_level' => $yearLevel,
                'tags' => array_values($tags),
                'helpful_count' => 0,
                'source' => $sourceType,
                'source_url' => $sourceUrl,
                'is_approved' => true,
                'created_at' => $reviewTimestamp,
                'updated_at' => $reviewTimestamp,
            ]);

            $createdReviews[] = $created;
            $existingTitles[] = strtolower($title);
            if ($sourceUrl) {
                $existingUrls[] = $sourceUrl;
            }
        }

        // ENFORCE MAXIMUM REVIEWS CAP (default 5):
        // Retain the top aggregated reviews prioritizing community votes, then newest timestamps
        $allSyncedReviews = Review::where('university_id', $university->university_id)
            ->where('source', '!=', 'platform')
            ->orderByDesc('helpful_count')
            ->orderByDesc('created_at')
            ->get();

        if ($allSyncedReviews->count() > $maxNewReviews) {
            $excessIds = $allSyncedReviews->slice($maxNewReviews)->pluck('review_id')->all();
            Review::whereIn('review_id', $excessIds)->delete();
        }

        if (empty($createdReviews)) {
            Log::info("Review sync inserted 0 new rows for {$university->name}", [
                'groq_reviews_count' => count($newReviewsData),
                'existing_reviews_count' => $existingReviews->count(),
            ]);
        }

        return $createdReviews;
    }

    /**
     * Normalize a URL for resilient comparison across search results and LLM output.
     */
    private function normalizeUrl(string $url): string
    {
        return rtrim(trim($url), '/');
    }

    /**
     * Classify aggregated review source as 'reddit' for Reddit URLs or 'web' for other public sources.
     */
    private function resolveSourceType(?string $sourceUrl): string
    {
        if (! $sourceUrl) {
            return 'web';
        }

        $host = strtolower((string) parse_url($sourceUrl, PHP_URL_HOST));

        return $host === 'reddit.com' || str_ends_with($host, '.reddit.com') ? 'reddit' : 'web';
    }
}
