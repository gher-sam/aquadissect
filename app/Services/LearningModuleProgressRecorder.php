<?php

namespace App\Services;

use App\Models\ClassModuleAssignment;
use App\Models\ClassEnrollment;
use App\Models\LearningModuleAttempt;
use App\Models\LearningModuleProgress;
use App\Models\LearningModuleVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LearningModuleProgressRecorder
{
    /** @param array<string, mixed> $data */
    public function record(User $user, LearningModuleVersion $version, array $data): array
    {
        abort_unless($user->role === User::ROLE_STUDENT, 403);
        abort_unless(in_array($version->status, [LearningModuleVersion::STATUS_PUBLISHED, LearningModuleVersion::STATUS_ARCHIVED], true), 403);
        // SQLite has no row locks. Reserve its writer before taking a snapshot, without changing any rows.
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('UPDATE class_enrollments SET id = id WHERE 0 = 1');
        }
        // The enrollment already exists even on the learner's first save.
        $enrollment = ClassEnrollment::query()->where('class_id', $data['classId'])
            ->where('user_id', $user->id)->where('status', 'active')
            ->whereHas('learningClass', fn ($query) => $query->where('status', 'active'))
            ->lockForUpdate()->firstOrFail();
        $classId = $enrollment->class_id;
        $assignment = ClassModuleAssignment::query()->where([
            'class_id' => $classId,
            'learning_module_id' => $version->learning_module_id,
            'active' => true,
        ])->firstOrFail();
        $isAssignedVersion = $assignment->learning_module_version_id === $version->id;
        $isPinnedVersion = LearningModuleProgress::query()->where([
            'user_id' => $user->id,
            'class_id' => $classId,
            'learning_module_version_id' => $version->id,
        ])->exists();
        abort_unless($isAssignedVersion || $isPinnedVersion, 403, 'This learner is assigned to another module version.');

        $manifest = $version->manifest;
        $required = collect($manifest['requiredStepIds'] ?? [])->map(fn ($id) => (string) $id)->values();
        $submitted = collect($data['completedStepIds'] ?? [])->map(fn ($id) => (string) $id)->unique()->values();
        if ($submitted->diff($required)->isNotEmpty()) {
            throw ValidationException::withMessages(['completedStepIds' => 'Progress contains an unknown module step.']);
        }

        $progress = LearningModuleProgress::query()->firstOrNew([
            'user_id' => $user->id,
            'class_id' => $classId,
            'learning_module_version_id' => $version->id,
        ]);
        $merged = collect($progress->completed_step_ids ?? [])->merge($submitted)->unique()->values();
        $attempt = null;
        $duplicate = false;
        if (isset($data['answers'])) {
            $attempt = LearningModuleAttempt::query()->where('user_id', $user->id)
                ->where('attempt_uuid', $data['clientAttemptUuid'])->first();
            if ($attempt) {
                abort_unless($attempt->learning_module_version_id === $version->id && $attempt->class_id === $classId, 409, 'That attempt identifier is already used for another module or section.');
                $duplicate = true;
            } else {
                $questions = collect($manifest['activity']['questions'] ?? []);
                $answers = $data['answers'];
                if ($questions->isEmpty() || count($answers) !== $questions->count() ||
                    $questions->contains(fn (array $question) => !in_array($answers[$question['id']] ?? null, $question['options'], true))) {
                    throw ValidationException::withMessages(['answers' => 'Choose one of the listed options for every tool-selection question.']);
                }
                $score = $questions->filter(fn (array $question) => $answers[$question['id']] === $question['answer'])->count();
                $attempt = LearningModuleAttempt::query()->create([
                    'user_id' => $user->id,
                    'class_id' => $classId,
                    'learning_module_version_id' => $version->id,
                    'attempt_uuid' => $data['clientAttemptUuid'],
                    'score' => $score,
                    'total' => $questions->count(),
                    'source' => $data['source'],
                    'completed_at' => $data['completedAt'],
                    'submitted_at' => now(),
                    'synced_at' => now(),
                ]);
            }
        }

        $hasAttempt = $attempt || LearningModuleAttempt::query()->where([
            'user_id' => $user->id,
            'class_id' => $classId,
            'learning_module_version_id' => $version->id,
        ])->exists();
        $complete = $required->diff($merged)->isEmpty() && $hasAttempt;
        $progress->fill([
            'completed_step_ids' => $merged->all(),
            'source' => $data['source'],
            'completed_at' => $complete ? ($progress->completed_at ?? now()) : null,
            'synced_at' => now(),
        ])->save();

        return [
            'progress' => [
                'completedStepIds' => $progress->completed_step_ids,
                'completedSteps' => count($progress->completed_step_ids),
                'totalSteps' => $required->count(),
                'completed' => $progress->completed_at !== null,
                'completedAt' => $progress->completed_at?->toIso8601String(),
                'activitySubmitted' => (bool) $hasAttempt,
            ],
            'attempt' => $attempt ? ['score' => $attempt->score, 'total' => $attempt->total] : null,
            'duplicate' => $duplicate,
            'assignmentId' => $assignment->id,
        ];
    }
}
