<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\CourseCategoryResource;
use App\Http\Resources\CourseResource;
use App\Models\Course;
use App\Models\CourseCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CourseController extends Controller
{
    /**
     * All courses that are offered by at least one university (or all courses when ?all=1).
     * Used to populate the course search dropdown and institution program offerings.
     */
    public function index(Request $request): JsonResponse
    {
        $all = $request->boolean('all');
        $cacheKey = $all ? 'catalog_courses_all' : 'catalog_courses_active';

        $data = Cache::remember($cacheKey, now()->addHours(6), function () use ($all) {
            $query = Course::query()->with('category');

            if (! $all) {
                $query->whereHas('universities');
            }

            $courses = $query
                ->withCount('universities')
                ->orderBy('course_name')
                ->get();

            return CourseResource::collection($courses)->resolve();
        });

        return response()->json(['data' => $data]);
    }

    /**
     * Admin view: return all courses with category and offering university count.
     */
    public function adminIndex(Request $request): JsonResponse
    {
        $courses = Course::query()
            ->with('category')
            ->withCount('universities')
            ->orderBy('course_name')
            ->get();

        return response()->json(['data' => CourseResource::collection($courses)]);
    }

    /**
     * List all course categories for dropdown selection.
     */
    public function categories(): JsonResponse
    {
        $data = Cache::remember('catalog_course_categories', now()->addHours(12), function () {
            $categories = CourseCategory::query()
                ->orderBy('category_name')
                ->get();

            return CourseCategoryResource::collection($categories)->resolve();
        });

        return response()->json(['data' => $data]);
    }

    /**
     * Admin bulk-imports courses and creates missing discipline categories.
     */
    public function bulkStore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'courses' => 'required|array|min:1|max:1000',
            'courses.*.course_name' => 'required|string|min:2|max:200',
            'courses.*.category_name' => 'required|string|min:2|max:100',
            'courses.*.completion_year' => 'nullable|integer|between:1,10',
        ]);

        $created = 0;
        $skipped = 0;

        DB::transaction(function () use ($validated, &$created, &$skipped) {
            foreach ($validated['courses'] as $item) {
                $courseName = trim(preg_replace('/\s+/u', ' ', $item['course_name']));
                $categoryName = trim(preg_replace('/\s+/u', ' ', $item['category_name']));

                $category = CourseCategory::whereRaw('LOWER(category_name) = ?', [mb_strtolower($categoryName)])->first();
                if (! $category) {
                    $category = CourseCategory::create(['category_name' => $categoryName]);
                }

                if (Course::whereRaw('LOWER(course_name) = ?', [mb_strtolower($courseName)])->exists()) {
                    $skipped++;
                    continue;
                }

                Course::create([
                    'course_name' => $courseName,
                    'category_id' => $category->category_id,
                    'completion_year' => $item['completion_year'] ?? 4,
                ]);
                $created++;
            }
        });

        Cache::forget('catalog_courses_all');
        Cache::forget('catalog_courses_active');
        Cache::forget('catalog_course_categories');

        return response()->json([
            'message' => "Imported {$created} course(s); skipped {$skipped} duplicate(s).",
            'created' => $created,
            'skipped' => $skipped,
        ]);
    }

    /**
     * Admin creates a new course.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'course_name' => 'required|string|min:2|max:200|unique:courses,course_name',
            'completion_year' => 'nullable|integer|between:1,10',
            'category_id' => 'required|integer|exists:course_categories,category_id',
        ]);

        $course = Course::create($validated);
        $course->load('category')->loadCount('universities');

        return response()->json([
            'message' => 'Course created successfully.',
            'data' => (new CourseResource($course))->resolve(),
        ], 201);
    }

    /**
     * Admin updates an existing course.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $course = Course::findOrFail($id);

        $validated = $request->validate([
            'course_name' => 'required|string|min:2|max:200|unique:courses,course_name,'.$id.',course_id',
            'completion_year' => 'nullable|integer|between:1,10',
            'category_id' => 'required|integer|exists:course_categories,category_id',
        ]);

        $course->update($validated);
        $course->load('category')->loadCount('universities');

        return response()->json([
            'message' => 'Course updated successfully.',
            'data' => (new CourseResource($course))->resolve(),
        ]);
    }

    /**
     * Admin deletes a course (only if not offered by any university).
     */
    public function destroy(int $id): JsonResponse
    {
        $course = Course::findOrFail($id);

        if ($course->universities()->exists()) {
            return response()->json([
                'message' => 'Cannot delete a course that is currently offered by universities. Please remove it from universities first.',
            ], 422);
        }

        $course->delete();

        return response()->json(['message' => 'Course deleted successfully.']);
    }
}
