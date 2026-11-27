<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Requirement extends Model
{
    protected $table = 'requirements';

    protected $primaryKey = 'req_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'int';

    protected $fillable = [
        'req_id',
        'university_id',
        'req_type_id',
    ];

    public function university(): BelongsTo
    {
        return $this->belongsTo(University::class, 'university_id', 'university_id');
    }

    public function requirementType(): BelongsTo
    {
        return $this->belongsTo(RequirementType::class, 'req_type_id', 'req_type_id');
    }
}
