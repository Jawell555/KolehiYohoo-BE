<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'email_verified' => ! is_null($this->email_verified_at),
            'phone' => $this->student?->contact_no ?? $this->institution?->contact_no,
            'role_id' => $this->role_id,
            'role' => $this->role_name,
            'name' => $this->display_name,
            'student' => $this->whenLoaded('student'),
            'institution' => $this->whenLoaded('institution'),
            'admin' => $this->whenLoaded('admin'),
        ];
    }
}
