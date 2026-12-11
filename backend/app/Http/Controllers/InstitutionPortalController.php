<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\CourseResource;
use App\Http\Resources\InstitutionResource;
use App\Http\Resources\RequirementTypeResource;
use App\Http\Resources\UniversityResource;
use App\Models\Course;
use App\Models\InstitutionAppeal;
use App\Models\RequirementType;
use App\Models\University;
use App\Services\CloudinaryService;
use App\Services\CourseProgramRequestService;
use App\Services\UniversityAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class InstitutionPortalController extends Controller
{
    private function validateCourseAcronymIds(array $acronyms, array $courseIds): void
    {
        $allowedIds = array_fill_keys(array_map('strval', array_map('intval', $courseIds)), true);
        foreach (array_keys($acronyms) as $courseId) {
            $normalizedId = (string) (int) $courseId;
            if (! ctype_digit((string) $courseId) || ! isset($allowedIds[$normalizedId])) {
                throw ValidationException::withMessages([
                    "course_acronyms.{$courseId}" => 'Acronym changes can only target programs in this university.',
                ]);
            }
        }
    }

    /**
     * Get university profile that belongs to the authenticated institution.
     */
    public function mySchools(Request $request): JsonResponse
    {
        $institution = $request->user()->institution;

        if (! $institution || ! $institution->is_approved) {
            return response()->json(['message' => 'Approved institution account required.'], 403);
        }

        $query = University::with(['courses.category', 'requirementTypes'])
            ->where('institution_id', $institution->institution_id)
            ->latest('university_id');

        if ($request->has('limit')) {
            $limit = max(1, min(100, $request->integer('limit')));
            $query->limit($limit);
        }

        $universities = $query->get();

        return response()->json([
            'institution' => new InstitutionResource($institution),
            'universities' => UniversityResource::collection($universities),
            'total' => University::where('institution_id', $institution->institution_id)->count(),
        ]);
    }

    public function deleteUniversity(Request $request, int $id): JsonResponse
    {
        $institution = $request->user()->institution;

        if (! $institution || ! $institution->is_approved) {
            return response()->json(['message' => 'Approved institution account required.'], 403);
        }

        $university = University::where('institution_id', $institution->institution_id)
            ->find($id);

        if (! $university) {
            return response()->json(['message' => 'University not found.'], 404);
        }

        $university->courses()->detach();
        $university->delete();

        return response()->json([
            'message' => 'University deleted successfully.',
            'university_id' => $id,
        ]);
    }

    /**
     * Update school profile info (website, address, contact, tuition).
     */
    public function updateSchool(Request $request): JsonResponse
    {
        $institution = $request->user()->institution;

        if (! $institution || ! $institution->is_approved) {
            return response()->json(['message' => 'Approved institution account required.'], 403);
        }

        $university = University::where('institution_id', $institution->institution_id)
            ->when($request->input('university_id') ?? $request->input('id'), fn ($query, $id) => $query->where('university_id', $id))
            ->first();

        if (! $university) {
            return response()->json([
                'message' => 'No university record linked to this institution yet. Contact admin to create a university.',
            ], 404);
        }

        $validated = $request->validate([
            'university_id' => 'nullable|integer',
            'name' => 'nullable|string|min:2|max:100',
            'website' => 'nullable|url:http,https|max:120',
            'address' => 'nullable|string|max:150',
            'abbreviation' => 'nullable|string|max:15',
            'cover_image_url' => 'nullable|url:http,https|max:500',
            'institution_type' => 'nullable|string|max:50',
            'graduate_programs' => 'nullable|string|max:2000',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'course_ids' => 'nullable|array',
            'course_ids.*' => 'integer|exists:courses,course_id',
            'course_acronyms' => 'nullable|array|max:500',
            'course_acronyms.*' => 'nullable|string|max:50',
            'requirement_ids' => 'nullable|array',
            'requirement_ids.*' => 'integer|exists:requirement_types,req_type_id',
        ]);

        $updateData = collect($validated)->except(['university_id', 'course_ids', 'course_acronyms', 'requirement_ids'])->toArray();

        // If the university is already approved and live:
        if ($university->is_approved) {
            // Institution type updates immediately and does not require administrator approval
            if (array_key_exists('institution_type', $validated) && $validated['institution_type'] !== null) {
                $university->institution_type = $validated['institution_type'];
            }

            // Check if any approval-required fields have changed
            $approvalFields = ['name', 'website', 'address', 'abbreviation', 'cover_image_url', 'graduate_programs', 'latitude', 'longitude'];
            $pendingChanges = collect($university->pending_edit ?? [])
                ->except('submitted_at')
                ->all();

            foreach ($approvalFields as $field) {
                if (array_key_exists($field, $validated)) {
                    $currentVal = (string) ($university->{$field} ?? '');
                    $newVal = (string) ($validated[$field] ?? '');
                    if ($currentVal !== $newVal) {
                        $pendingChanges[$field] = $validated[$field];
                    } else {
                        unset($pendingChanges[$field]);
                    }
                }
            }

            if (array_key_exists('course_ids', $validated) && is_array($validated['course_ids'])) {
                $currentCourseIds = $university->courses()->pluck('courses.course_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
                $newCourseIds = collect($validated['course_ids'])->map(fn ($id) => (int) $id)->sort()->values()->all();
                if ($currentCourseIds !== $newCourseIds) {
                    $pendingChanges['course_ids'] = $validated['course_ids'];
                } else {
                    unset($pendingChanges['course_ids']);
                }
            }

            if (array_key_exists('course_acronyms', $validated)) {
                $liveCourseIds = $university->courses()->pluck('courses.course_id')->map(fn ($id) => (int) $id)->all();
                $targetCourseIds = $validated['course_ids'] ?? ($pendingChanges['course_ids'] ?? $liveCourseIds);
                $courseAcronyms = $validated['course_acronyms'] ?? [];
                $this->validateCourseAcronymIds($courseAcronyms, $targetCourseIds);

                $liveAcronyms = $university->courses()->get()->mapWithKeys(fn (Course $course) => [
                    (int) $course->course_id => $course->pivot?->acronym,
                ])->all();
                $pendingAcronyms = $pendingChanges['course_acronyms'] ?? [];
                foreach ($courseAcronyms as $courseId => $acronym) {
                    $courseId = (int) $courseId;
                    $acronym = is_string($acronym) && trim($acronym) !== '' ? trim($acronym) : null;
                    if (($liveAcronyms[$courseId] ?? null) === $acronym) {
                        unset($pendingAcronyms[$courseId]);
                    } else {
                        $pendingAcronyms[$courseId] = $acronym;
                    }
                }

                if ($pendingAcronyms === []) {
                    unset($pendingChanges['course_acronyms']);
                } else {
                    $pendingChanges['course_acronyms'] = $pendingAcronyms;
                }
            }

            if (array_key_exists('requirement_ids', $validated) && is_array($validated['requirement_ids'])) {
                $currentReqIds = $university->requirements()->pluck('req_type_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
                $newReqIds = collect($validated['requirement_ids'])->map(fn ($id) => (int) $id)->sort()->values()->all();
                if ($currentReqIds !== $newReqIds) {
                    $pendingChanges['requirement_ids'] = $validated['requirement_ids'];
                }
            }

            if ($university->isDirty()) {
                $university->updated_by = $request->user()->id;
                $university->save();
            }

            // If no approval-required fields changed, return immediately without queueing pending_edit
            if (empty($pendingChanges)) {
                if ($university->edit_status === 'pending') {
                    $university->update([
                        'pending_edit' => null,
                        'edit_status' => null,
                        'edit_rejection_reason' => null,
                    ]);
                }
                return response()->json([
                    'message' => 'School profile updated successfully.',
                    'university' => (new UniversityResource($university->fresh(['courses.category', 'requirementTypes'])))->resolve(),
                ]);
            }

            // Otherwise, queue approval-requiring changes for admin review
            $pendingPayload = array_merge($pendingChanges, [
                'submitted_at' => now()->toISOString(),
            ]);

            $university->update([
                'pending_edit' => $pendingPayload,
                'edit_status' => 'pending',
                'edit_rejection_reason' => null,
                'updated_by' => $request->user()->id,
            ]);

            return response()->json([
                'message' => 'University edit request submitted successfully and queued for administrator approval.',
                'university' => (new UniversityResource($university->fresh(['courses.category', 'requirementTypes'])))->resolve(),
            ]);
        }

        // If the university is not yet approved (still a pending creation), update directly:
        $university->update(array_merge($updateData, [
            'updated_by' => $request->user()->id,
        ]));

        if (array_key_exists('course_ids', $validated) || array_key_exists('course_acronyms', $validated)) {
            $courseIds = $validated['course_ids'] ?? $university->courses()->pluck('courses.course_id')->map(fn ($id) => (int) $id)->all();
            $courseAcronyms = $validated['course_acronyms'] ?? [];
            $this->validateCourseAcronymIds($courseAcronyms, $courseIds);
            $university->syncCoursesWithAcronyms($courseIds, $courseAcronyms);
        }

        if (array_key_exists('requirement_ids', $validated) && is_array($validated['requirement_ids'])) {
            $university->syncRequirements($validated['requirement_ids']);
        }

        return response()->json([
            'message' => 'School profile updated successfully.',
            'university' => (new UniversityResource($university->fresh(['courses.category', 'requirementTypes'])))->resolve(),
        ]);
    }

    /**
     * Add a course to this university's offerings.
     */
    public function addCourse(Request $request): JsonResponse
    {
        $institution = $request->user()->institution;

        if (! $institution || ! $institution->is_approved) {
            return response()->json(['message' => 'Approved institution account required.'], 403);
        }

        $validated = $request->validate([
            'course_id' => 'required|integer|exists:courses,course_id',
            'university_id' => 'nullable|integer',
        ]);

        $university = University::where('institution_id', $institution->institution_id)
            ->when($validated['university_id'] ?? null, fn ($query, $id) => $query->where('university_id', $id))
            ->firstOrFail();

        if ($university->is_approved) {
            $pending = $university->pending_edit ?? [];
            $currentCourseIds = $pending['course_ids'] ?? $university->courses()->pluck('courses.course_id')->all();
            if (! in_array($validated['course_id'], $currentCourseIds, true)) {
                $currentCourseIds[] = (int) $validated['course_id'];
            }
            $pending['course_ids'] = array_values(array_unique($currentCourseIds));
            $pending['submitted_at'] = now()->toISOString();

            $university->update([
                'pending_edit' => $pending,
                'edit_status' => 'pending',
                'edit_rejection_reason' => null,
                'updated_by' => $request->user()->id,
            ]);

            $courses = CourseResource::collection(
                $university->fresh('courses.category')->courses->sortBy('course_name', SORT_NATURAL | SORT_FLAG_CASE)->values()
            );

            return response()->json([
                'message' => 'Program addition submitted and queued for administrator approval.',
                'courses' => $courses,
                'edit_status' => 'pending',
            ]);
        }

        // For unapproved universities, update directly
        $university->courses()->syncWithoutDetaching([$validated['course_id']]);

        $courses = CourseResource::collection(
            $university->fresh('courses.category')->courses->sortBy('course_name', SORT_NATURAL | SORT_FLAG_CASE)->values()
        );

        return response()->json([
            'message' => 'Course added successfully.',
            'courses' => $courses,
            'university' => $courses,
        ]);
    }

    /**
     * Remove a course from university offerings.
     */
    public function removeCourse(Request $request, int $courseId): JsonResponse
    {
        $institution = $request->user()->institution;

        if (! $institution || ! $institution->is_approved) {
            return response()->json(['message' => 'Approved institution account required.'], 403);
        }

        $university = University::where('institution_id', $institution->institution_id)
            ->when($request->input('university_id') ?? $request->query('university_id'), fn ($query, $id) => $query->where('university_id', $id))
            ->firstOrFail();

        if ($university->is_approved) {
            $pending = $university->pending_edit ?? [];
            $currentCourseIds = $pending['course_ids'] ?? $university->courses()->pluck('courses.course_id')->all();
            $pending['course_ids'] = array_values(array_filter($currentCourseIds, fn ($id) => (int) $id !== (int) $courseId));
            $pending['submitted_at'] = now()->toISOString();

            $university->update([
                'pending_edit' => $pending,
                'edit_status' => 'pending',
                'edit_rejection_reason' => null,
                'updated_by' => $request->user()->id,
            ]);

            $courses = CourseResource::collection(
                $university->fresh('courses.category')->courses->sortBy('course_name', SORT_NATURAL | SORT_FLAG_CASE)->values()
            );

            return response()->json([
                'message' => 'Program removal submitted and queued for administrator approval.',
                'courses' => $courses,
                'edit_status' => 'pending',
            ]);
        }

        $university->courses()->detach($courseId);

        $courses = CourseResource::collection(
            $university->fresh('courses.category')->courses->sortBy('course_name', SORT_NATURAL | SORT_FLAG_CASE)->values()
        );

        return response()->json([
            'message' => 'Program removed from offering',
            'courses' => $courses,
            'university' => $courses,
        ]);
    }

    /**
     * Add a requirement type to this university's requirements table.
     */
    public function addRequirement(Request $request): JsonResponse
    {
        $institution = $request->user()->institution;

        if (! $institution || ! $institution->is_approved) {
            return response()->json(['message' => 'Approved institution account required.'], 403);
        }

        $validated = $request->validate([
            'req_type_id' => 'required|integer|exists:requirement_types,req_type_id',
            'university_id' => 'nullable|integer',
        ]);

        $university = University::where('institution_id', $institution->institution_id)
            ->when($validated['university_id'] ?? null, fn ($query, $id) => $query->where('university_id', $id))
            ->firstOrFail();

        $reqTypeId = (int) $validated['req_type_id'];

        if ($university->is_approved) {
            $pending = $university->pending_edit ?? [];
            $currentReqIds = $pending['requirement_ids'] ?? $university->requirements()->pluck('req_type_id')->map(fn ($id) => (int) $id)->all();
            if (! in_array($reqTypeId, $currentReqIds, true)) {
                $currentReqIds[] = $reqTypeId;
            }
            $pending['requirement_ids'] = array_values(array_unique(array_map('intval', $currentReqIds)));
            $pending['submitted_at'] = now()->toISOString();

            $university->update([
                'pending_edit' => $pending,
                'edit_status' => 'pending',
                'edit_rejection_reason' => null,
                'updated_by' => $request->user()->id,
            ]);

            $requirements = RequirementTypeResource::collection(
                $university->fresh('requirementTypes')->requirementTypes->sortBy('requirement', SORT_NATURAL | SORT_FLAG_CASE)->values()
            );

            $proposedRequirements = RequirementTypeResource::collection(
                RequirementType::query()->whereIn('req_type_id', $pending['requirement_ids'])->orderBy('requirement')->get()
            );

            return response()->json([
                'message' => 'Requirement addition submitted and queued for administrator approval.',
                'requirements' => $requirements,
                'proposed_requirements' => $proposedRequirements,
                'edit_status' => 'pending',
            ]);
        }

        $existingIds = $university->requirements()->pluck('req_type_id')->map(fn ($id) => (int) $id)->all();
        if (! in_array($reqTypeId, $existingIds, true)) {
            $existingIds[] = $reqTypeId;
        }
        $university->syncRequirements($existingIds);

        $requirements = RequirementTypeResource::collection(
            $university->fresh('requirementTypes')->requirementTypes->sortBy('requirement', SORT_NATURAL | SORT_FLAG_CASE)->values()
        );

        return response()->json([
            'message' => 'Requirement added successfully.',
            'requirements' => $requirements,
        ]);
    }

    /**
     * Remove a requirement type from this university's requirements table.
     */
    public function removeRequirement(Request $request, int $reqTypeId): JsonResponse
    {
        $institution = $request->user()->institution;

        if (! $institution || ! $institution->is_approved) {
            return response()->json(['message' => 'Approved institution account required.'], 403);
        }

        $university = University::where('institution_id', $institution->institution_id)
            ->when($request->input('university_id') ?? $request->query('university_id'), fn ($query, $id) => $query->where('university_id', $id))
            ->firstOrFail();

        if ($university->is_approved) {
            $pending = $university->pending_edit ?? [];
            $currentReqIds = $pending['requirement_ids'] ?? $university->requirements()->pluck('req_type_id')->map(fn ($id) => (int) $id)->all();
            $pending['requirement_ids'] = array_values(array_filter(
                array_map('intval', $currentReqIds),
                fn (int $id) => $id !== $reqTypeId
            ));
            $pending['submitted_at'] = now()->toISOString();

            $university->update([
                'pending_edit' => $pending,
                'edit_status' => 'pending',
                'edit_rejection_reason' => null,
                'updated_by' => $request->user()->id,
            ]);

            $requirements = RequirementTypeResource::collection(
                $university->fresh('requirementTypes')->requirementTypes->sortBy('requirement', SORT_NATURAL | SORT_FLAG_CASE)->values()
            );

            $proposedRequirements = RequirementTypeResource::collection(
                RequirementType::query()->whereIn('req_type_id', $pending['requirement_ids'])->orderBy('requirement')->get()
            );

            return response()->json([
                'message' => 'Requirement removal submitted and queued for administrator approval.',
                'requirements' => $requirements,
                'proposed_requirements' => $proposedRequirements,
                'edit_status' => 'pending',
            ]);
        }

        $university->requirements()->where('req_type_id', $reqTypeId)->delete();

        $requirements = RequirementTypeResource::collection(
            $university->fresh('requirementTypes')->requirementTypes->sortBy('requirement', SORT_NATURAL | SORT_FLAG_CASE)->values()
        );

        return response()->json([
            'message' => 'Requirement removed successfully.',
            'requirements' => $requirements,
        ]);
    }

    /**
     * Get verification and application status for the current institution account.
     */
    public function verificationStatus(Request $request): JsonResponse
    {
        $institution = $request->user()->institution;
        if (! $institution) {
            return response()->json(['message' => 'No institution record linked to this account.'], 404);
        }

        $institution->load('appeals');

        return response()->json([
            'institution' => new InstitutionResource($institution),
            'status' => $institution->status,
            'is_approved' => $institution->is_approved,
            'rejection_reason' => $institution->rejection_reason,
            'rejected_at' => $institution->rejected_at,
            'appeal_notes' => $institution->appeal_notes,
            'appealed_at' => $institution->appealed_at,
            'document_url' => $institution->document_url,
            'appeal_document_url' => $institution->appeal_document_url,
            'appeals' => $institution->appeals,
        ]);
    }

    /**
     * Submit an appeal request with a new supporting document.
     */
    public function submitAppeal(Request $request, CloudinaryService $cloudinary): JsonResponse
    {
        $institution = $request->user()->institution;
        if (! $institution) {
            return response()->json(['message' => 'No institution profile found for this user.'], 404);
        }

        if ($institution->is_approved) {
            return response()->json(['message' => 'Your institution is already approved.'], 400);
        }

        if ($institution->status !== 'rejected') {
            return response()->json([
                'message' => 'Only rejected applications can submit an appeal request.',
                'current_status' => $institution->status,
            ], 400);
        }

        $request->validate([
            'appeal_reason' => 'required_without:reason|nullable|string|min:5|max:2000',
            'reason' => 'nullable|string|min:5|max:2000',
            'document' => 'required_without_all:appeal_document,proof_document,file|file|mimes:pdf,png,jpg,jpeg|max:10240',
            'appeal_document' => 'nullable|file|mimes:pdf,png,jpg,jpeg|max:10240',
            'proof_document' => 'nullable|file|mimes:pdf,png,jpg,jpeg|max:10240',
            'file' => 'nullable|file|mimes:pdf,png,jpg,jpeg|max:10240',
        ], [
            'document.required_without_all' => 'An updated PDF / JPG / PNG document is required for the appeal request.',
            'document.mimes' => 'The appeal document must be a PDF, PNG, JPG, or JPEG file.',
            'document.max' => 'The appeal document may not exceed 10MB in size.',
            'appeal_document.mimes' => 'The appeal document must be a PDF, PNG, JPG, or JPEG file.',
            'appeal_document.max' => 'The appeal document may not exceed 10MB in size.',
            'proof_document.mimes' => 'The appeal document must be a PDF, PNG, JPG, or JPEG file.',
            'proof_document.max' => 'The appeal document may not exceed 10MB in size.',
            'file.mimes' => 'The appeal document must be a PDF, PNG, JPG, or JPEG file.',
            'file.max' => 'The appeal document may not exceed 10MB in size.',
            'appeal_reason.required_without' => 'Please provide a reason or explanation for your appeal.',
        ]);

        $file = $request->file('document')
            ?? $request->file('appeal_document')
            ?? $request->file('proof_document')
            ?? $request->file('file');

        if (! $file) {
            return response()->json(['message' => 'A valid PDF document is required.'], 422);
        }

        $appealReason = $request->input('appeal_reason') ?? $request->input('reason');
        $originalName = $file->getClientOriginalName();
        $path = $cloudinary->storePrivateDocument(
            $file,
            'institution_appeals',
            'kolehiyohoo/institution_appeals'
        );

        return DB::transaction(function () use ($institution, $appealReason, $path, $originalName) {
            $institution->update([
                'status' => 'appealed',
                'is_approved' => false,
            ]);

            $appeal = InstitutionAppeal::create([
                'institution_id' => $institution->institution_id,
                'appeal_reason' => $appealReason,
                'document_path' => $path,
                'document_original_name' => $originalName,
                'status' => 'pending',
            ]);

            return response()->json([
                'message' => 'Appeal request submitted successfully. Our administration team will review your newly attached document.',
                'institution' => $institution->fresh(['appeals']),
                'appeal' => $appeal,
            ], 200);
        });
    }

    /**
     * Submit a request to Add a University for the institution user.
     */
    public function requestAddUniversity(Request $request, CourseProgramRequestService $courseProgramRequests): JsonResponse
    {
        $institution = $request->user()->institution;
        if (! $institution || ! $institution->is_approved) {
            return response()->json(['message' => 'Approved institution account required.'], 403);
        }

        // check pending university
        $pendingCount = University::where('institution_id', $institution->institution_id)
            ->where('status', 'pending')
            ->count();

        if ($pendingCount >= 3) {
            return response()->json([
                'message' => 'You already have 3 university requests pending review. Please wait for admin approval before submitting another.',
            ], 409);
        }

        $validated = $request->validate([
            'name' => 'required|string|min:2|max:100',
            'abbreviation' => 'nullable|string|max:15',
            'institution_type' => 'required|string|max:50',
            'address' => 'nullable|string|max:150',
            'website' => 'nullable|url:http,https|max:120',
            'cover_image_url' => 'nullable|url:http,https|max:500',
            'graduate_programs' => 'nullable|string|max:2000',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'course_ids' => 'nullable|array',
            'course_ids.*' => 'integer|exists:courses,course_id',
            'course_acronyms' => 'nullable|array|max:500',
            'course_acronyms.*' => 'nullable|string|max:50',
            'program_requests' => 'nullable|array|max:500',
            'program_requests.*.course_name' => 'required|string|min:2|max:200',
            'program_requests.*.category_name' => 'nullable|string|max:100',
            'requirement_ids' => 'nullable|array',
            'requirement_ids.*' => 'integer|exists:requirement_types,req_type_id',
        ]);

        // Prevent duplicate campus names under the same institution

        $duplicateName = University::where('institution_id', $institution->institution_id)
            ->where('name', 'ILIKE', $validated['name'])
            ->whereIn('status', ['pending', 'approved'])
            ->exists();

        if ($duplicateName) {
            return response()->json([
                'message' => 'A university or campus with this name already exists for your institution.',
            ], 409);
        }

        return DB::transaction(function () use ($institution, $validated, $request, $courseProgramRequests) {
            $university = University::create([
                'institution_id' => $institution->institution_id,
                'name' => $validated['name'],
                'abbreviation' => $validated['abbreviation'] ?? $validated['name'],
                'institution_type' => $validated['institution_type'],
                'address' => $validated['address'] ?? null,
                'website' => $validated['website'] ?? null,
                'cover_image_url' => $validated['cover_image_url'] ?? null,
                'graduate_programs' => $validated['graduate_programs'] ?? null,
                'latitude' => $validated['latitude'] ?? null,
                'longitude' => $validated['longitude'] ?? null,
                'is_approved' => false,
                'status' => 'pending',
                'rejection_reason' => null,
                'updated_by' => $request->user()->id,
            ]);

            $programRequestResult = $courseProgramRequests->queueMissingPrograms(
                $university,
                $request->user(),
                $validated['program_requests'] ?? [],
            );
            $courseIds = collect($validated['course_ids'] ?? [])
                ->merge($programRequestResult['matched_course_ids'])
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
            $courseAcronyms = $validated['course_acronyms'] ?? [];
            $this->validateCourseAcronymIds($courseAcronyms, $courseIds);

            if ($courseIds !== []) {
                $university->syncCoursesWithAcronyms($courseIds, $courseAcronyms);
            }

            if (! empty($validated['requirement_ids'])) {
                $university->syncRequirements($validated['requirement_ids']);
            }

            return response()->json([
                'message' => 'University request submitted successfully. Our administration team will review it.',
                'university' => (new UniversityResource($university->fresh(['courses.category', 'requirementTypes'])))->resolve(),
                'course_requests_created' => $programRequestResult['requests_created'],
            ], 201);
        });
    }

    /**
     * Get engagement and discovery analytics for a specific university.
     */
    public function universityAnalytics(Request $request, int $id, UniversityAnalyticsService $analyticsService): JsonResponse
    {
        $institution = $request->user()->institution;

        if (! $institution || ! $institution->is_approved) {
            return response()->json(['message' => 'Approved institution account required.'], 403);
        }

        try {
            $timeframe = (string) $request->query('timeframe', '30d');
            $analytics = $analyticsService->getUniversityAnalytics($id, $institution->institution_id, $timeframe);

            if (! $analytics) {
                return response()->json(['message' => 'University not found.'], 404);
            }

            return response()->json($analytics);
        } catch (\Throwable $e) {
            Log::error("Failed to load analytics for university {$id}: {$e->getMessage()}", ['exception' => $e]);

            return response()->json(['message' => 'Analytics data is currently unavailable for this institution.'], 500);
        }
    }
}
