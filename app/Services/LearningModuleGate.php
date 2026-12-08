<?php

namespace App\Services;

use App\Models\ClassModuleAssignment;
use App\Models\LearningClass;
use App\Models\LearningModule;
use App\Models\LearningModuleOverride;
use App\Models\LearningModuleProgress;
use App\Models\LearningModuleVersion;
use App\Models\SpeciesPackage;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class LearningModuleGate
{
    /** @return array{satisfied: bool, required: int, completed: int, overridden: int, safetyStatus: string, safetyExceptionActive: bool, lockReason: ?string} */
    public function status(User $user, int $classId): array
    {
        $assignments = ClassModuleAssignment::query()
            ->with('module')
            ->where('class_id', $classId)
            ->where('required', true)
            ->where('active', true)
            ->whereHas('version', fn ($query) => $query->whereIn('status', [
                LearningModuleVersion::STATUS_PUBLISHED,
                LearningModuleVersion::STATUS_ARCHIVED,
            ]))
            ->get();
        $completed = 0;
        $overridden = 0;
        $pending = 0;
        $safetyStatus = 'unassigned';
        $safetyExceptionActive = false;

        foreach ($assignments as $assignment) {
            $exception = $this->hasOverride($user, $assignment);
            $complete = LearningModuleProgress::query()
                ->where('user_id', $user->id)
                ->where('class_id', $classId)
                ->whereHas('version', fn ($query) => $query
                    ->where('learning_module_id', $assignment->learning_module_id))
                ->whereNotNull('completed_at')->exists();
            $completed += (int) $complete;
            $overridden += (int) $exception;
            $pending += (int) (!$complete && !$exception);
            if ($assignment->module->slug === LearningModule::SAFETY_TOOLS_SLUG) {
                $safetyStatus = $complete ? 'completed' : ($exception ? 'exception' : 'blocked');
                $safetyExceptionActive = $exception;
            }
        }

        $lockReason = null;
        if ($safetyStatus === 'unassigned') {
            $published = LearningModuleVersion::query()->where('status', LearningModuleVersion::STATUS_PUBLISHED)
                ->whereHas('module', fn ($query) => $query->where('slug', LearningModule::SAFETY_TOOLS_SLUG))->exists();
            $lockReason = $published
                ? 'Your instructor or administrator must assign the published Safety & Tools module as required for this section before you can open the lesson.'
                : 'No Safety & Tools version is available for assignment. An administrator must publish a reviewed version, then staff must assign it to your section.';
        } elseif ($pending > 0) {
            $lockReason = 'Complete every required Safety & Tools step and submit the tool-selection activity, or ask your instructor about a documented exception.';
        }

        return [
            'satisfied' => $lockReason === null,
            'required' => $assignments->count(),
            'completed' => $completed,
            'overridden' => $overridden,
            'safetyStatus' => $safetyStatus,
            'safetyExceptionActive' => $safetyExceptionActive,
            'lockReason' => $lockReason,
        ];
    }

    public function hasOverride(User $user, ClassModuleAssignment $assignment): bool
    {
        return LearningModuleOverride::query()
            ->where('class_id', $assignment->class_id)
            ->where('learning_module_id', $assignment->learning_module_id)
            ->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', $user->id))
            ->exists();
    }

    public function resolveSpeciesClass(User $user, SpeciesPackage $package, ?int $requestedClassId): ?int
    {
        if ($user->role !== User::ROLE_STUDENT) {
            return null;
        }

        $ids = LearningClass::query()->where('status', 'active')
            ->whereHas('enrollments', fn ($query) => $query->where('user_id', $user->id)->where('status', 'active'))
            ->whereHas('assignments', fn ($query) => $query->where('species_package_id', $package->id)->where('active', true))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($requestedClassId !== null) {
            abort_unless(in_array($requestedClassId, $ids, true), 403, 'The selected section does not assign this package.');
            $classId = $requestedClassId;
        } elseif (count($ids) === 1) {
            $classId = $ids[0];
        } elseif ($ids === []) {
            abort(403, 'This package is not assigned to an active section.');
        } else {
            throw ValidationException::withMessages(['classId' => 'Choose the section before opening this lesson.']);
        }

        $status = $this->status($user, $classId);
        if (! $status['satisfied']) {
            throw ValidationException::withMessages(['prerequisite' => $status['lockReason']]);
        }

        return $classId;
    }
}
