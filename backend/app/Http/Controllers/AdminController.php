<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\InstitutionResource;
use App\Http\Resources\UniversityResource;
use App\Mail\ApproveMail;
use App\Mail\RejectMail;
use App\Models\Course;
use App\Models\Institution;
use App\Models\University;
use App\Services\CloudinaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AdminController extends Controller
{
    /**
     * Get system statistics for the admin dashboard.
     */
    public function stats(): JsonResponse
    {
        return response()->json([
            'total_schools' => University::where('is_approved', true)->count(),
            'total_courses' => Course::count(),
            'pending_requests' => Institution::where('is_approved', false)
                ->whereIn('status', ['pending', 'appealed'])
                ->count(),
            'pending_registrations' => Institution::where('status', 'pending')->count(),
            'pending_appeals' => Institution::where('status', 'appealed')->count(),
            'rejected_requests' => Institution::where('status', 'rejected')->count(),
            'pending_universities' => University::where('is_approved', false)->where('status', 'pending')->count(),
        ]);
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
    public function viewDocument(int $id)
    {
        $institution = Institution::find($id);
        if (! $institution || ! $institution->document_path) {
            return response()->json(['message' => 'Document not found.'], 404);
        }

        $path = Storage::disk('local')->exists($institution->document_path)
            ? Storage::disk('local')->path($institution->document_path)
            : storage_path('app/public/'.$institution->document_path);

        if (! file_exists($path)) {
            return response()->json(['message' => 'Document file does not exist on storage.'], 404);
        }

        $mime = mime_content_type($path) ?: 'application/octet-stream';

        return response()->file($path, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.($institution->document_original_name ?: basename($path)).'"',
        ]);
    }

    /**
     * Download or view the institution's latest appeal document.
     */
    public function viewAppealDocument(int $id)
    {
        $institution = Institution::with('latestAppeal')->find($id);
        $appeal = $institution?->latestAppeal;
        if (! $appeal || ! $appeal->document_path) {
            return response()->json(['message' => 'Appeal document not found.'], 404);
        }

        $path = Storage::disk('local')->exists($appeal->document_path)
            ? Storage::disk('local')->path($appeal->document_path)
            : storage_path('app/public/'.$appeal->document_path);

        if (! file_exists($path)) {
            return response()->json(['message' => 'Appeal document file does not exist on storage.'], 404);
        }

        $mime = mime_content_type($path) ?: 'application/octet-stream';

        return response()->file($path, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.($appeal->document_original_name ?: basename($path)).'"',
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
        ]);

        $oldCoverImageUrl = $university->cover_image_url;
        $coverFieldPresent = $request->has('cover_image_url');
        $newCoverImageUrl = $coverFieldPresent ? ($validated['cover_image_url'] ?? null) : $oldCoverImageUrl;
        $newPublicId = $validated['cover_image_public_id'] ?? ($newCoverImageUrl ? $cloudinary->extractPublicId($newCoverImageUrl) : null);

        unset($validated['cover_image_public_id']);
        if (! $coverFieldPresent) {
            unset($validated['cover_image_url']);
        }

        $university->update($validated);

        // Only modify or delete Cloudinary assets if cover_image_url was explicitly sent (MEDIA-01)
        if ($coverFieldPresent) {
            if (! empty($newCoverImageUrl) && $newCoverImageUrl !== $oldCoverImageUrl) {
                if ($newPublicId) {
                    $cloudinary->confirmAsset($newPublicId);
                }
                if (! empty($oldCoverImageUrl)) {
                    $cloudinary->deleteByUrl($oldCoverImageUrl);
                }
            } elseif (empty($newCoverImageUrl) && ! empty($oldCoverImageUrl)) {
                $cloudinary->deleteByUrl($oldCoverImageUrl);
            }
        }

        return response()->json([
            'message' => 'University details updated successfully.',
            'data' => (new UniversityResource($university->fresh('courses.category')))->resolve(),
        ]);
    }

    /**
     * List all universities pending approval (new creations and proposed edits).
     */
    public function pendingUniversities(): JsonResponse
    {
        $pending = University::with(['institution.user:id,email', 'courses.category'])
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
                    $university->courses()->sync($changes['course_ids']);
                    unset($changes['course_ids']);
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
                if (! empty($newCoverImageUrl) && $newCoverImageUrl !== $oldCoverImageUrl) {
                    $newPublicId = $cloudinary->extractPublicId($newCoverImageUrl);
                    if ($newPublicId) {
                        $cloudinary->confirmAsset($newPublicId);
                    }
                    if (! empty($oldCoverImageUrl)) {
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
}
