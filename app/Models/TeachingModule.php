<?php

namespace App\Models;

use App\Models\Concerns\ReplicatesToDelayedClone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TeachingModule extends Model
{
    use ReplicatesToDelayedClone;

    protected $fillable = ['owner_id'];

    public function versions(): HasMany
    {
        return $this->hasMany(TeachingModuleVersion::class);
    }
}
