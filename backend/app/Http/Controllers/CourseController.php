<?php

namespace App\Http\Controllers;

use App\Models\Course;
use Illuminate\Http\Request;

class CourseController extends Controller
{
    /**
     * All courses that are offered by at least one university (or all courses when ?all=1).
     * Used to populate the course search dropdown and institution program offerings.
     */
    public function index(Request $request)
    {
        $query = Course::query()->with('category');

        if (!$request->boolean('all')) {
            $query->whereHas('universities');
        }

        $courses = $query
            ->withCount('universities')
            ->orderBy('course_name')
            ->get()
            ->map(fn (Course $c) => $c->toApiArray() + ['university_count' => $c->universities_count])
            ->values();

        return response()->json(['data' => $courses]);
    }
}
