<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CourseProgramRequest extends Model
{
    protected $table = 'course_program_requests';

    protected $fillable = [
        'university_id',
        'institution_id',
        'requested_by_user_id',
        'course_name',
        'category_name',
        'normalized_name',
        'status',
        'resolved_course_id',
        'reviewed_by_user_id',
        'admin_note',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
        ];
    }

    public function university()
    {
        return $this->belongsTo(University::class, 'university_id', 'university_id');
    }

    public function institution()
    {
        return $this->belongsTo(Institution::class, 'institution_id', 'institution_id');
    }

    public function requestedBy()
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function reviewedBy()
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    public function resolvedCourse()
    {
        return $this->belongsTo(Course::class, 'resolved_course_id', 'course_id');
    }
}
