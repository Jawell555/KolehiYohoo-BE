<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Review extends Model
{
    use HasFactory;

    protected $table = 'reviews';

    protected $primaryKey = 'review_id';

    public $timestamps = true;

    protected $fillable = [
        'university_id',
        'student_id',
        'title',
        'content',
        'sentiment',
        'author_role',
        'academic_program',
        'year_level',
        'tags',
        'helpful_count',
        'source',
        'source_url',
        'is_approved',
        'created_at',
        'updated_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'helpful_count' => 'integer',
            'is_approved' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function university(): BelongsTo
    {
        return $this->belongsTo(University::class, 'university_id', 'university_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id', 'student_id');
    }

    /**
     * @return array<string, mixed>
     */
    public function toApiArray(bool $userHasVoted = false, bool $isSystemWide = false, ?string $sourceCampusName = null): array
    {
        $tags = is_array($this->tags) ? $this->tags : [];
        $programParts = array_filter([$this->academic_program, $this->year_level]);
        $programLabel = ! empty($programParts) ? implode(' • ', $programParts) : 'Student Review';

        return [
            'id' => $this->review_id,
            'university_id' => $this->university_id,
            'role' => $this->author_role ?: 'Anonymous Student',
            'program' => $programLabel,
            'academic_program' => $this->academic_program,
            'year_level' => $this->year_level,
            'date' => $this->created_at ? $this->created_at->diffForHumans() : 'Recently',
            'sentiment' => $this->sentiment ?: 'positive',
            'title' => $this->title ?: 'Campus Experience Review',
            'content' => $this->content ?: '',
            'tags' => array_values($tags),
            'helpfulCount' => (int) ($this->helpful_count ?? 0),
            'userHasVoted' => $userHasVoted,
            'source' => $this->source ?: 'platform',
            'source_url' => $this->source_url,
            'created_at' => $this->created_at?->toISOString(),
            'is_system_wide' => $isSystemWide,
            'source_campus_name' => $sourceCampusName,
        ];
    }
}
