<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class TeachingModuleAssets
{
    public const TYPES = ['mind-map' => 'mindMap', 'infographic' => 'infographic'];

    public const ID = 'regex:/^[A-Za-z0-9_-]{1,64}$/D';

    /** Give legacy sections stable keys without writing to existing versions on read. */
    public static function identify(array $sections, array $prior = []): array
    {
        $used = array_fill_keys(array_column($sections, 'id'), true);
        foreach ($sections as $i => &$s) {
            if (! isset($s['id'])) {
                $candidate = $prior[$i]['id'] ?? 'section-'.($i + 1);
                $suffix = 0;
                while (isset($used[$candidate])) {
                    $candidate = 'section-'.($i + 1).'-'.(++$suffix);
                }
                $s['id'] = $candidate;
                $used[$candidate] = true;
            }
        }

        return $sections;
    }

    public static function normalize(array &$content, array $existing): void
    {
        $prior = self::identify($existing['sections'] ?? []);
        $content['sections'] = self::identify($content['sections'], $prior);
        $old = array_column($prior, null, 'id');
        $sections = array_column($content['sections'], null, 'id');
        foreach (self::TYPES as $key) {
            if (! isset($content[$key])) {
                continue;
            }
            $v = $content[$key];
            $rules = [
                'visual' => 'required|array:title,generationId,studentVisible,sourceSectionIds,'.($key === 'mindMap' ? 'nodes' : 'blocks'),
                'visual.generationId' => ['sometimes', 'required', 'string', self::ID],
                'visual.title' => 'required|string|max:160',
                'visual.studentVisible' => 'required|boolean',
                'visual.sourceSectionIds' => 'required|array|list|min:1|max:50',
                'visual.sourceSectionIds.*' => ['required', 'string', 'distinct:strict', self::ID],
            ];
            if ($key === 'mindMap') {
                $rules += [
                    'visual.nodes' => 'required|array|list|min:1|max:20',
                    'visual.nodes.*' => 'required|array:id,parentId,label,detail',
                    'visual.nodes.*.id' => ['required', 'string', 'distinct:strict', self::ID],
                    'visual.nodes.*.parentId' => ['present', 'nullable', 'string', self::ID],
                    'visual.nodes.*.label' => 'required|string|max:100',
                    'visual.nodes.*.detail' => 'nullable|string|max:300',
                ];
            } else {
                $rules += [
                    'visual.blocks' => 'required|array|list|min:1|max:12',
                    'visual.blocks.*' => 'required|array:heading,body,caption,figure',
                    'visual.blocks.*.heading' => 'required|string|max:100',
                    'visual.blocks.*.body' => 'nullable|string|max:500',
                    'visual.blocks.*.caption' => 'nullable|string|max:250',
                    'visual.blocks.*.figure' => 'nullable|array:sectionId,index',
                    'visual.blocks.*.figure.sectionId' => ['required_with:visual.blocks.*.figure', 'string', self::ID],
                    'visual.blocks.*.figure.index' => 'required_with:visual.blocks.*.figure|integer|min:0|max:9',
                ];
            }
            Validator::make(['visual' => $v], $rules)->validate();
            if ($key === 'mindMap') {
                self::tree($v['nodes']);
            }
            $previous = $existing[$key] ?? [];
            $v['generationId'] ??= $previous['generationId'] ?? (string) Str::uuid();
            foreach ($v['sourceSectionIds'] as $id) {
                if (! isset($sections[$id]) && ! in_array($id, $previous['sourceSectionIds'] ?? [], true)) {
                    self::invalid('Select source sections from this module.');
                }
            }
            // Rebinding an unchanged asset must not erase its private-source provenance.
            // A fresh visual can be generated from the remaining public text.
            $items = $key === 'mindMap' ? 'nodes' : 'blocks';
            $sameGeneration = $previous && (($previous['generationId'] ?? $v['generationId']) === $v['generationId'] || $previous[$items] === $v[$items]);
            if ($sameGeneration) {
                foreach (array_diff($previous['sourceSectionIds'], $v['sourceSectionIds']) as $id) {
                    if (! ($sections[$id]['studentVisible'] ?? false)) {
                        $v['sourceSectionIds'][] = $id;
                    }
                }
                if (count($v['sourceSectionIds']) > 50) {
                    self::invalid('Regenerate this visual from the current source sections.');
                }
            }
            $show = (bool) $v['studentVisible'] && self::publicSources($v, $sections);
            if ($previous) {
                // A source edit, replacement, removal or visibility change invalidates the earlier disclosure decision.
                foreach ($previous['sourceSectionIds'] as $id) {
                    if (! isset($sections[$id], $old[$id]) || self::signature($old[$id]) !== self::signature($sections[$id])) {
                        $show = false;
                    }
                }
                if ($previous['sourceSectionIds'] !== $v['sourceSectionIds']) {
                    $show = false;
                }
            }
            if ($key === 'infographic') {
                foreach ($v['blocks'] as $i => &$block) {
                    $ref = $block['figure'] ?? null;
                    if (! $ref) {
                        continue;
                    }
                    $id = $ref['sectionId'];
                    $index = (int) $ref['index'];
                    if (! in_array($id, $v['sourceSectionIds'], true)) {
                        self::invalid('A figure must belong to a selected source section.');
                    }
                    $figure = $sections[$id]['images'][$index] ?? null;
                    $previousRef = $previous['blocks'][$i]['figure'] ?? null;
                    if ($previousRef && $previousRef['sectionId'] === $id && (int) $previousRef['index'] === $index) {
                        $bytes = $old[$id]['images'][$index]['data'] ?? null;
                        if ($bytes !== ($figure['data'] ?? null)) {
                            $target = $bytes ? array_search($bytes, array_column($sections[$id]['images'] ?? [], 'data'), true) : false;
                            $figure = $target === false ? null : $sections[$id]['images'][$target];
                            $index = $target === false ? 0 : $target;
                            $show = false;
                        }
                    }
                    if (! $figure || trim($figure['caption'] ?? '') === '' || trim($figure['source'] ?? '') === '') {
                        if (! $previousRef) {
                            self::invalid('Select an existing figure with a caption and source.');
                        }
                        $block['figure'] = null;
                        $show = false;
                    } else {
                        $block['figure'] = ['sectionId' => $id, 'index' => $index];
                    }
                }
                unset($block);
            }
            $v['studentVisible'] = $show;
            $content[$key] = $v;
        }
        if (isset($content['teacherReport'])) {
            Validator::make(['guide' => $content['teacherReport']], [
                'guide' => 'required|array:title,sections',
                'guide.title' => 'required|string|max:200',
                'guide.sections' => 'required|array|list|min:1|max:12',
                'guide.sections.*' => 'required|array:heading,body',
                'guide.sections.*.heading' => 'required|string|max:120',
                'guide.sections.*.body' => 'nullable|string|max:8000',
            ])->validate();
        }
    }

    public static function publicSources(array $visual, array $sections): bool
    {
        if (empty($visual['sourceSectionIds'])) {
            return false;
        }
        foreach ($visual['sourceSectionIds'] as $id) {
            if (! ($sections[$id]['studentVisible'] ?? false)) {
                return false;
            }
        }
        foreach ($visual['blocks'] ?? [] as $block) {
            if ($ref = $block['figure'] ?? null) {
                if (! in_array($ref['sectionId'], $visual['sourceSectionIds'], true) || ! isset($sections[$ref['sectionId']]['images'][$ref['index']])) {
                    return false;
                }
            }
        }

        return true;
    }

    /** Local teacher guide for versions that do not yet have an edited guide. */
    public static function guide(array $module): array
    {
        $sequence = $materials = $practice = [];
        foreach ($module['sections'] ?? [] as $i => $s) {
            $sequence[] = ($i + 1).'. '.$s['heading'].(trim($s['body'] ?? '') !== '' ? "\n".trim($s['body']) : '');
            if (preg_match('/\b(materials|equipment|supplies)\b/i', $s['heading']) && ! empty($s['body'])) {
                $materials[] = $s['body'];
            }
            foreach ($s['images'] ?? [] as $figure) {
                $materials[] = implode(' · ', array_filter([$figure['caption'] ?? '', $figure['source'] ?? '']));
            }
        }
        $sim = $module['simulation'] ?? null;
        if ($sim) {
            $numbers = array_flip(array_column($sim['nodes'], 'id'));
            $practice[] = $sim['title'];
            foreach ($sim['nodes'] as $i => $node) {
                $practice[] = 'Step '.($i + 1).'. '.$node['prompt'];
                foreach ($node['choices'] as $choice) {
                    $dest = $choice['next'] ?? null;
                    $practice[] = implode("\n", array_filter([$choice['label'], $choice['feedback'] ?? '',
                        $dest !== null && isset($numbers[$dest]) ? 'Continue to step '.($numbers[$dest] + 1).'.' : 'End of this path.']));
                }
            }
        }
        $parts = [
            'Learning objectives' => implode("\n", $module['objectives'] ?? []),
            'Teaching sequence' => implode("\n\n", $sequence),
            'Materials' => implode("\n", array_filter($materials)),
            'Learning activities' => implode("\n", $module['activities'] ?? []),
            'Simulation branches and feedback' => implode("\n\n", $practice),
            'Facilitation notes' => $module['teacherNotes'] ?? '',
            'Fictional teacher verdict' => $module['teacherVerdict'] ?? '',
            'References' => implode("\n", $module['references'] ?? []),
        ];
        $sections = [];
        foreach ($parts as $heading => $body) {
            $sections[] = ['heading' => $heading, 'body' => trim($body) !== '' ? $body : 'No material recorded for this section.'];
        }

        return ['title' => 'Teacher’s Detailed Report', 'sections' => $sections];
    }

    private static function signature(array $section): string
    {
        return hash('sha256', json_encode([$section['heading'], $section['body'] ?? '', $section['studentVisible'] ?? true,
            $section['tables'] ?? [], $section['images'] ?? []], JSON_THROW_ON_ERROR));
    }

    /** Depth-first display order with outline numbering independent of the editor's array order. */
    public static function tree(array $nodes): array
    {
        $children = [];
        foreach ($nodes as $n) {
            $children[$n['parentId'] ?? ''][] = $n;
        }
        if (count($children[''] ?? []) !== 1) {
            self::invalid('A mind map needs exactly one root concept.');
        }
        $out = [];
        $visit = function ($node, $depth, $number) use (&$visit, &$out, $children) {
            if ($depth > 4) {
                self::invalid('Use at most five levels in a mind map.');
            }
            $out[] = ['heading' => $node['label'], 'body' => $node['detail'] ?? '', 'depth' => $depth, 'number' => $number,
                'id' => $node['id'], 'parent' => $node['parentId']];
            foreach ($children[$node['id']] ?? [] as $i => $child) {
                $visit($child, $depth + 1, $number.'.'.($i + 1));
            }
        };
        $visit($children[''][0], 0, '1');
        if (count($out) !== count($nodes)) {
            self::invalid('Each mind map concept must connect to the root without a cycle.');
        }

        return $out;
    }

    private static function invalid(string $message): never
    {
        throw ValidationException::withMessages(['content' => $message]);
    }
}
