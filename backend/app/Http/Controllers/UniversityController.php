<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\UniversityResource;
use App\Models\Course;
use App\Models\Student;
use App\Models\University;
use App\Models\User;
use App\Services\UniversityAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class UniversityController extends Controller
{
    /**
     * List universities, optionally filtered.
     *
     * Query params:
     *  - course_id: exact course (selected from the dropdown)
     *  - course:    free-text course search (name or code, e.g. "BSIT", "BS Computer Science")
     *  - location:  free-text location search against address / name (accent-insensitive, "Binan" == "Biñan")
     *  - type:      "public" or "private" (matches the start of institution_type; anything else = both)
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = University::query()
            ->where('is_approved', true)
            ->withCount('courses')
            ->orderBy('name');

        $courseId = $request->integer('course_id');
        $courseText = trim((string) $request->query('course', ''));
        $location = trim((string) $request->query('location', ''));
        $type = strtolower(trim((string) $request->query('type', '')));

        if ($courseId > 0) {
            $query->whereHas('courses', fn ($q) => $q->where('courses.course_id', $courseId));
        } elseif ($courseText !== '') {
            $patterns = Course::searchPatterns($courseText);
            $query->whereHas('courses', function ($q) use ($patterns) {
                $q->where(function ($w) use ($patterns) {
                    foreach ($patterns as $p) {
                        $w->orWhere('courses.course_name', 'ILIKE', '%'.Course::escapeLike($p).'%');
                    }
                });
            });
        }

        if (in_array($type, ['public', 'private'], true)) {
            $query->where('institution_type', 'ILIKE', $type.'%');
        }

        if ($location !== '') {
            $loc = '%'.Course::escapeLike($this->normalizeText($location)).'%';
            $query->where(function ($w) use ($loc) {
                $w->whereRaw("translate(lower(coalesce(address, '')), 'ñÑ', 'nn') LIKE ?", [$loc])
                    ->orWhereRaw("translate(lower(name), 'ñÑ', 'nn') LIKE ?", [$loc]);
            });
        }

        $totalCount = (clone $query)->count();

        if ($request->has('page') || $request->has('per_page')) {
            $perPage = min(max((int) $request->input('per_page', 24), 1), 100);
            return UniversityResource::collection($query->paginate($perPage));
        }

        // Allow callers (e.g. school finder / admin) to fetch catalog without silent truncation
        $limitInput = $request->query('limit');
        $limit = ($limitInput === 'all' || ! $limitInput) ? 1000 : min(max((int) $limitInput, 1), 1000);

        return UniversityResource::collection($query->limit($limit)->get())->additional([
            'meta' => [
                'total_schools' => $totalCount,
                'returned' => min($limit, $totalCount),
            ],
        ]);
    }

    /**
     * Maximum number of course bookmarks a single student can save per university.
     */
    public const MAX_SAVED_COURSES_PER_UNIVERSITY = 5;

    /**
     * Resolve the authenticated student profile from Sanctum bearer token or request session.
     */
    private function resolveStudent(Request $request): ?Student
    {
        /** @var User|null $user */
        $user = auth('sanctum')->user() ?? $request->user();

        if (! $user || $user->role_name !== 'student') {
            return null;
        }

        return $user->student;
    }

    /**
     * Single university profile with all offered courses.
     */
    public function show(Request $request, int $id, UniversityAnalyticsService $analyticsService): JsonResponse
    {
        $university = University::with('courses.category')
            ->withCount('courses')
            ->where('is_approved', true)
            ->find($id);

        if (! $university) {
            return response()->json(['message' => 'University not found'], 404);
        }

        // Record daily visit summary (university_views) with channel and unique user visit (university_unique_views)
        // Only prospective students (registered students or unregistered guests) are counted; admin and institution accounts are excluded.
        /** @var User|null $user */
        $user = auth('sanctum')->user() ?? $request->user();
        $channel = $request->query('channel');
        $analyticsService->recordView($university, $user, is_string($channel) ? $channel : null);

        return response()->json(['data' => new UniversityResource($university)]);
    }

    /**
     * Get list of course IDs bookmarked by the authenticated student for this university.
     */
    public function savedCourses(Request $request, int $id): JsonResponse
    {
        $student = $this->resolveStudent($request);
        if (! $student) {
            return response()->json(['data' => []]);
        }

        $courseIds = DB::table('saved_courses')
            ->where('student_id', $student->student_id)
            ->where('university_id', $id)
            ->pluck('course_id');

        return response()->json(['data' => $courseIds]);
    }

    /**
     * Record or toggle student interest / bookmark for a course offered by a university.
     */
    public function toggleCourseInterest(Request $request, int $id, int $courseId): JsonResponse
    {
        $offering = DB::table('course_offerings')
            ->where('university_id', $id)
            ->where('course_id', $courseId)
            ->first();

        if (! $offering) {
            return response()->json(['message' => 'This program is not offered by the selected university.'], 404);
        }

        $isInterested = $request->boolean('interested', true);

        /** @var User|null $user */
        $user = auth('sanctum')->user() ?? $request->user();
        if (! $user) {
            return response()->json(['message' => 'Please log in with a student account to bookmark courses.'], 401);
        }

        $student = $this->resolveStudent($request);
        if (! $student) {
            return response()->json(['message' => 'Only student accounts can bookmark courses.'], 403);
        }

        return DB::transaction(function () use ($id, $courseId, $student, $isInterested) {
            // Lock the student row to prevent concurrent bookmark race conditions safely across PostgreSQL/MySQL
            DB::table('students')->where('student_id', $student->student_id)->lockForUpdate()->first();

            $alreadySaved = DB::table('saved_courses')
                ->where('student_id', $student->student_id)
                ->where('university_id', $id)
                ->where('course_id', $courseId)
                ->exists();

            if ($isInterested && ! $alreadySaved) {
                $savedCount = DB::table('saved_courses')
                    ->where('student_id', $student->student_id)
                    ->where('university_id', $id)
                    ->count();

                if ($savedCount >= self::MAX_SAVED_COURSES_PER_UNIVERSITY) {
                    return response()->json([
                        'message' => 'You can bookmark a maximum of '.self::MAX_SAVED_COURSES_PER_UNIVERSITY.' programs per university.',
                        'max_limit' => self::MAX_SAVED_COURSES_PER_UNIVERSITY,
                    ], 422);
                }

                DB::table('saved_courses')->insert([
                    'student_id' => $student->student_id,
                    'university_id' => $id,
                    'course_id' => $courseId,
                    'date' => now()->toDateString(),
                ]);
            } elseif (! $isInterested && $alreadySaved) {
                DB::table('saved_courses')
                    ->where('student_id', $student->student_id)
                    ->where('university_id', $id)
                    ->where('course_id', $courseId)
                    ->delete();
            }

            $newCount = (int) DB::table('saved_courses')
                ->where('university_id', $id)
                ->where('course_id', $courseId)
                ->count();

            return response()->json([
                'message' => $isInterested ? 'Course bookmarked successfully' : 'Course bookmark removed',
                'university_id' => $id,
                'course_id' => $courseId,
                'save_count' => $newCount,
            ]);
        });
    }

    private function normalizeText(string $value): string
    {
        return str_replace(['ñ', 'Ñ'], 'n', mb_strtolower($value));
    }
}
