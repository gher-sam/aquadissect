<?php

namespace App\Services\ModuleFiles;

use App\Services\DiagramRenderer;
use App\Services\TeachingModuleAssets;
use Illuminate\Support\Str;

final class ModuleVisualDocument
{
    /** The source module has already been projected for the requesting role and edition. */
    public static function diagram(array $module, string $type): array
    {
        $asset = $module[TeachingModuleAssets::TYPES[$type] ?? ''] ?? null;
        abort_unless($asset, 404);
        $sections = array_column(TeachingModuleAssets::identify($module['sections'] ?? []), null, 'id');
        // Apply the disclosure rule even when a caller uses this helper directly.
        if (($module['edition'] ?? 'student') !== 'teacher') {
            abort_unless(($asset['studentVisible'] ?? false) && TeachingModuleAssets::publicSources($asset, $sections), 404);
        }
        $map = $type === 'mind-map';
        $steps = $map ? TeachingModuleAssets::tree($asset['nodes']) : [];
        if (! $map) {
            foreach ($asset['blocks'] as $i => $block) {
                $step = ['heading' => $block['heading'], 'body' => $block['body'] ?? '', 'caption' => $block['caption'] ?? '', 'number' => (string) ($i + 1)];
                if ($ref = $block['figure'] ?? null) {
                    $figure = $sections[$ref['sectionId']]['images'][$ref['index']] ?? null;
                    if ($figure) {
                        $step['image'] = $figure['data'];
                        $step['credit'] = implode("\n", array_filter([$figure['caption'] ?? '', ! empty($figure['source']) ? 'Source: '.$figure['source'] : '']));
                    }
                }
                $steps[] = $step;
            }
        }
        $sources = [];
        foreach ($asset['sourceSectionIds'] as $id) {
            if (isset($sections[$id])) {
                $sources[] = $sections[$id]['heading'];
            }
        }
        $source = implode(' · ', $sources);
        $caption = ($map ? 'Mind map' : 'Infographic').'  /  AquaDissect '.($module['edition'] ?? 'student').' edition';
        $text = [];
        foreach ($steps as $s) {
            $text[] = implode("\n", array_filter([$s['number'].'  '.$s['heading'], $s['body'], $s['caption'] ?? '', $s['credit'] ?? ''], fn ($line) => $line !== ''));
        }
        $text[] = $source !== '' ? 'Source sections: '.$source : 'Source sections have been removed from this draft.';

        return ['title' => $asset['title'], 'caption' => $caption, 'kind' => $map ? 'tree' : 'sequence', 'steps' => $steps,
            'source' => Str::limit($source !== '' ? 'Source sections: '.$source : '', 175),
            'text' => implode("\n\n", $text)];
    }

    /** Keep illustrations legible on landscape slides and portrait document pages. */
    public static function blocks(array $diagram, bool $standalone = false): array
    {
        $figures = [];
        $chunks = array_chunk($diagram['steps'], $diagram['kind'] === 'tree' ? 4 : 2);
        foreach ($chunks as $i => $steps) {
            $panel = $diagram;
            $panel['steps'] = $steps;
            $panel['embedded'] = true;
            $part = count($chunks) > 1 ? 'Part '.($i + 1).' of '.count($chunks) : '';
            $png = (new DiagramRenderer)->png($panel);
            [$w,$h] = getimagesizefromstring($png);
            $figures[] = ['dataUrl' => 'data:image/png;base64,'.base64_encode($png), 'width' => $w, 'height' => $h,
                'caption' => $part, 'source' => ''];
        }

        return [
            ['heading' => $standalone ? '' : $diagram['title'], 'body' => '', 'images' => $figures],
            ['heading' => $standalone ? 'Text alternative' : $diagram['title'].' · Text alternative', 'body' => $diagram['text']],
        ];
    }
}
