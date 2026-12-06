<?php

namespace App\Models;

use App\Models\Concerns\ReplicatesToDelayedClone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TeachingModuleVersion extends Model
{
    use ReplicatesToDelayedClone;

    protected $fillable = ['teaching_module_id', 'version', 'revision', 'status', 'title', 'content', 'author_id',
        'original', 'contributor_ids', 'reviewer_id', 'review_notes', 'review_evidence', 'reviewed_at', 'published_at'];

    protected $casts = ['content' => 'array', 'original' => 'array', 'contributor_ids' => 'array', 'version' => 'integer', 'revision' => 'integer',
        'reviewed_at' => 'datetime', 'published_at' => 'datetime'];

    public function module(): BelongsTo
    {
        return $this->belongsTo(TeachingModule::class, 'teaching_module_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(TeachingModuleAssignment::class);
    }
}
