<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class TeachingModuleContent
{
    private const DEFAULTS = [
        'title' => '', 'objectives' => [], 'sections' => [], 'activities' => [], 'references' => [],
        'teacherNotes' => '', 'simulation' => null, 'teacherVerdict' => '', 'aiAssisted' => [],
        'mindMap' => null, 'infographic' => null, 'teacherReport' => null,
    ];

    public function normalize(array $input, array $existing = []): array
    {
        $this->check(strlen(json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) <= 10 * 1024 * 1024,
            'The combined text, tables and figures exceed the 10 MiB module limit.');
        $rules = [
            'content' => 'required|array:'.implode(',', array_keys(self::DEFAULTS)),
            'content.title' => 'required|string|max:200',
            'content.sections' => 'sometimes|array|list|max:50',
            'content.sections.*' => 'required|array:id,heading,body,studentVisible,tables,images',
            'content.sections.*.id' => ['sometimes', 'required', 'string', 'distinct:strict', TeachingModuleAssets::ID],
            'content.sections.*.heading' => 'required|string|max:200',
            'content.sections.*.body' => 'nullable|string|max:20000',
            'content.sections.*.studentVisible' => 'sometimes|boolean',
            'content.sections.*.tables' => 'sometimes|array|list|max:10',
            'content.sections.*.tables.*' => 'array:rows',
            'content.sections.*.tables.*.rows' => 'required|array|list|max:60',
            'content.sections.*.tables.*.rows.*' => 'required|array|list|max:12',
            'content.sections.*.tables.*.rows.*.*' => 'nullable|string|max:1200',
            'content.sections.*.images' => 'sometimes|array|list|max:10',
            'content.sections.*.images.*' => 'required|array:data,caption,source',
            'content.sections.*.images.*.data' => 'required|string|max:2796300',
            'content.sections.*.images.*.caption' => 'nullable|string|max:500',
            'content.sections.*.images.*.source' => 'nullable|string|max:500',
            'content.teacherNotes' => 'nullable|string|max:20000',
            'content.teacherVerdict' => 'nullable|string|max:20000',
            'content.aiAssisted' => 'sometimes|array|list|max:7',
            'content.aiAssisted.*' => 'required|string|distinct:strict|in:assist,draft,simulate,verdict,mindMap,infographic,teacherReport',
            'content.simulation' => 'nullable|array:title,nodes',
            'content.simulation.title' => 'required_with:content.simulation|string|max:200',
            'content.simulation.nodes' => 'required_with:content.simulation|array|list|max:20',
            'content.simulation.nodes.*' => 'required|array:id,prompt,choices',
            'content.simulation.nodes.*.id' => ['required', 'string', 'distinct:strict', 'regex:/^[A-Za-z0-9_-]{1,40}$/D'],
            'content.simulation.nodes.*.prompt' => 'required|string|max:3000',
            'content.simulation.nodes.*.choices' => 'present|array|list|max:6',
            'content.simulation.nodes.*.choices.*' => 'required|array:label,feedback,next',
            'content.simulation.nodes.*.choices.*.label' => 'required|string|max:300',
            'content.simulation.nodes.*.choices.*.feedback' => 'nullable|string|max:2500',
            'content.simulation.nodes.*.choices.*.next' => 'nullable|string|max:40',
        ];
        foreach (['objectives', 'activities', 'references'] as $key) {
            $rules["content.$key"] = 'sometimes|array|list|max:50';
            $rules["content.$key.*"] = 'required|string|max:2000';
        }
        Validator::make(['content' => $input], $rules)->validate();
        $content = array_replace(self::DEFAULTS, array_intersect_key($existing, array_flip(['mindMap', 'infographic', 'teacherReport'])), $input);
        $content['teacherNotes'] ??= '';
        $content['teacherVerdict'] ??= '';
        $known = [];
        foreach ($existing['sections'] ?? [] as $section) {
            foreach ($section['images'] ?? [] as $image) {
                $known[hash('sha256', $image['data'])] = true;
            }
        }
        $imageCount = 0;
        $imageBytes = 0;
        foreach ($content['sections'] as &$section) {
            $section['body'] ??= '';
            $section['studentVisible'] = (bool) ($section['studentVisible'] ?? true);
            $section['tables'] ??= [];
            $section['images'] ??= [];
            foreach ($section['tables'] as &$table) {
                foreach ($table['rows'] as &$row) {
                    $row = array_map(fn ($cell) => (string) $cell, $row);
                }
                unset($row);
            }
            unset($table);
            foreach ($section['images'] as &$image) {
                $this->check(++$imageCount <= 20, 'A module can contain up to 20 figures.');
                if (! isset($known[hash('sha256', $image['data'])])) {
                    $image['data'] = $this->cleanFigure($image['data']);
                }
                $encoded = substr($image['data'], strpos($image['data'], ',') + 1);
                $imageBytes += intdiv(strlen($encoded) * 3, 4) - substr_count(substr($encoded, -2), '=');
                $this->check($imageBytes <= 6 * 1024 * 1024, 'Use up to 6 MiB of figures per module.');
                $image['caption'] ??= '';
                $image['source'] ??= '';
            }
            unset($image);
        }
        unset($section);
        if (is_array($content['simulation'])) {
            $this->check(! empty($content['simulation']['nodes']), 'A simulation needs at least one step.');
            $nodes = &$content['simulation']['nodes'];
            $indexes = array_flip(array_column($nodes, 'id'));
            $reached = [$nodes[0]['id'] => true];
            foreach ($nodes as $index => &$node) {
                $this->check(isset($reached[$node['id']]), 'Every simulation step must be reachable from the first step.');
                foreach ($node['choices'] as &$choice) {
                    $choice['feedback'] ??= '';
                    $choice['next'] ??= null;
                    if ($choice['next'] !== null) {
                        $this->check(isset($indexes[$choice['next']]) && $indexes[$choice['next']] > $index, 'A simulation choice must finish or point to a later step.');
                        $reached[$choice['next']] = true;
                    }
                }
                unset($choice);
            }
            unset($node, $nodes);
        }

        TeachingModuleAssets::normalize($content, $existing);
        $this->check(strlen(json_encode($content, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) <= 10 * 1024 * 1024,
            'The combined module, visuals and teaching guide exceed the 10 MiB limit.');

        return $content;
    }

    public function authoring(array $content): array
    {
        $content['sections'] = TeachingModuleAssets::identify($content['sections'] ?? []);

        return $content + ['mindMap' => null, 'infographic' => null, 'teacherReport' => null];
    }

    public function learner(array $content): array
    {
        $content = $this->authoring($content);
        unset($content['teacherNotes'], $content['teacherVerdict'], $content['aiAssisted'], $content['teacherReport']);
        $sections = array_column($content['sections'], null, 'id');
        foreach (TeachingModuleAssets::TYPES as $key) {
            $v = $content[$key] ?? null;
            if (! $v || ! ($v['studentVisible'] ?? false) || ! TeachingModuleAssets::publicSources($v, $sections)) {
                unset($content[$key]);
            }
        }
        $content['sections'] = array_values(array_filter($content['sections'], fn ($s) => $s['studentVisible'] ?? true));

        return $content;
    }

    public function ready(array $content): void
    {
        $visible = $this->learner($content)['sections'];
        $this->check(count($visible) > 0, 'Add a learner-visible section before submission.');
        foreach ($visible as $section) {
            $this->check(trim($section['body']) !== '' || $section['images'] || $section['tables'], 'Complete each learner-visible section before submission.');
        }
        foreach ($content['sections'] as $section) {
            foreach ($section['images'] as $image) {
                $this->check($image['caption'] !== '' && $image['source'] !== '', 'Supply a caption and source for each figure before submission.');
            }
        }
    }

    private function cleanFigure(string $value): string
    {
        $this->check((bool) preg_match('~^data:image/(png|jpeg);base64,~', $value, $match), 'Figures must be PNG or JPEG images.');
        $bytes = base64_decode(substr($value, strlen($match[0])), true);
        $this->check(is_string($bytes) && strlen($bytes) <= 2 * 1024 * 1024, 'Use a PNG or JPEG figure of at most 2 MiB.');
        $size = @getimagesizefromstring($bytes);
        $this->check($size && $size[0] * $size[1] <= 8000000 && $size['mime'] === 'image/'.$match[1], 'Supply an image of at most eight megapixels that matches its declared type.');
        $image = @imagecreatefromstring($bytes);
        $this->check($image !== false, 'This image cannot be decoded.');
        imagealphablending($image, false);
        imagesavealpha($image, true);
        ob_start();
        try {
            $ok = $match[1] === 'png' ? imagepng($image, null, 8) : imagejpeg($image, null, 87);
            $clean = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $this->check($ok && is_string($clean) && strlen($clean) <= 2 * 1024 * 1024, 'Resize the figure until its playback copy fits in 2 MiB.');

        return $match[0].base64_encode($clean);
    }

    private function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['content' => $message]);
        }
    }
}
