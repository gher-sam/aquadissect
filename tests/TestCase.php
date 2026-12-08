<?php

namespace Tests;

use App\Models\ClassModuleAssignment;
use App\Models\LearningClass;
use App\Models\LearningModule;
use App\Models\LearningModuleOverride;
use App\Models\LearningModuleVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function grantSectionSafetyException(LearningClass $section): LearningModuleOverride
    {
        $version = LearningModuleVersion::whereHas('module', fn ($query) => $query->where('slug', LearningModule::SAFETY_TOOLS_SLUG))
            ->orderBy('id')->firstOrFail();
        if ($version->status !== LearningModuleVersion::STATUS_PUBLISHED) {
            $version->update(['status' => LearningModuleVersion::STATUS_PUBLISHED]);
        }
        $actor = User::where('role', User::ROLE_ADMIN)->firstOrFail();
        ClassModuleAssignment::updateOrCreate(['class_id' => $section->id, 'learning_module_id' => $version->learning_module_id], [
            'learning_module_version_id' => $version->id, 'assigned_by' => $actor->id, 'assigned_at' => now(), 'active' => true, 'required' => true,
        ]);

        return LearningModuleOverride::create(['class_id' => $section->id, 'learning_module_id' => $version->learning_module_id,
            'granted_by' => $actor->id, 'granted_at' => now(), 'reason' => 'Synthetic section exception for a lesson workflow test.']);
    }
}
