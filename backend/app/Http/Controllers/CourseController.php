<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\CourseResource;
use App\Models\Course;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CourseController extends Controller
{
    /**
     * All courses that are offered by at least one university (or all courses when ?all=1).
     * Used to populate the course search dropdown and institution program offerings.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Course::query()->with('category');

        if (! $request->boolean('all')) {
            $query->whereHas('universities');
        }

        $courses = $query
            ->withCount('universities')
            ->orderBy('course_name')
            ->get();

        return response()->json(['data' => CourseResource::collection($courses)]);
    }
}
