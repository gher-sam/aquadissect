<?php

namespace App\Services;

use App\Models\LearningModuleVersion;
use App\Models\User;
use App\Support\WorkspaceAccess;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class HelpLibrary
{
    public function __construct(private TutorialCatalog $tutorials, private LearningModuleGate $gate,
        private LearningModuleCatalog $modules, private SpeciesPackageContent $content) {}

    public function for(User $user): array
    {
        $sources = [];
        $visibleSpecies = config('species-packages.visible_slugs', ['rabbitfish']);
        foreach ($this->tutorials->guides($user->role) as $guide) {
            $id = 'guide-'.$guide['id'];
            $sources[$id] = ['id' => $id, 'type' => 'Guide', 'title' => $guide['title'],
                'url' => route('portal.about', ['guide' => $guide['id']]),
                'lines' => [$guide['purpose'], ...array_map(fn ($s) => $s['title'].'. '.$s['text'], $guide['steps'])]];
        }

        $classes = WorkspaceAccess::classes($user)->where('status', 'active')
            ->when($user->role === 'program_head', fn ($q) => $q->whereHas('course', fn ($c) => $c->where('code', 'MB-304L')))
            ->with('assignments.package.species', 'moduleAssignments.module', 'moduleAssignments.version')->get();
        foreach ($classes as $class) {
            $available = fn ($a) => $a->active && (! $a->starts_at || $a->starts_at->isPast());
            if ($user->role !== 'student' || $this->gate->status($user, $class->id)['satisfied']) {
                foreach ($class->assignments->filter($available) as $a) {
                    $package = $a->package;
                    if ($package?->status !== 'published') continue;
                    if ($visibleSpecies && !in_array($package->species->slug, $visibleSpecies, true)
                        && ($package->manifest['catalogVisibility'] ?? null) !== 'listed') continue;
                    $id = 'lesson-'.$package->id.'-'.$class->id;
                    $sources[$id] = ['id' => $id, 'type' => 'Lesson', 'title' => $package->species->common_name.' v'.$package->version,
                        'section' => $class->name, 'url' => route('portal.library', ['helpLesson' => $package->id, 'sectionId' => $class->id]),
                        'package' => $package, 'classId' => $class->id];
                }
            }
            foreach ($class->moduleAssignments->filter($available) as $a) {
                $version = $a->version;
                if (! $version) continue;
                if ($user->role === 'student') {
                    $pinned = $this->modules->studentPayload($a, $user);
                    if ($version->id !== $pinned['id']) $version = LearningModuleVersion::find($pinned['id']);
                }
                if ($version?->status !== 'published') continue;
                $id = 'module-'.$version->id.'-'.$class->id;
                $sources[$id] = ['id' => $id, 'type' => 'Lesson', 'title' => $a->module->title.' v'.$version->version,
                    'section' => $class->name, 'url' => route('portal.safety', ['helpLesson' => $version->id, 'sectionId' => $class->id]), 'module' => $version];
            }
        }
        return $sources;
    }

    public function citation(array $source): array
    {
        return Arr::only($source, ['id', 'type', 'title', 'url', 'section']);
    }

    public function lines(array $source, User $user): array
    {
        if (isset($source['package'])) {
            $this->content->authorize($user, $source['package'], $source['classId']);
            return $this->content->helpReadings($source['package']);
        }
        if (isset($source['module'])) {
            $steps = $source['module']->manifest['steps'] ?? [];
            return collect($steps)->reject(fn ($step) => ($step['id'] ?? '') === 'tool-selection')
                ->map(fn ($s) => $s['title'].'. '.($s['caption'] ?? ''))->values()->all();
        }
        return $source['lines'];
    }

    public function terms(string $text): array
    {
        $words = str_word_count(Str::lower(Str::ascii(strip_tags($text))), 1);
        return array_values(array_unique(array_filter($words, fn ($w) => strlen($w) > 2 && !in_array($w, [
            'the','and','for','how','what','where','why','can','you','your','that','with','this','are','from','have',
            'which','about','does','would','could','should','please','tell','explain','help','get','more','some','use',
        ]))));
    }
}
