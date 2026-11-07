<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreReviewRequest;
use App\Models\Review;
use App\Models\University;
use App\Services\RedditReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ReviewController extends Controller
{
    /**
     * List all approved reviews for a university.
     * Supports automatic fallback to general/main campus reviews if a branch has < 3 reviews.
     */
    public function index(Request $request, int $id): JsonResponse
    {
        $university = University::where('is_approved', true)->find($id);

        if (! $university) {
            return response()->json(['message' => 'University not found'], 404);
        }

        $query = Review::query()
            ->where('university_id', $id)
            ->where('is_approved', true);

        $sentiment = strtolower(trim((string) $request->query('sentiment', '')));
        if (in_array($sentiment, ['positive', 'constructive'], true)) {
            $query->where('sentiment', $sentiment);
        }

        $tag = trim((string) $request->query('tag', ''));
        if ($tag !== '') {
            $query->whereJsonContains('tags', $tag);
        }

        $sort = strtolower(trim((string) $request->query('sort', 'newest')));
        if ($sort === 'helpful') {
            $query->orderByDesc('helpful_count')->orderByDesc('created_at');
        } else {
            $query->orderByDesc('created_at');
        }

        $actualTotalCount = (clone $query)->count();

        $page = max((int) $request->input('page', 1), 1);
        $perPage = min(max((int) $request->input('per_page', 100), 1), 200);
        $reviews = $query->skip(($page - 1) * $perPage)->take($perPage)->get();
        $isFallback = false;
        $fallbackCampusName = null;

        // If the branch has fewer than 3 reviews, supplement with general system-wide reviews
        if ($reviews->count() < 3) {
            $parent = $this->findParentUniversity($university);
            if ($parent && ($parent->reviews_count ?? 0) > 0) {
                $parentQuery = Review::query()
                    ->where('university_id', $parent->university_id)
                    ->where('is_approved', true);

                if (in_array($sentiment, ['positive', 'constructive'], true)) {
                    $parentQuery->where('sentiment', $sentiment);
                }

                if ($tag !== '') {
                    $parentQuery->whereJsonContains('tags', $tag);
                }

                if ($sort === 'helpful') {
                    $parentQuery->orderByDesc('helpful_count')->orderByDesc('created_at');
                } else {
                    $parentQuery->orderByDesc('created_at');
                }

                $needed = 5 - $reviews->count();
                $parentReviews = $parentQuery->take($needed)->get();

                if ($parentReviews->isNotEmpty()) {
                    $isFallback = true;
                    $fallbackCampusName = $parent->name;
                    foreach ($parentReviews as $pr) {
                        $pr->is_system_wide = true;
                        $pr->source_campus_name = $parent->name;
                        $reviews->push($pr);
                    }
                }
            }
        }

        $userId = auth('sanctum')->id() ?? $request->user()?->id;
        $votedMap = [];
        if ($userId && $reviews->isNotEmpty()) {
            $reviewIds = $reviews->pluck('review_id')->all();
            $votedMap = DB::table('review_helpful_votes')
                ->where('user_id', $userId)
                ->whereIn('review_id', $reviewIds)
                ->pluck('review_id')
                ->flip()
                ->all();
        }

        $data = $reviews->map(function (Review $r) use ($votedMap): array {
            $hasVoted = isset($votedMap[$r->review_id]);
            $isSystemWide = (bool) ($r->is_system_wide ?? false);
            $sourceCampus = $r->source_campus_name ?? null;

            return $r->toApiArray($hasVoted, $isSystemWide, $sourceCampus);
        })->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'is_fallback' => $isFallback,
                'fallback_campus' => $fallbackCampusName,
                'total_count' => $actualTotalCount,
                'page' => $page,
                'per_page' => $perPage,
                'last_page' => (int) ceil(max($actualTotalCount, 1) / $perPage),
            ],
        ]);
    }

    /**
     * Find a parent or system-wide main campus for satellite/branch campuses.
     */
    protected function findParentUniversity(University $university): ?University
    {
        // 1. Same institution account if linked
        if ($university->institution_id) {
            $candidate = University::where('institution_id', $university->institution_id)
                ->where('university_id', '!=', $university->university_id)
                ->where('is_approved', true)
                ->withCount(['reviews' => fn ($q) => $q->where('is_approved', true)])
                ->orderByDesc('reviews_count')
                ->first();

            if ($candidate && $candidate->reviews_count > 0) {
                return $candidate;
            }
        }

        // 2. Base abbreviation or brand matching (e.g. "PUP-Biñan" -> "PUP", "Polytechnic University...")
        $baseAbbr = $university->abbreviation ? trim(explode('-', $university->abbreviation)[0]) : null;
        $baseName = trim((string) preg_split('/[–—\-]/u', $university->name)[0]);

        $query = University::where('university_id', '!=', $university->university_id)
            ->where('is_approved', true);

        $query->where(function ($q) use ($baseAbbr, $baseName) {
            if ($baseAbbr && strlen($baseAbbr) >= 3) {
                $q->orWhere('abbreviation', 'ILIKE', "{$baseAbbr}%")
                    ->orWhere('name', 'ILIKE', "{$baseAbbr}%")
                    ->orWhere('name', 'ILIKE', "%{$baseAbbr}%");
            }
            if ($baseName && strlen($baseName) >= 4) {
                $q->orWhere('name', 'ILIKE', "{$baseName}%");
            }
        });

        return $query->withCount(['reviews' => fn ($q) => $q->where('is_approved', true)])
            ->orderByDesc('reviews_count')
            ->first();
    }

    /**
     * Submit an anonymous student review for a university.
     */
    public function store(StoreReviewRequest $request, int $id): JsonResponse
    {
        $university = University::where('is_approved', true)->find($id);

        if (! $university) {
            return response()->json(['message' => 'University not found'], 404);
        }

        $user = auth('sanctum')->user() ?? $request->user();
        if (! $user) {
            return response()->json(['message' => 'Please sign in to submit a review.'], 401);
        }

        if (! $user->student || ! $user->isStudent()) {
            return response()->json(['message' => 'Only student accounts can submit reviews.'], 403);
        }

        $studentId = $user->student->student_id;

        // Prevent duplicate reviews from the same student for the same university
        $hasExisting = Review::where('university_id', $id)
            ->where('student_id', $studentId)
            ->exists();

        if ($hasExisting) {
            return response()->json([
                'message' => 'You have already submitted a review for this university.',
            ], 422);
        }

        // Server-derived author identity label
        $authorRole = ! empty($user->email_verified_at) ? 'Verified Student' : 'Student';
        if (! empty($user->student->school_name)) {
            $authorRole .= ' ('.$user->student->school_name.')';
        }

        /** @var Review $review */
        $review = Review::create([
            'university_id' => $id,
            'student_id' => $studentId,
            'title' => $request->validated('title'),
            'content' => $request->validated('content'),
            'sentiment' => $request->validated('sentiment'),
            'author_role' => $authorRole,
            'academic_program' => $request->validated('academic_program'),
            'year_level' => $request->validated('year_level'),
            'tags' => $request->validated('tags') ?: [],
            'helpful_count' => 0,
            'source' => 'platform',
            'is_approved' => true,
        ]);

        return response()->json([
            'message' => 'Review submitted successfully',
            'data' => $review->toApiArray(),
        ], 201);
    }

    /**
     * Toggle the helpful vote for a review with the review_helpful_votes table.
     */
    public function helpful(Request $request, int $id): JsonResponse
    {
        $userId = auth('sanctum')->id() ?? $request->user()?->id;

        if (! $userId) {
            return response()->json(['message' => 'Please sign in to vote on reviews.'], 401);
        }

        return DB::transaction(function () use ($id, $userId) {
            $review = Review::lockForUpdate()->find($id);

            if (! $review) {
                return response()->json(['message' => 'Review not found'], 404);
            }

            $existing = DB::table('review_helpful_votes')
                ->where('review_id', $id)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                DB::table('review_helpful_votes')
                    ->where('review_id', $id)
                    ->where('user_id', $userId)
                    ->delete();

                $newCount = max(0, (int) $review->helpful_count - 1);
                $review->update(['helpful_count' => $newCount]);

                return response()->json([
                    'message' => 'Vote removed',
                    'helpful_count' => $newCount,
                    'userHasVoted' => false,
                ]);
            }

            DB::table('review_helpful_votes')->insert([
                'review_id' => $id,
                'user_id' => $userId,
                'created_at' => now(),
            ]);

            $newCount = (int) $review->helpful_count + 1;
            $review->update(['helpful_count' => $newCount]);

            return response()->json([
                'message' => 'Vote recorded',
                'helpful_count' => $newCount,
                'userHasVoted' => true,
            ]);
        });
    }

    /**
     * Admin action: Sync Reddit reviews for a single university.
     */
    public function syncReviews(int $id, RedditReviewService $service): JsonResponse
    {
        $university = University::where('is_approved', true)->find($id);

        if (! $university) {
            return response()->json(['message' => 'University not found'], 404);
        }

        try {
            $saved = $service->syncUniversityReviews($university);

            return response()->json([
                'message' => 'Successfully synced '.count($saved)." reviews for {$university->name}",
                'count' => count($saved),
                'data' => array_map(fn (Review $r): array => $r->toApiArray(), $saved),
            ]);
        } catch (\Throwable $e) {
            $statusCode = str_contains($e->getMessage(), '429') || str_contains($e->getMessage(), 'limit') ? 429 : 500;

            return response()->json([
                'message' => $e->getMessage(),
            ], $statusCode);
        }
    }

    /**
     * Admin action: Sync Reddit reviews for all approved universities.
     */
    public function syncAllReviews(): JsonResponse
    {
        $count = University::where('is_approved', true)->count();
        \App\Jobs\SyncAllReviewsJob::dispatch();

        return response()->json([
            'message' => "Bulk review synchronization has been queued in the background for {$count} universities.",
            'total_schools' => $count,
        ], 202);
    }
}
