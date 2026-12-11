<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\InstitutionResource;
use App\Http\Resources\UniversityResource;
use App\Mail\ApproveMail;
use App\Mail\CourseProgramsAddedMail;
use App\Mail\RejectMail;
use App\Models\Course;
use App\Models\Institution;
use App\Models\RequirementType;
use App\Models\Student;
use App\Models\University;
use App\Models\User;
use App\Services\CloudinaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdminController extends Controller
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
     * Get system statistics for the admin dashboard.
     */
    public function stats(): JsonResponse
    {
        $stats = Cache::remember('admin_dashboard_stats', 30, function () {
            return [
                'total_schools' => University::where('is_approved', true)->count(),
                'total_courses' => Course::count(),
                'total_students' => User::where('role_id', 1)->orWhereHas('student')->count(),
                'total_institutions' => Institution::where('is_approved', true)->count(),
                'pending_requests' => Institution::where('is_approved', false)
                    ->whereIn('status', ['pending', 'appealed'])
                    ->count(),
                'pending_registrations' => Institution::where('status', 'pending')->count(),
                'pending_appeals' => Institution::where('status', 'appealed')->count(),
                'rejected_requests' => Institution::where('status', 'rejected')->count(),
                'pending_universities' => University::where('is_approved', false)->where('status', 'pending')->count(),
            ];
        });

        return response()->json($stats);
    }

    /**
     * List all pending institution verification requests (both new and appealed).
     */
    public function pendingInstitutions(Request $request): JsonResponse
    {
        $status = $request->query('status');

        $query = Institution::with(['user:id,email,created_at', 'appeals'])
            ->where('is_approved', false);

        if ($status && $status !== 'all') {
            $query->where('status', $status);
        } elseif (! $status) {
            // Default: show applications requiring admin action (pending registration or appealed)
            $query->whereIn('status', ['pending', 'appealed']);
        }

        $pending = $query->orderBy('institution_id', 'asc')->get();

        return response()->json(['data' => InstitutionResource::collection($pending)]);
    }

    /**
     * Approve a pending institution and link/create university record.
     */
    public function approveInstitution(Request $request, int $id)
    {
        $institution = Institution::with('user')->find($id);
        if (! $institution) {
            return response()->json(['message' => 'Institution not found.'], 404);
        }
        if ($institution->is_approved) {
            return response()->json(['message' => 'Institution already approved.'], 400);
        }

        // Use the admin-provided temp password, otherwise generate one
        // $tempPassword = $request->filled('temp_password')
        //     ? $request->temp_password
        //     : Str::random(12);

        // Detect university ownership conflicts before modifying state (ADMIN-03)
        $existingUniversity = University::where('name', 'ILIKE', $institution->institution_name)->first();
        if ($existingUniversity && $existingUniversity->institution_id && $existingUniversity->institution_id !== $institution->institution_id) {
            return response()->json([
                'message' => "Approval conflict: The university '{$existingUniversity->name}' is already assigned to institution ID #{$existingUniversity->institution_id}. Resolve this conflict before approving.",
                'conflict_university_id' => $existingUniversity->university_id,
                'existing_institution_id' => $existingUniversity->institution_id,
            ], 422);
        }

        DB::transaction(function () use ($institution, $existingUniversity) {
            // 1. Mark institution as approved
            $institution->is_approved = true;
            $institution->status = 'approved';
            $institution->rejection_reason = null;
            $institution->save();

            // 1b. Mark pending appeals as approved
            $institution->appeals()->where('status', 'pending')->update([
                'status' => 'approved',
                'admin_notes' => 'Approved by administrator',
            ]);

            // 2. Link or create university
            if ($existingUniversity) {
                $existingUniversity->institution_id = $institution->institution_id;
                if ($institution->address && empty($existingUniversity->address)) {
                    $existingUniversity->address = $institution->address;
                }
                $existingUniversity->save();
            } else {
                University::create([
                    'institution_id' => $institution->institution_id,
                    'name' => $institution->institution_name,
                    'abbreviation' => $institution->institution_name,
                    'institution_type' => 'Private',
                    'address' => $institution->address,
                    'is_approved' => true,
                ]);
            }
        });

        // 3. Email the credentials
        $emailSent = false;
        if ($institution->user?->email) {
            try {
                Mail::to($institution->user->email)->send(new ApproveMail(
                    trim($institution->first_name.' '.$institution->last_name ?: 'Institutional Representative'),
                    $institution->institution_name,
                    $institution->user->email,
                    // $institution->user->hash_password,
                ));
                $emailSent = true;
            } catch (\Throwable $e) {
                Log::error('Failed to send approval email: '.$e->getMessage());
            }
        }

        return response()->json([
            'message' => "Institution '{$institution->institution_name}' has been approved successfully."
                .($emailSent ? ' Credentials were emailed.' : ' However, the credentials email could not be sent.'),
            'email_sent' => $emailSent,
        ]);
    }

    /**
     * Reject a pending application or appeal request.
     */
    public function rejectInstitution(Request $request, int $id)
    {
        $institution = Institution::with('user')->find($id);
        if (! $institution) {
            return response()->json(['message' => 'Institution not found.'], 404);
        }

        $userEmail = $institution->user?->email;
        $repName = trim(($institution->first_name ?? '').' '.($institution->last_name ?? '')) ?: 'Institutional Representative';
        $schoolName = $institution->institution_name;
        $validated = $request->validate([
            'reason' => 'nullable|string|min:5|max:1000',
        ]);
        $reason = $validated['reason'] ?? 'Incomplete verification details, unconfirmed institutional affiliation, or duplicate records.';

        $emailSent = false;
        if ($userEmail) {
            try {
                Mail::to($userEmail)->send(new RejectMail(
                    $repName,
                    $schoolName,
                    $reason,
                ));
                $emailSent = true;
            } catch (\Throwable $e) {
                Log::error('Failed to send rejection email: '.$e->getMessage());
            }
        }

        // Allow permanent deletion if explicitly requested
        if ($request->boolean('permanent') || $request->boolean('force')) {
            DB::transaction(function () use ($institution) {
                $user = $institution->user;
                $institution->delete();
                if ($user) {
                    $user->delete();
                }
            });

            return response()->json([
                'message' => "Institution '{$schoolName}' has been permanently deleted."
                    .($emailSent ? ' Rejection email was sent.' : ''),
                'email_sent' => $emailSent,
            ]);
        }

        // Mark as rejected and allow appeal
        $institution->update([
            'is_approved' => false,
            'status' => 'rejected',
            'rejection_reason' => $reason,
            'rejected_at' => now(),
        ]);

        $institution->appeals()->where('status', 'pending')->update([
            'status' => 'rejected',
            'admin_notes' => $reason,
        ]);

        return response()->json([
            'message' => "Institution '{$schoolName}' has been rejected."
                .($emailSent ? ' Rejection email was sent.' : ' However, the rejection email could not be sent.'),
            'email_sent' => $emailSent,
            'institution' => $institution->fresh(),
        ]);
    }

    /**
     * Download or view the institution's initial proof document.
     */
    public function viewDocument(int $id, CloudinaryService $cloudinary)
    {
        $institution = Institution::find($id);

        return $this->streamPrivateDocument(
            $institution?->document_path,
            $institution?->document_original_name,
            'Document not found.',
            'Document file does not exist on storage.',
            $cloudinary
        );
    }

    /**
     * Download or view the institution's latest appeal document.
     */
    public function viewAppealDocument(int $id, CloudinaryService $cloudinary)
    {
        $institution = Institution::with('latestAppeal')->find($id);
        $appeal = $institution?->latestAppeal;

        return $this->streamPrivateDocument(
            $appeal?->document_path,
            $appeal?->document_original_name,
            'Appeal document not found.',
            'Appeal document file does not exist on storage.',
            $cloudinary
        );
    }

    private function streamPrivateDocument(
        ?string $documentPath,
        ?string $originalName,
        string $notFoundMessage,
        string $missingFileMessage,
        CloudinaryService $cloudinary
    ) {
        if (! $documentPath) {
            return response()->json(['message' => $notFoundMessage], 404);
        }

        if (str_starts_with($documentPath, 'cloudinary:')) {
            $downloaded = $cloudinary->downloadPrivateDocument($documentPath);
            if (! $downloaded) {
                return response()->json(['message' => $missingFileMessage], 404);
            }

            $fallbackName = basename(str_replace(':', '/', $documentPath));
            $filename = str_replace(['"', "\r", "\n"], '', $originalName ?: $fallbackName);

            return response($downloaded['body'], 200, [
                'Content-Type' => $downloaded['content_type'],
                'Content-Disposition' => 'inline; filename="'.$filename.'"',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        $path = Storage::disk('local')->exists($documentPath)
            ? Storage::disk('local')->path($documentPath)
            : storage_path('app/public/'.$documentPath);

        if (! file_exists($path)) {
            return response()->json(['message' => $missingFileMessage], 404);
        }

        $mime = mime_content_type($path) ?: 'application/octet-stream';
        $filename = str_replace(['"', "\r", "\n"], '', $originalName ?: basename($path));

        return response()->file($path, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Update school / university details.
     */
    public function createUniversity(Request $request, CloudinaryService $cloudinary): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|min:2|max:100',
            'abbreviation' => 'nullable|string|max:15',
            'cover_image_url' => 'nullable|url:http,https|max:500',
            'cover_image_public_id' => 'nullable|string|max:255',
            'institution_type' => 'required|string|max:50',
            'address' => 'nullable|string|max:150',
            'website' => 'nullable|url:http,https|max:120',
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

        $duplicateName = University::whereRaw('LOWER(name) = ?', [strtolower(trim($validated['name']))])->exists();
        if ($duplicateName) {
            return response()->json(['message' => 'A university with this name already exists.'], 409);
        }

        $courseIds = $validated['course_ids'] ?? [];
        $courseAcronyms = $validated['course_acronyms'] ?? [];
        $this->validateCourseAcronymIds($courseAcronyms, $courseIds);
        $requirementIds = $validated['requirement_ids'] ?? [];
        unset($validated['course_ids'], $validated['course_acronyms'], $validated['requirement_ids'], $validated['cover_image_public_id']);

        $university = University::create([
            ...$validated,
            'institution_id' => null,
            'abbreviation' => $validated['abbreviation'] ?? $validated['name'],
            'is_approved' => true,
            'status' => 'approved',
            'edit_status' => null,
            'rejection_reason' => null,
            'updated_by' => $request->user()->id,
        ]);

        if ($courseIds !== []) {
            $university->syncCoursesWithAcronyms($courseIds, $courseAcronyms);
        }

        if (! empty($requirementIds)) {
            $university->syncRequirements($requirementIds);
        }

        if (! empty($validated['cover_image_url'])) {
            $publicId = $cloudinary->extractPublicId($validated['cover_image_url']);
            if ($publicId) {
                $cloudinary->confirmAsset($publicId);
            }
        }

        return response()->json([
            'message' => 'University created successfully.',
            'data' => (new UniversityResource($university->fresh(['courses.category', 'requirementTypes'])))->resolve(),
        ], 201);
    }

    public function deleteUniversity(int $id): JsonResponse
    {
        $university = University::find($id);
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
     * Update school / university details.
     */
    public function updateUniversity(Request $request, int $id, CloudinaryService $cloudinary): JsonResponse
    {
        $university = University::find($id);
        if (! $university) {
            return response()->json(['message' => 'University not found.'], 404);
        }

        $validated = $request->validate([
            'name' => 'required|string|min:2|max:100',
            'abbreviation' => 'nullable|string|max:15',
            'cover_image_url' => 'nullable|url:http,https|max:500',
            'cover_image_public_id' => 'nullable|string|max:255',
            'institution_type' => 'required|string|max:50',
            'address' => 'nullable|string|max:150',
            'website' => 'nullable|url:http,https|max:120',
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

        $oldCoverImageUrl = $university->cover_image_url;
        $coverFieldPresent = $request->has('cover_image_url');
        $newCoverImageUrl = $coverFieldPresent ? ($validated['cover_image_url'] ?? null) : $oldCoverImageUrl;
        $newPublicId = $validated['cover_image_public_id'] ?? ($newCoverImageUrl ? $cloudinary->extractPublicId($newCoverImageUrl) : null);

        unset($validated['cover_image_public_id']);
        if (! $coverFieldPresent) {
            unset($validated['cover_image_url']);
        }

        $courseIds = array_key_exists('course_ids', $validated) ? $validated['course_ids'] : null;
        $courseAcronyms = $validated['course_acronyms'] ?? [];
        $targetCourseIds = $courseIds ?? $university->courses()->pluck('courses.course_id')->map(fn ($id) => (int) $id)->all();
        $this->validateCourseAcronymIds($courseAcronyms, $targetCourseIds);
        $requirementIds = array_key_exists('requirement_ids', $validated) ? $validated['requirement_ids'] : null;
        $addedCourseNames = [];

        if (is_array($courseIds)) {
            $currentCourseIds = $university->courses()->pluck('courses.course_id')->map(fn ($courseId) => (int) $courseId);
            $addedCourseIds = collect($courseIds)
                ->map(fn ($courseId) => (int) $courseId)
                ->unique()
                ->diff($currentCourseIds)
                ->values();
            $addedCourseNames = Course::query()
                ->whereIn('course_id', $addedCourseIds)
                ->orderBy('course_name')
                ->pluck('course_name')
                ->all();
        }

        unset($validated['course_ids'], $validated['course_acronyms'], $validated['requirement_ids']);

        $university->update($validated);

        if (is_array($courseIds) || array_key_exists('course_acronyms', $request->all())) {
            $university->syncCoursesWithAcronyms($targetCourseIds, $courseAcronyms);
        }

        if (is_array($requirementIds)) {
            $university->syncRequirements($requirementIds);
        }

        // Only modify or delete Cloudinary assets if cover_image_url was explicitly sent (MEDIA-01)
        if ($coverFieldPresent) {
            $oldPublicId = $oldCoverImageUrl ? $cloudinary->extractPublicId($oldCoverImageUrl) : null;
            if (! empty($newCoverImageUrl)) {
                if ($newPublicId) {
                    $cloudinary->confirmAsset($newPublicId);
                }
                // Never delete the asset if the new image shares the same Cloudinary public ID
                if (! empty($oldCoverImageUrl) && $oldPublicId && $oldPublicId !== $newPublicId) {
                    $cloudinary->deleteByUrl($oldCoverImageUrl);
                }
            } elseif (empty($newCoverImageUrl) && ! empty($oldCoverImageUrl)) {
                $cloudinary->deleteByUrl($oldCoverImageUrl);
            }
        }

        $institutionNotified = null;
        if ($addedCourseNames !== []) {
            $institution = $university->loadMissing('institution.user')->institution;
            $email = $institution?->user?->email;
            if ($email) {
                $institutionNotified = false;
                try {
                    $recipientName = trim(($institution->first_name ?? '').' '.($institution->last_name ?? ''));
                    Mail::to($email)->send(new CourseProgramsAddedMail(
                        $recipientName ?: $institution->institution_name,
                        $university->name,
                        $addedCourseNames,
                    ));
                    $institutionNotified = true;
                } catch (\Throwable $exception) {
                    Log::warning('University courses were updated, but the institution notification failed.', [
                        'university_id' => $university->university_id,
                        'exception' => $exception,
                    ]);
                }
            }
        }

        return response()->json([
            'message' => 'University details updated successfully.',
            'data' => (new UniversityResource($university->fresh(['courses.category', 'requirementTypes'])))->resolve(),
            'institution_notified' => $institutionNotified,
        ]);
    }

    /**
     * List all universities pending approval (new creations and proposed edits).
     */
    public function pendingUniversities(): JsonResponse
    {
        $pending = University::with(['institution.user:id,email', 'courses.category', 'requirementTypes'])
            ->where(function ($query) {
                $query->where(function ($q) {
                    $q->where('is_approved', false)
                        ->where('status', 'pending');
                })->orWhere(function ($q) {
                    $q->where('is_approved', true)
                        ->where('edit_status', 'pending')
                        ->whereNotNull('pending_edit');
                });
            })
            ->orderBy('updated_at', 'asc')
            ->get();

        $allCourseIds = $pending->pluck('pending_edit.course_ids')
            ->flatten()
            ->filter()
            ->unique()
            ->values();

        if ($allCourseIds->isNotEmpty()) {
            $coursesById = Course::with('category')
                ->whereIn('course_id', $allCourseIds)
                ->get()
                ->keyBy('course_id');

            foreach ($pending as $university) {
                $courseIds = $university->pending_edit['course_ids'] ?? [];
                if (! empty($courseIds)) {
                    $university->setRelation('proposedCourses', $coursesById->only($courseIds)->values());
                }
            }
        }

        $allRequirementIds = $pending->pluck('pending_edit.requirement_ids')
            ->flatten()
            ->filter()
            ->unique()
            ->values();

        if ($allRequirementIds->isNotEmpty()) {
            $requirementsById = RequirementType::query()
                ->whereIn('req_type_id', $allRequirementIds)
                ->get()
                ->keyBy('req_type_id');

            foreach ($pending as $university) {
                $reqIds = $university->pending_edit['requirement_ids'] ?? [];
                if (! empty($reqIds)) {
                    $university->setRelation('proposedRequirements', $requirementsById->only($reqIds)->values());
                }
            }
        }

        return response()->json(['data' => UniversityResource::collection($pending)]);
    }

    /**
     * Approve a pending university request (either new university or proposed edit).
     */
    public function approvePendingUniversity(int $id, CloudinaryService $cloudinary): JsonResponse
    {
        $university = University::find($id);
        if (! $university) {
            return response()->json(['message' => 'University not found.'], 404);
        }

        // Case 1: Edit University Request
        if ($university->edit_status === 'pending' && ! empty($university->pending_edit)) {
            $changes = $university->pending_edit;
            $oldCoverImageUrl = $university->cover_image_url;

            DB::transaction(function () use ($university, $changes) {
                if (isset($changes['course_ids']) && is_array($changes['course_ids'])) {
                    $university->syncCoursesWithAcronyms(
                        $changes['course_ids'],
                        $changes['course_acronyms'] ?? [],
                    );
                    unset($changes['course_ids']);
                } elseif (isset($changes['course_acronyms']) && is_array($changes['course_acronyms'])) {
                    $courseIds = $university->courses()->pluck('courses.course_id')->map(fn ($id) => (int) $id)->all();
                    $university->syncCoursesWithAcronyms($courseIds, $changes['course_acronyms']);
                }
                unset($changes['course_acronyms']);
                if (isset($changes['requirement_ids']) && is_array($changes['requirement_ids'])) {
                    $university->syncRequirements($changes['requirement_ids']);
                    unset($changes['requirement_ids']);
                }
                unset($changes['submitted_at']);

                $university->update(array_merge($changes, [
                    'edit_status' => 'approved',
                    'pending_edit' => null,
                    'edit_rejection_reason' => null,
                ]));
            });

            // Confirm new Cloudinary image and delete old one if cover_image_url changed
            if (array_key_exists('cover_image_url', $changes)) {
                $newCoverImageUrl = $changes['cover_image_url'];
                $newPublicId = $newCoverImageUrl ? $cloudinary->extractPublicId($newCoverImageUrl) : null;
                $oldPublicId = $oldCoverImageUrl ? $cloudinary->extractPublicId($oldCoverImageUrl) : null;

                if (! empty($newCoverImageUrl)) {
                    if ($newPublicId) {
                        $cloudinary->confirmAsset($newPublicId);
                    }
                    // Never delete the asset if the new image shares the same Cloudinary public ID
                    if (! empty($oldCoverImageUrl) && $oldPublicId && $oldPublicId !== $newPublicId) {
                        $cloudinary->deleteByUrl($oldCoverImageUrl);
                    }
                } elseif (empty($newCoverImageUrl) && ! empty($oldCoverImageUrl)) {
                    $cloudinary->deleteByUrl($oldCoverImageUrl);
                }
            }

            return response()->json([
                'message' => "Edit request for university '{$university->name}' has been approved successfully.",
                'university' => (new UniversityResource($university->fresh('courses.category')))->resolve(),
            ]);
        }

        // Case 2: New University Submission
        if (! $university->is_approved && $university->status === 'pending') {
            DB::transaction(function () use ($university) {
                $university->update([
                    'is_approved' => true,
                    'status' => 'approved',
                    'rejection_reason' => null,
                ]);
            });

            // Confirm new Cloudinary image so temporary tag is removed
            if (! empty($university->cover_image_url)) {
                $publicId = $cloudinary->extractPublicId($university->cover_image_url);
                if ($publicId) {
                    $cloudinary->confirmAsset($publicId);
                }
            }

            return response()->json([
                'message' => "University '{$university->name}' has been approved successfully.",
                'university' => (new UniversityResource($university->fresh('courses.category')))->resolve(),
            ]);
        }

        return response()->json(['message' => 'This university does not have a pending approval request.'], 400);
    }

    /**
     * Reject a pending university request (either new university or proposed edit).
     */
    public function rejectPendingUniversity(Request $request, int $id): JsonResponse
    {
        $university = University::find($id);

        if (! $university) {
            return response()->json(['message' => 'University not found.'], 404);
        }

        $validated = $request->validate([
            'reason' => 'nullable|string|min:5|max:1000',
        ]);

        $reason = $validated['reason'] ?? 'Submitted university information could not be verified.';

        // Case 1: Edit University Request
        if ($university->edit_status === 'pending' && ! empty($university->pending_edit)) {
            $university->update([
                'edit_status' => 'rejected',
                'pending_edit' => null,
                'edit_rejection_reason' => $reason,
            ]);

            return response()->json([
                'message' => "Edit request for university '{$university->name}' has been declined.",
                'university' => (new UniversityResource($university->fresh('courses.category')))->resolve(),
            ]);
        }

        // Case 2: New University Submission
        if (! $university->is_approved && $university->status === 'pending') {
            $university->update([
                'is_approved' => false,
                'status' => 'rejected',
                'rejection_reason' => $reason,
            ]);

            return response()->json([
                'message' => "University '{$university->name}' has been rejected.",
                'university' => (new UniversityResource($university->fresh('courses.category')))->resolve(),
            ]);
        }

        return response()->json(['message' => 'This university does not have a pending approval request.'], 400);
    }

    /**
     * List all student users with activity statistics, search, and filters.
     */
    public function students(Request $request): JsonResponse
    {
        $query = User::query()
            ->where(function ($q) {
                $q->where('role_id', 1)
                    ->orWhereHas('student');
            })
            ->with(['student']);

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $escaped = str_replace(['%', '_'], ['\%', '\_'], $search);
            $query->where(function ($q) use ($escaped) {
                $q->where('email', 'ILIKE', "%{$escaped}%")
                    ->orWhereHas('student', function ($sq) use ($escaped) {
                        $sq->where('first_name', 'ILIKE', "%{$escaped}%")
                            ->orWhere('last_name', 'ILIKE', "%{$escaped}%")
                            ->orWhereRaw("concat(first_name, ' ', last_name) ILIKE ?", ["%{$escaped}%"])
                            ->orWhere('school_name', 'ILIKE', "%{$escaped}%")
                            ->orWhere('contact_no', 'ILIKE', "%{$escaped}%")
                            ->orWhere('address', 'ILIKE', "%{$escaped}%");
                    });
            });
        }

        $status = strtolower(trim((string) $request->query('status', '')));
        if ($status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        }

        $verified = strtolower(trim((string) $request->query('verified', '')));
        if ($verified === 'verified') {
            $query->whereNotNull('email_verified_at');
        } elseif ($verified === 'unverified') {
            $query->whereNull('email_verified_at');
        }

        $sort = strtolower(trim((string) $request->query('sort', 'newest')));
        if ($sort === 'oldest') {
            $query->orderBy('id', 'asc');
        } else {
            $query->orderBy('id', 'desc');
        }

        $users = $query->get();

        $studentIds = $users->pluck('student.student_id')->filter()->all();
        $savedCounts = [];
        $savedCoursesCounts = [];
        $reviewsCounts = [];
        if (! empty($studentIds)) {
            try {
                $savedCounts = DB::table('saved_universities')
                    ->whereIn('student_id', $studentIds)
                    ->selectRaw('student_id, count(*) as count')
                    ->groupBy('student_id')
                    ->pluck('count', 'student_id')
                    ->all();
            } catch (\Throwable $e) {
                Log::warning('Failed to query saved_universities count: '.$e->getMessage());
            }

            try {
                $savedCoursesCounts = DB::table('saved_courses')
                    ->whereIn('student_id', $studentIds)
                    ->selectRaw('student_id, count(*) as count')
                    ->groupBy('student_id')
                    ->pluck('count', 'student_id')
                    ->all();
            } catch (\Throwable $e) {
                Log::warning('Failed to query saved_courses count: '.$e->getMessage());
            }

            try {
                $reviewsCounts = DB::table('reviews')
                    ->whereIn('student_id', $studentIds)
                    ->selectRaw('student_id, count(*) as count')
                    ->groupBy('student_id')
                    ->pluck('count', 'student_id')
                    ->all();
            } catch (\Throwable $e) {
                Log::warning('Failed to query reviews count: '.$e->getMessage());
            }
        }

        $data = $users->map(function (User $u) use ($savedCounts, $savedCoursesCounts, $reviewsCounts) {
            $s = $u->student;
            $firstName = $s?->first_name;
            $lastName = $s?->last_name;
            $fullName = trim("{$firstName} {$lastName}");
            if ($fullName === '') {
                $emailPrefix = explode('@', $u->email)[0] ?? 'Student';
                $fullName = ucfirst($emailPrefix);
            }

            $studentId = $s?->student_id;

            return [
                'id' => $u->id,
                'user_id' => $u->id,
                'student_id' => $studentId,
                'first_name' => $firstName ?: $fullName,
                'last_name' => $lastName ?: '',
                'full_name' => $fullName,
                'email' => $u->email,
                'address' => $s?->address,
                'school_name' => $s?->school_name,
                'contact_no' => $s?->contact_no,
                'is_active' => (bool) $u->is_active,
                'is_verified' => ! empty($u->email_verified_at),
                'email_verified_at' => $u->email_verified_at?->toISOString(),
                'created_at' => $s?->created_at?->toISOString() ?? $u->created_at?->toISOString(),
                'reviews_count' => (int) ($studentId && isset($reviewsCounts[$studentId]) ? $reviewsCounts[$studentId] : 0),
                'saved_schools_count' => (int) ($studentId && isset($savedCounts[$studentId]) ? $savedCounts[$studentId] : 0),
                'saved_courses_count' => (int) ($studentId && isset($savedCoursesCounts[$studentId]) ? $savedCoursesCounts[$studentId] : 0),
            ];
        })->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'total' => count($data),
            ],
        ]);
    }

    /**
     * List all institution accounts with verification status, campuses, search, and filters.
     */
    public function institutions(Request $request): JsonResponse
    {
        $query = Institution::query()
            ->where('is_approved', true)
            ->with([
                'user:id,email,is_active,email_verified_at,created_at',
                'university:university_id,institution_id,name,is_approved',
            ])
            ->withCount(['appeals']);

        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $escaped = str_replace(['%', '_'], ['\%', '\_'], $search);
            $query->where(function ($q) use ($escaped) {
                $q->where('institution_name', 'ILIKE', "%{$escaped}%")
                    ->orWhere('first_name', 'ILIKE', "%{$escaped}%")
                    ->orWhere('last_name', 'ILIKE', "%{$escaped}%")
                    ->orWhereRaw("concat(first_name, ' ', last_name) ILIKE ?", ["%{$escaped}%"])
                    ->orWhere('address', 'ILIKE', "%{$escaped}%")
                    ->orWhere('contact_no', 'ILIKE', "%{$escaped}%")
                    ->orWhereHas('user', function ($uq) use ($escaped) {
                        $uq->where('email', 'ILIKE', "%{$escaped}%");
                    });
            });
        }

        $status = strtolower(trim((string) $request->query('status', '')));
        if ($status === 'active') {
            $query->whereHas('user', fn ($q) => $q->where('is_active', true));
        } elseif ($status === 'inactive') {
            $query->whereHas('user', fn ($q) => $q->where('is_active', false));
        }

        $sort = strtolower(trim((string) $request->query('sort', 'newest')));
        if ($sort === 'oldest') {
            $query->orderBy('institution_id', 'asc');
        } elseif ($sort === 'name') {
            $query->orderBy('institution_name', 'asc');
        } else {
            $query->orderBy('institution_id', 'desc');
        }

        $institutions = $query->get();

        $institutionIds = $institutions->pluck('institution_id')->all();
        $campusesCounts = [];
        if (! empty($institutionIds)) {
            $campusesCounts = DB::table('universities')
                ->whereIn('institution_id', $institutionIds)
                ->selectRaw('institution_id, count(*) as count')
                ->groupBy('institution_id')
                ->pluck('count', 'institution_id')
                ->all();
        }

        $data = $institutions->map(function (Institution $inst) use ($campusesCounts) {
            $user = $inst->user;

            return [
                'id' => $inst->institution_id,
                'institution_id' => $inst->institution_id,
                'user_id' => $inst->user_id,
                'institution_name' => $inst->institution_name,
                'representative_name' => trim("{$inst->first_name} {$inst->last_name}") ?: 'Institutional Representative',
                'first_name' => $inst->first_name,
                'last_name' => $inst->last_name,
                'email' => $user?->email,
                'address' => $inst->address,
                'contact_no' => $inst->contact_no,
                'is_active' => (bool) ($user?->is_active ?? true),
                'is_approved' => (bool) $inst->is_approved,
                'status' => $inst->status ?? ($inst->is_approved ? 'approved' : 'pending'),
                'rejection_reason' => $inst->rejection_reason,
                'document_url' => $inst->document_url,
                'document_name' => $inst->document_original_name,
                'created_at' => $inst->created_at?->toISOString() ?? $user?->created_at?->toISOString(),
                'campuses_count' => (int) ($campusesCounts[$inst->institution_id] ?? 0),
                'university_name' => $inst->university?->name,
            ];
        })->all();

        return response()->json([
            'data' => $data,
            'meta' => [
                'total' => count($data),
            ],
        ]);
    }

    /**
     * Toggle the active status (is_active) of a user account.
     */
    public function toggleUserStatus(Request $request, int $id): JsonResponse
    {
        $user = User::find($id);
        if (! $user) {
            return response()->json(['message' => 'User account not found.'], 404);
        }

        $currentAdminId = auth('sanctum')->id() ?? $request->user()?->id;
        if ($user->id === $currentAdminId) {
            return response()->json(['message' => 'You cannot deactivate your own admin account.'], 403);
        }

        $validated = $request->validate([
            'is_active' => 'nullable|boolean',
        ]);

        $newStatus = array_key_exists('is_active', $validated)
            ? (bool) $validated['is_active']
            : ! (bool) $user->is_active;

        $user->is_active = $newStatus;
        $user->save();

        if (! $newStatus) {
            $user->tokens()->delete();
        }

        return response()->json([
            'message' => $newStatus ? 'User account has been activated.' : 'User account has been deactivated.',
            'is_active' => (bool) $user->is_active,
            'user_id' => $user->id,
        ]);
    }
}
