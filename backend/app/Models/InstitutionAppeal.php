<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class InstitutionAppeal extends Model
{
    use HasFactory;

    protected $table = 'institution_appeals';

    protected $fillable = [
        'institution_id',
        'appeal_reason',
        'document_path',
        'document_original_name',
        'status',
        'admin_notes',
    ];

    protected $appends = [
        'document_url',
    ];

    public function getDocumentUrlAttribute(): ?string
    {
        if (! $this->document_path) {
            return null;
        }

        if (str_starts_with($this->document_path, 'http://') || str_starts_with($this->document_path, 'https://')) {
            return $this->document_path;
        }

        return url('/api/admin/institutions/'.$this->institution_id.'/appeal-document');
    }

    public function institution()
    {
        return $this->belongsTo(Institution::class, 'institution_id', 'institution_id');
    }
}
