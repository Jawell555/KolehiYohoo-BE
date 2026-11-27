<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InstitutionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'institution_id' => $this->institution_id,
            'user_id' => $this->user_id,
            'institution_name' => $this->institution_name,
            'address' => $this->address,
            'contact_no' => $this->contact_no,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'is_approved' => (bool) $this->is_approved,
            'status' => $this->status,
            'document_path' => $this->document_path,
            'document_original_name' => $this->document_original_name,
            'document_url' => $this->document_url,
            'rejection_reason' => $this->rejection_reason,
            'rejected_at' => $this->rejected_at?->toISOString(),
            'appeal_document_url' => $this->appeal_document_url,
            'appeal_document_original_name' => $this->relationLoaded('appeals')
                ? $this->appeals->first()?->document_original_name
                : $this->latestAppeal?->document_original_name,
            'appeal_notes' => $this->appeal_notes,
            'appealed_at' => $this->appealed_at ? Carbon::parse($this->appealed_at)->toISOString() : null,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'user' => $this->whenLoaded('user', fn () => [
                'id' => $this->user->id,
                'email' => $this->user->email,
                'created_at' => $this->user->created_at?->toISOString(),
            ]),
            'appeals' => $this->whenLoaded('appeals'),
        ];
    }
}
