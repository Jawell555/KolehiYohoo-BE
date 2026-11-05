<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Course;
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
        $requestType = $this->edit_status === 'pending'
            ? 'edit'
            : (! $this->is_approved && $this->status === 'pending' ? 'new' : null);

        $requestTypeLabel = $this->edit_status === 'pending'
            ? 'Edit University'
            : (! $this->is_approved && $this->status === 'pending' ? 'Application' : null);

        $proposedCourses = [];
        if ($this->edit_status === 'pending' && ! empty($this->pending_edit['course_ids'])) {
            if ($this->relationLoaded('proposedCourses')) {
                $proposedCourses = CourseResource::collection($this->proposedCourses)->resolve();
            } else {
                $proposedCourseModels = Course::with('category')
                    ->whereIn('course_id', $this->pending_edit['course_ids'])
                    ->get();
                $proposedCourses = CourseResource::collection($proposedCourseModels)->resolve();
            }
        }

        return [
            'id' => $this->university_id,
            'institution_id' => $this->institution_id,
            'name' => $this->name,
            'abbreviation' => $this->abbreviation ?: $this->name,
            'cover_image_url' => $this->cover_image_url,
            'institution_type' => $this->institution_type,
            'address' => $this->address,
            'website' => $this->website,
            'graduate_programs' => $this->graduate_programs,
            'latitude' => $this->latitude !== null ? (float) $this->latitude : null,
            'longitude' => $this->longitude !== null ? (float) $this->longitude : null,
            'updated_by' => $this->updated_by,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'courses_count' => $this->courses_count ?? ($this->relationLoaded('courses') ? $this->courses->count() : 0),
            'courses' => $this->relationLoaded('courses')
                ? CourseResource::collection($this->courses->sortBy('course_name', SORT_NATURAL | SORT_FLAG_CASE)->values())
                : [],
            'is_approved' => (bool) $this->is_approved,
            'status' => $this->status ?? ($this->is_approved ? 'approved' : 'pending'),
            'rejection_reason' => $this->rejection_reason,
            'pending_edit' => $this->pending_edit,
            'edit_status' => $this->edit_status,
            'edit_rejection_reason' => $this->edit_rejection_reason,
            'request_type' => $requestType,
            'request_type_label' => $requestTypeLabel,
            'proposed_courses' => $proposedCourses,
            'institution' => $this->whenLoaded('institution'),
        ];
    }
}
