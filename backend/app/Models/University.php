<?php

namespace App\Models;

use App\Services\CloudinaryService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class University extends Model
{
    use HasFactory;

    protected $table = 'universities';

    protected $primaryKey = 'university_id';

    public $timestamps = true;

    protected $fillable = [
        'institution_id',
        'name',
        'abbreviation',
        'institution_type',
        'address',
        'website',
        'cover_image_url',
        'graduate_programs',
        'latitude',
        'longitude',
        'updated_by',
        'is_approved',
        'status',
        'rejection_reason',
        'pending_edit',
        'edit_status',
        'edit_rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'is_approved' => 'boolean',
            'pending_edit' => 'array',
        ];
    }

    protected static function booted()
    {
        static::updating(function ($university) {
            if (Auth::check()) {
                $university->updated_by = Auth::id();
            }
        });

        static::deleted(function ($university) {
            if (! empty($university->cover_image_url)) {
                app(CloudinaryService::class)->deleteByUrl($university->cover_image_url);
            }
        });
    }

    /**
     * Courses offered by this university (via the course_offerings pivot table).
     */
    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function courses()
    {
        return $this->belongsToMany(Course::class, 'course_offerings', 'university_id', 'course_id')
            ->withPivot('acronym');
    }

    /**
     * Sync offered courses while preserving their existing university-specific acronyms.
     *
     * @param  array<int, int|string>  $courseIds
     * @param  array<int|string, string|null>  $acronyms
     */
    public function syncCoursesWithAcronyms(array $courseIds, array $acronyms = []): void
    {
        $existingAcronyms = $this->courses()
            ->get()
            ->mapWithKeys(fn (Course $course) => [
                (int) $course->course_id => $course->pivot?->acronym,
            ]);

        $syncData = [];
        foreach (array_unique(array_map('intval', $courseIds)) as $courseId) {
            $acronym = array_key_exists($courseId, $acronyms)
                ? $acronyms[$courseId]
                : $existingAcronyms->get($courseId);

            $syncData[$courseId] = [
                'acronym' => is_string($acronym) && trim($acronym) !== '' ? trim($acronym) : null,
            ];
        }

        $this->courses()->sync($syncData);
    }

    public function requirements()
    {
        return $this->hasMany(Requirement::class, 'university_id', 'university_id');
    }

    public function requirementTypes()
    {
        return $this->belongsToMany(RequirementType::class, 'requirements', 'university_id', 'req_type_id');
    }

    /**
     * Sync requirements table rows for this university, generating req_id manually
     * because requirements.req_id is not auto-incrementing in PostgreSQL.
     *
     * @param  array<int, int|string>  $reqTypeIds
     */
    public function syncRequirements(array $reqTypeIds): void
    {
        $targetIds = collect($reqTypeIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        DB::transaction(function () use ($targetIds): void {
            $this->requirements()
                ->whereNotIn('req_type_id', $targetIds->all())
                ->delete();

            $existingIds = $this->requirements()
                ->pluck('req_type_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $toInsert = $targetIds->reject(fn (int $id) => in_array($id, $existingIds, true))->values();

            if ($toInsert->isNotEmpty()) {
                $nextId = ((int) Requirement::query()->max('req_id')) + 1;
                foreach ($toInsert as $reqTypeId) {
                    Requirement::create([
                        'req_id' => $nextId,
                        'university_id' => $this->university_id,
                        'req_type_id' => $reqTypeId,
                    ]);
                    $nextId++;
                }
            }
        });
    }

    public function institution()
    {
        return $this->belongsTo(Institution::class, 'institution_id', 'institution_id');
    }

    public function reviews()
    {
        return $this->hasMany(Review::class, 'university_id', 'university_id');
    }

    public function routes()
    {
        return $this->hasMany(SchoolRoute::class, 'university_id', 'university_id');
    }

    /**
     * Shape returned to the frontend.
     */
    public function toApiArray(): array
    {
        $courses = $this->relationLoaded('courses')
            ? $this->courses->sortBy('course_name', SORT_NATURAL | SORT_FLAG_CASE)->values()
            : collect();

        $requestType = $this->edit_status === 'pending'
            ? 'edit'
            : (! $this->is_approved && $this->status === 'pending' ? 'new' : null);

        $requestTypeLabel = $this->edit_status === 'pending'
            ? 'Edit University'
            : (! $this->is_approved && $this->status === 'pending' ? 'Application' : null);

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
            'distance_km' => isset($this->distance_km) && $this->distance_km !== null ? (float) $this->distance_km : null,
            'updated_by' => $this->updated_by,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
            'courses_count' => $this->courses_count ?? ($this->relationLoaded('courses') ? $courses->count() : 0),
            'reviews_count' => $this->reviews_count ?? ($this->relationLoaded('reviews') ? $this->reviews->count() : 0),
            'courses' => $courses->map(fn (Course $c) => $c->toApiArray())->all(),
            'is_approved' => (bool) $this->is_approved,
            'status' => $this->status ?? ($this->is_approved ? 'approved' : 'pending'),
            'rejection_reason' => $this->rejection_reason,
            'pending_edit' => $this->pending_edit,
            'edit_status' => $this->edit_status,
            'edit_rejection_reason' => $this->edit_rejection_reason,
            'request_type' => $requestType,
            'request_type_label' => $requestTypeLabel,
        ];
    }
}
