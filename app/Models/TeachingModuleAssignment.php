<?php

namespace App\Models;

use App\Models\Concerns\ReplicatesToDelayedClone;
use Illuminate\Database\Eloquent\Model;

class TeachingModuleAssignment extends Model
{
    use ReplicatesToDelayedClone;

    protected $fillable = ['teaching_module_id', 'teaching_module_version_id', 'class_id', 'assigned_by'];
}
