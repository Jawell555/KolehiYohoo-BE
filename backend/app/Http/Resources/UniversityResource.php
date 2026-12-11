<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Course;
use App\Models\RequirementType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UniversityResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        if (! $request->attributes->has('__auth_resolved')) {
            /** @var \App\Models\User|null $authUser */
            $authUser = auth('sanctum')->user();
            $request->attributes->set('__auth_resolved', true);
            $request->attributes->set('__auth_is_admin', $authUser && ((method_exists($authUser, 'isAdmin') && $authUser->isAdmin()) || (int) $authUser->role_id === 3 || $authUser->role_name === 'admin'));
            $request->attributes->set('__auth_institution_id', $authUser?->institution?->institution_id);
        }

        $isAdmin = (bool) $request->attributes->get('__auth_is_admin', false);
        $userInstitutionId = $request->attributes->get('__auth_institution_id');
        $isOwner = $userInstitutionId !== null && $this->institution_id !== null && (int) $userInstitutionId === (int) $this->institution_id;
        $canViewInternal = $isAdmin || $isOwner;

        $requestType = null;
        $requestTypeLabel = null;
        $proposedCourses = null;
        $proposedRequirements = null;

        if ($canViewInternal) {
            $requestType = $this->edit_status === 'pending'
                ? 'edit'
                : (! $this->is_approved && $this->status === 'pending' ? 'new' : null);

            $requestTypeLabel = $this->edit_status === 'pending'
                ? 'Edit University'
                : (! $this->is_approved && $this->status === 'pending' ? 'Application' : null);

            if ($this->edit_status === 'pending' && isset($this->pending_edit) && is_array($this->pending_edit) && array_key_exists('course_ids', $this->pending_edit)) {
                $pendingCourseIds = $this->pending_edit['course_ids'];
                if (empty($pendingCourseIds)) {
                    $proposedCourses = [];
                } elseif ($this->relationLoaded('proposedCourses')) {
                    $proposedCourses = CourseResource::collection($this->proposedCourses)->resolve();
                } else {
                    $proposedCourseModels = Course::with('category')
                        ->whereIn('course_id', (array) $pendingCourseIds)
                        ->get();
                    $proposedCourses = CourseResource::collection($proposedCourseModels)->resolve();
                }
            }

            $pendingCourseAcronyms = $this->pending_edit['course_acronyms'] ?? [];
            if (
                $this->edit_status === 'pending'
                && $proposedCourses === null
                && $pendingCourseAcronyms !== []
                && $this->relationLoaded('courses')
            ) {
                $proposedCourses = CourseResource::collection($this->courses)->resolve();
            }
            if (is_array($proposedCourses) && $pendingCourseAcronyms !== []) {
                foreach ($proposedCourses as &$proposedCourse) {
                    $courseId = (int) $proposedCourse['id'];
                    if (array_key_exists($courseId, $pendingCourseAcronyms) || array_key_exists((string) $courseId, $pendingCourseAcronyms)) {
                        $acronym = $pendingCourseAcronyms[$courseId] ?? $pendingCourseAcronyms[(string) $courseId];
                        $proposedCourse['code'] = is_string($acronym) && trim($acronym) !== '' ? trim($acronym) : null;
                    }
                }
                unset($proposedCourse);
            }

            if ($this->edit_status === 'pending' && isset($this->pending_edit) && is_array($this->pending_edit) && array_key_exists('requirement_ids', $this->pending_edit)) {
                $pendingReqIds = $this->pending_edit['requirement_ids'];
                if (empty($pendingReqIds)) {
                    $proposedRequirements = [];
                } elseif ($this->relationLoaded('proposedRequirements')) {
                    $proposedRequirements = RequirementTypeResource::collection($this->proposedRequirements)->resolve();
                } else {
                    $proposedReqModels = RequirementType::query()
                        ->whereIn('req_type_id', (array) $pendingReqIds)
                        ->orderBy('requirement')
                        ->get();
                    $proposedRequirements = RequirementTypeResource::collection($proposedReqModels)->resolve();
                }
            }
        }

        $isSchoolCreated = $this->institution_id !== null;
        $institutionName = $this->relationLoaded('institution') ? $this->institution?->institution_name : null;
        $creatorType = $isSchoolCreated ? 'institution' : 'admin';
        $creatorLabel = $isSchoolCreated ? 'Institution Created' : 'Admin Created';

        return [
            'id' => $this->university_id,
            'institution_id' => $this->institution_id,
            'created_by' => $creatorType,
            'creator_label' => $creatorLabel,
            'institution_name' => $institutionName,
            'name' => $this->name,
            'abbreviation' => $this->abbreviation ?: $this->name,
            'cover_image_url' => $this->cover_image_url,
            'institution_type' => $this->institution_type,
            'address' => $this->address,
            'website' => $this->website,
            'graduate_programs' => $this->graduate_programs,
            'latitude' => $this->latitude !== null ? (float) $this->latitude : null,
            'longitude' => $this->longitude !== null ? (float) $this->longitude : null,
            'distance_km' => $this->distance_km !== null ? (float) $this->distance_km : null,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'courses_count' => $this->courses_count ?? ($this->relationLoaded('courses') ? $this->courses->count() : 0),
            'courses' => $this->relationLoaded('courses')
                ? CourseResource::collection($this->courses->sortBy('course_name', SORT_NATURAL | SORT_FLAG_CASE)->values())
                : [],
            'requirements' => $this->relationLoaded('requirementTypes')
                ? RequirementTypeResource::collection($this->requirementTypes->sortBy('requirement', SORT_NATURAL | SORT_FLAG_CASE)->values())
                : [],
            'is_approved' => (bool) $this->is_approved,
            'status' => $this->when($canViewInternal, $this->status ?? ($this->is_approved ? 'approved' : 'pending')),
            'rejection_reason' => $this->when($canViewInternal, $this->rejection_reason),
            'pending_edit' => $this->when($canViewInternal, $this->pending_edit),
            'edit_status' => $this->when($canViewInternal, $this->edit_status),
            'edit_rejection_reason' => $this->when($canViewInternal, $this->edit_rejection_reason),
            'request_type' => $this->when($canViewInternal, $requestType),
            'request_type_label' => $this->when($canViewInternal, $requestTypeLabel),
            'proposed_courses' => $this->when($canViewInternal, $proposedCourses),
            'proposed_requirements' => $this->when($canViewInternal, $proposedRequirements),
            'updated_by' => $this->when($canViewInternal, $this->updated_by),
            'institution' => $this->whenLoaded('institution'),
        ];
    }
}
