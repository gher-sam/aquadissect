<?php

namespace App\Services;

use App\Models\SpeciesPackage;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ZipArchive;

class InitialSpeciesPackage
{
    public function __construct(private readonly SpeciesPackageImporter $importer) {}

    public function create(User $actor, array $draft, array $uploads): SpeciesPackage
    {
        abort_unless($actor->isActive() && $actor->isAdministrator(), 403);
        $slug = Str::slug($draft['scientificName']);
        if (!$slug || strlen($slug) > 120 || preg_match('/^(con|prn|aux|nul|com[0-9]|lpt[0-9])$/', $slug)) {
            throw ValidationException::withMessages(['scientificName' => 'Enter a scientific name that can identify this species in the catalog.']);
        }
        $quiz = ['formative' => true, 'questions' => $draft['questions']];
        FormativeKnowledgeCheck::validate($quiz, true);
        $manifest = [
            'schemaVersion' => '1.0', 'packageVersion' => '1.0.0', 'minimumApplicationVersion' => '1.0.0',
            'species' => ['slug' => $slug] + Arr::only($draft, ['commonName', 'scientificName', 'taxonomicGroup', 'description']),
            'speciesProfile' => ['description' => $draft['description']],
            'lessonKey' => $slug.'-anatomy', 'activityMode' => 'anatomy_only', 'catalogVisibility' => 'listed',
            'viewer' => ['profile' => 'layered-2d'], 'safetyNotices' => [$draft['safety']],
            'references' => $draft['references'],
        ];
        $files = [];
        $maps = [];
        foreach (['natural', 'external', 'internal'] as $layer) {
            $credit = $draft['credits'][$layer];
            $path = "assets/{$layer}.webp";
            [$files[$path], $width, $height] = $this->image($uploads[$layer], $layer);
            $manifest['assets'][$layer] = $path;
            $manifest['licenses'][] = ['scope' => $path, 'name' => $credit['license'], 'source' => $credit['source']];
            $manifest['assetProvenance'][$layer] = [
                'asset' => $path, 'source' => $credit['source'], 'creationMethod' => $credit['method'],
                'aiGenerated' => str_starts_with($credit['method'], 'AI-'), 'personalMetadataRemoved' => true,
                'reviewStatus' => 'awaiting_faculty_review',
            ];
            if ($layer !== 'natural') {
                $maps[$layer] = [
                    'layer' => $layer, 'width' => $width, 'height' => $height, 'imageSha256' => hash('sha256', $files[$path]),
                    'basis' => $credit['method'] === 'Specimen photograph' ? 'photograph' : 'illustration',
                    'sources' => $draft['references'], 'parts' => [], 'unmapped' => [],
                ];
            }
        }

        [$anatomy, $lesson] = $this->activities($draft, $maps, $manifest['lessonKey']);
        foreach (compact('anatomy', 'lesson', 'quiz') as $key => $content) {
            $path = "content/{$key}.json";
            $manifest['content'][$key] = $path;
            $files[$path] = json_encode($content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }
        $manifest['files'] = array_map(fn ($bytes) => hash('sha256', $bytes), $files);
        $files['manifest.json'] = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return $this->store($files, $actor);
    }

    private function activities(array $draft, array $maps, string $key): array
    {
        $seen = [];
        $structures = [];
        $steps = [[
            'eyebrow' => 'Orientation', 'title' => $draft['title'], 'description' => $draft['description'],
            'prompt' => $draft['safety'], 'kind' => 'continue', 'action' => 'Explore the specimen', 'targets' => [],
        ]];
        $depths = [0];
        foreach ($draft['structures'] as $index => $part) {
            $layer = $part['layer'];
            $id = 'part-'.($index + 1);
            $label = $part['name'];
            $identity = $layer.'-'.mb_strtolower($label);
            if (isset($seen[$identity])) {
                throw ValidationException::withMessages(['structures' => "Use distinct names on the {$layer} layer. Check {$label}."]);
            }
            $seen[$identity] = true;
            $structures[] = ['id' => $id, 'color' => $layer === 'external' ? '#1164bc' : '#087e75']
                + Arr::only($part, ['name', 'system', 'summary', 'detail', 'layer']);
            if ($part['points'] !== []) {
                if (!empty($part['reason']) || !AnatomyRegionSchema::validPolygon($part['points'])) {
                    throw ValidationException::withMessages(['structures' => "Check the outline for {$label}. Use at least three points without crossing the boundary."]);
                }
                $maps[$layer]['parts'][$id] = ['label' => $label, 'polygons' => [$part['points']]];
            } else {
                $maps[$layer]['unmapped'][$id] = $part['reason'] ?? '';
            }
            $steps[] = [
                'eyebrow' => ucfirst($layer).' anatomy', 'title' => $label, 'description' => $part['summary'],
                'prompt' => $part['task'], 'kind' => 'targets', 'targets' => [$id], 'action' => 'Continue',
            ];
            $depths[] = $layer === 'external' ? 40 : 100;
        }
        $steps[] = [
            'eyebrow' => 'Knowledge check', 'title' => 'Check your understanding', 'kind' => 'quiz',
            'description' => $draft['objective'], 'prompt' => 'Choose one answer for each question.',
            'action' => 'Check my answers', 'targets' => [],
        ];
        $depths[] = end($depths);

        return [
            ['structures' => $structures, 'regionMaps' => $maps],
            [
                'key' => $key, 'title' => $draft['title'], 'subtitle' => $draft['commonName'],
                'description' => $draft['description'], 'duration' => $draft['duration'].' min',
                'learningGoals' => [$draft['objective']], 'stepDepths' => $depths, 'steps' => $steps,
            ],
        ];
    }

    private function image(UploadedFile $upload, string $layer): array
    {
        $path = $upload->getRealPath();
        $size = @getimagesize($path);
        if (!$size || $size[0] * $size[1] > 20000000 || max($size[0], $size[1]) > 16383) {
            throw ValidationException::withMessages([$layer => "Use a valid {$layer} image up to 20 megapixels and 16,383 pixels per side."]);
        }
        abort_unless(function_exists('imagewebp'), 503, 'Image conversion is unavailable.');
        $image = @imagecreatefromstring(file_get_contents($path));
        if (!$image) {
            throw ValidationException::withMessages([$layer => "Cannot decode the {$layer} image."]);
        }
        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        ob_start();
        try {
            $ok = imagewebp($image, null, 95);
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        abort_unless($ok && $bytes, 503, 'Image conversion failed.');

        return [$bytes, $size[0], $size[1]];
    }

    private function store(array $files, User $actor): SpeciesPackage
    {
        File::ensureDirectoryExists(storage_path('app/private'));
        $path = storage_path('app/private/'.Str::uuid().'.aqpack');
        $zip = new ZipArchive;
        try {
            abort_unless($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) === true, 500);
            try {
                foreach ($files as $name => $bytes) {
                    abort_unless($zip->addFromString($name, $bytes), 500);
                }
            } finally {
                abort_unless($zip->close(), 500);
            }

            return $this->importer->import(new UploadedFile($path, 'initial.aqpack', 'application/zip', null, true), $actor, initialOnly: true);
        } finally {
            File::delete($path);
        }
    }
}
