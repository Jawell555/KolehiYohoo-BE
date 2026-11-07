<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SchoolRoute extends Model
{
    protected $table = 'school_routes';

    protected $fillable = [
        'university_id',
        'title',
        'notes',
        'total_fare',
        'total_minutes',
        'legs',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'legs' => 'array',
            'total_minutes' => 'integer',
        ];
    }

    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'university_id' => $this->university_id,
            'title' => $this->title,
            'notes' => $this->notes,
            'total_fare' => $this->total_fare,
            'total_minutes' => $this->total_minutes,
            'legs' => $this->legs ?? [],
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
