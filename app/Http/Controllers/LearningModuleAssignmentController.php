<?php

namespace App\Http\Controllers;

use App\Models\ClassInstructor;
use App\Models\ClassModuleAssignment;
use App\Models\LearningClass;
use App\Models\LearningModule;
use App\Models\LearningModuleVersion;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LearningModuleAssignmentController extends Controller
{
    public function store(Request $request, LearningClass $class): JsonResponse
    {
        $user = $request->user();
        if ($user->role === User::ROLE_INSTRUCTOR) {
            abort_unless(ClassInstructor::query()->where(['class_id' => $class->id, 'user_id' => $user->id])->exists(), 403);
        }
        $data = $request->validate([
            'versionId' => ['required', 'integer', 'exists:learning_module_versions,id'],
            'required' => ['sometimes', 'boolean'],
            'dueAt' => ['nullable', 'date'],
        ]);
        $assignment = DB::transaction(function () use ($class, $data, $user) {
            $section = LearningClass::query()->lockForUpdate()->findOrFail($class->id);
            if ($section->status !== 'active' || $section->course?->code !== 'MB-304L') {
                throw ValidationException::withMessages(['classId' => 'Choose an active MB 304L section.']);
            }
            $version = LearningModuleVersion::query()->whereKey($data['versionId'])
                ->where('status', LearningModuleVersion::STATUS_PUBLISHED)->lockForUpdate()->firstOrFail();
            $required = (bool) ($data['required'] ?? true);
            if (! $required && $version->module->slug === LearningModule::SAFETY_TOOLS_SLUG) {
                throw ValidationException::withMessages(['required' => 'Safety & Tools must be assigned as required.']);
            }
            $assignment = ClassModuleAssignment::query()->firstOrNew([
                'class_id' => $section->id, 'learning_module_id' => $version->learning_module_id,
            ]);
            $assignment->fill([
                'learning_module_version_id' => $version->id,
                'required' => $required,
                'active' => true,
            ]);
            if (array_key_exists('dueAt', $data)) {
                $assignment->due_at = $data['dueAt'];
            }
            if ($assignment->isDirty()) {
                $assignment->fill(['assigned_by' => $user->id, 'assigned_at' => now()])->save();
            }

            return $assignment;
        });

        return response()->json(['assignment' => $assignment], 201);
    }
}
