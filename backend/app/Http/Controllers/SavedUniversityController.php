<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\UniversityResource;
use App\Models\University;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SavedUniversityController extends Controller
{
    /**
     * List the authenticated student's saved universities.
     */
    public function index(Request $request): JsonResponse
    {
        $student = $request->user()?->student;
        if (! $student) {
            return response()->json(['data' => []]);
        }

        $ids = DB::table('saved_universities')
            ->where('student_id', $student->student_id)
            ->pluck('university_id');

        $universities = University::where('is_approved', true)
            ->with(['institution:institution_id,institution_name'])
            ->withCount('courses')
            ->whereIn('university_id', $ids)
            ->orderBy('name')
            ->get();

        return response()->json(['data' => UniversityResource::collection($universities)]);
    }

    /**
     * Save a university for the authenticated student.
     */
    public function store(Request $request, int $id): JsonResponse
    {
        $student = $request->user()?->student;
        if (! $student) {
            return response()->json(['message' => 'Only student accounts can save schools.'], 403);
        }

        if (! University::whereKey($id)->where('is_approved', true)->exists()) {
            return response()->json(['message' => 'University not found'], 404);
        }

        DB::table('saved_universities')->insertOrIgnore([
            'student_id' => $student->student_id,
            'university_id' => $id,
        ]);

        return response()->json(['message' => 'School saved', 'university_id' => $id], 201);
    }

    /**
     * Remove a saved university for the authenticated student.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $student = $request->user()?->student;
        if (! $student) {
            return response()->json(['message' => 'Only student accounts can save schools.'], 403);
        }

        DB::table('saved_universities')
            ->where('student_id', $student->student_id)
            ->where('university_id', $id)
            ->delete();

        return response()->json(['message' => 'School removed', 'university_id' => $id]);
    }
}
