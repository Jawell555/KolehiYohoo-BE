<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Institution extends Model
{
    use HasFactory;

    protected $table = 'institutions';

    protected $primaryKey = 'institution_id';

    public $timestamps = true;

    protected $fillable = [
        'user_id',
        'institution_name',
        'address',
        'contact_no',
        'first_name',
        'last_name',
        'is_approved',
        'status',
        'document_path',
        'document_original_name',
        'rejection_reason',
        'rejected_at',
    ];

    protected $appends = [
        'document_url',
        'appeal_document_url',
        'appeal_notes',
        'appealed_at',
    ];

    protected function casts(): array
    {
        return [
            'is_approved' => 'boolean',
            'rejected_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function getDocumentUrlAttribute(): ?string
    {
        if (! $this->document_path) {
            return null;
        }

        if (str_starts_with($this->document_path, 'http://') || str_starts_with($this->document_path, 'https://')) {
            return $this->document_path;
        }

        return url('/api/admin/institutions/'.$this->institution_id.'/document');
    }

    public function getAppealDocumentUrlAttribute(): ?string
    {
        return $this->latestAppeal?->document_url;
    }

    public function getAppealNotesAttribute(): ?string
    {
        return $this->latestAppeal?->appeal_reason;
    }

    public function getAppealedAtAttribute()
    {
        return $this->latestAppeal?->created_at;
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function university()
    {
        return $this->hasOne(University::class, 'institution_id', 'institution_id');
    }

    public function appeals()
    {
        return $this->hasMany(InstitutionAppeal::class, 'institution_id', 'institution_id')->orderBy('id', 'desc');
    }

    public function latestAppeal()
    {
        return $this->hasOne(InstitutionAppeal::class, 'institution_id', 'institution_id')->latestOfMany();
    }
}
