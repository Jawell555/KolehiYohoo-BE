<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CourseResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->course_id,
            'name' => $this->course_name,
            'code' => $this->code,
            'completion_year' => $this->completion_year,
            'category' => $this->relationLoaded('category') && $this->category
                ? new CourseCategoryResource($this->category)
                : null,
            'university_count' => $this->when(isset($this->universities_count), (int) $this->universities_count),
            'universities' => $this->whenLoaded(
                'universities',
                fn () => $this->universities->map(fn ($university) => [
                    'id' => $university->university_id,
                    'name' => $university->name,
                ])->values(),
            ),
        ];
    }
}
