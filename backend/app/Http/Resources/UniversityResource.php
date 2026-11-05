<?php

declare(strict_types=1);

namespace App\Http\Resources;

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
            'institution' => $this->whenLoaded('institution'),
        ];
    }
}
