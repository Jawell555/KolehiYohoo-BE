<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\CourseResource;
use App\Http\Resources\UniversityResource;
use App\Mail\CourseProgramsAddedMail;
use App\Models\CourseProgramRequest;
use App\Models\University;
use App\Services\CourseCatalogService;
use App\Services\CourseProgramRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class CourseProgramRequestController extends Controller
{
    public function storeForInstitution(
        Request $request,
        CourseProgramRequestService $requestService,
        CourseCatalogService $courseCatalog,
    ): JsonResponse {
        $institution = $request->user()->institution;

        if (! $institution || ! $institution->is_approved) {
            return response()->json(['message' => 'Approved institution account required.'], 403);
        }

        $validated = $request->validate([
            'university_id' => 'required|integer',
            'course_ids' => 'nullable|array|max:500',
            'course_ids.*' => 'integer|exists:courses,course_id',
            'programs' => 'nullable|array|max:500',
            'programs.*.course_name' => 'required|string|min:2|max:200',
            'programs.*.category_name' => 'nullable|string|max:100',
        ]);

        $university = University::query()
            ->where('institution_id', $institution->institution_id)
            ->findOrFail($validated['university_id']);

        return DB::transaction(function () use ($request, $university, $validated, $requestService, $courseCatalog) {
            $catalog = $courseCatalog->coursesByNormalizedName();
            $requestResult = $requestService->queueMissingPrograms(
                $university,
                $request->user(),
                $validated['programs'] ?? [],
                $catalog,
            );
            $requestedCourseIds = collect($validated['course_ids'] ?? [])
                ->merge($requestResult['matched_course_ids'])
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
            $currentCourseIds = $university->is_approved
                ? collect(($university->pending_edit ?? [])['course_ids'] ?? $university->courses()->pluck('courses.course_id'))
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->sort()
                    ->values()
                    ->all()
                : $university->courses()
                    ->pluck('courses.course_id')
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

            if ($university->is_approved) {
                $pending = $university->pending_edit ?? [];
                $newCourseIds = collect($currentCourseIds)
                    ->merge($requestedCourseIds)
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                if ($newCourseIds !== $currentCourseIds) {
                    $pending['course_ids'] = $newCourseIds;
                    $pending['submitted_at'] = now()->toISOString();
                    $university->update([
                        'pending_edit' => $pending,
                        'edit_status' => 'pending',
                        'edit_rejection_reason' => null,
                        'updated_by' => $request->user()->id,
                    ]);
                }

            } else {
                $university->courses()->syncWithoutDetaching($requestedCourseIds);
            }

            $addedCount = count(array_diff($requestedCourseIds, $currentCourseIds));
            $isPending = $university->edit_status === 'pending';
            $freshUniversity = $university->fresh(['courses.category']);
            $universityData = (new UniversityResource($freshUniversity))->resolve();
            $courses = $isPending
                ? ($universityData['proposed_courses'] ?? [])
                : ($universityData['courses'] ?? []);

            $messageParts = [];
            if ($addedCount > 0) {
                $messageParts[] = $isPending
                    ? "{$addedCount} existing program(s) submitted for administrator approval."
                    : "{$addedCount} existing program(s) added.";
            }
            if ($requestResult['requests_created'] > 0) {
                $messageParts[] = "{$requestResult['requests_created']} new program request(s) added to the administrator review queue.";
            }
            if ($requestResult['duplicates_skipped'] > 0) {
                $messageParts[] = "{$requestResult['duplicates_skipped']} duplicate request(s) skipped.";
            }
            if ($messageParts === []) {
                $messageParts[] = 'No new programs were added; all entries were already linked or requested.';
            }

            return response()->json([
                'message' => implode(' ', $messageParts),
                'courses' => $courses,
                'proposed_courses' => $isPending ? $courses : null,
                'university' => $universityData,
                'edit_status' => $isPending ? 'pending' : null,
                'course_requests_created' => $requestResult['requests_created'],
                'duplicates_skipped' => $requestResult['duplicates_skipped'],
            ]);
        });
    }

    public function index(): JsonResponse
    {
        $requests = CourseProgramRequest::query()
            ->with(['university', 'institution', 'requestedBy'])
            ->where('status', 'pending')
            ->orderBy('created_at')
            ->get()
            ->map(fn (CourseProgramRequest $request) => [
                'id' => $request->id,
                'course_name' => $request->course_name,
                'category_name' => $request->category_name,
                'university_id' => $request->university_id,
                'university_name' => $request->university?->name,
                'institution_name' => $request->institution?->institution_name,
                'requested_by' => $request->requestedBy?->display_name,
                'requested_at' => $request->created_at?->toISOString(),
            ]);

        return response()->json(['data' => $requests]);
    }

    public function approve(
        Request $request,
        int $id,
        CourseCatalogService $courseCatalog,
    ): JsonResponse {
        $result = DB::transaction(function () use ($request, $id, $courseCatalog) {
            $programRequest = CourseProgramRequest::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if ($programRequest->status !== 'pending') {
                abort(409, 'This program request has already been reviewed.');
            }

            $university = University::query()
                ->with(['institution.user'])
                ->lockForUpdate()
                ->findOrFail($programRequest->university_id);
            $catalog = $courseCatalog->coursesByNormalizedName();
            [$course] = $courseCatalog->findOrCreateCourse(
                $programRequest->course_name,
                $programRequest->category_name,
                $catalog,
            );

            $university->courses()->syncWithoutDetaching([$course->course_id]);
            $programRequest->update([
                'status' => 'approved',
                'resolved_course_id' => $course->course_id,
                'reviewed_by_user_id' => $request->user()->id,
                'reviewed_at' => now(),
            ]);

            return [
                'program_request' => $programRequest->fresh(['institution.user']),
                'university' => $university,
                'course' => $course,
            ];
        });

        $institution = $result['program_request']->institution;
        $email = $institution?->user?->email;
        $notificationSent = false;

        if ($email) {
            try {
                $recipientName = trim(($institution->first_name ?? '').' '.($institution->last_name ?? ''));
                Mail::to($email)->send(new CourseProgramsAddedMail(
                    $recipientName ?: $institution->institution_name,
                    $result['university']->name,
                    [$result['course']->course_name],
                ));
                $notificationSent = true;
            } catch (\Throwable $exception) {
                Log::warning('Course program was added, but the institution notification failed.', [
                    'course_program_request_id' => $id,
                    'exception' => $exception,
                ]);
            }
        }

        return response()->json([
            'message' => $notificationSent
                ? 'Program added to the catalog and university; the institution was notified.'
                : 'Program added to the catalog and university, but the institution could not be notified.',
            'course' => (new CourseResource($result['course']->loadCount('universities')))->resolve(),
            'institution_notified' => $notificationSent,
        ]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'admin_note' => 'nullable|string|max:500',
        ]);

        $programRequest = CourseProgramRequest::query()->findOrFail($id);

        if ($programRequest->status !== 'pending') {
            return response()->json(['message' => 'This program request has already been reviewed.'], 409);
        }

        $programRequest->update([
            'status' => 'rejected',
            'reviewed_by_user_id' => $request->user()->id,
            'admin_note' => $validated['admin_note'] ?? null,
            'reviewed_at' => now(),
        ]);

        return response()->json(['message' => 'Program request declined.']);
    }
}
