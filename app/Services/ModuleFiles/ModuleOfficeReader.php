<?php

namespace App\Services\ModuleFiles;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/** Reads only visible teaching content from OOXML. Package links are never fetched. */
final class ModuleOfficeReader
{
    private ZipArchive $zip;

    private array $warnings = [];

    private int $imageBytes = 0;

    private int $imageCount = 0;

    public function read(string $path, string $format): array
    {
        $this->zip = new ZipArchive;
        if ($this->zip->open($path, ZipArchive::RDONLY) !== true) {
            $this->fail('This file is encrypted, damaged, or is not a supported Office document.');
        }
        try {
            $this->validateArchive();
            $part = $format === 'docx' ? 'word/document.xml' : 'ppt/presentation.xml';
            $type = $format === 'docx' ? 'wordprocessingml.document' : 'presentationml.presentation';
            $types = $this->xml('[Content_Types].xml');
            $entry = $types->query('//*[local-name()="Override" and @PartName="/'.$part.'"]')->item(0);
            if (! $entry || $entry->getAttribute('ContentType') !== "application/vnd.openxmlformats-officedocument.$type.main+xml") {
                $this->fail('The contents do not match the selected Office file format.');
            }
            [$title, $sections] = $format === 'docx' ? $this->word($part) : $this->powerPoint($part);
            if (! $sections) {
                $sections = [$this->section('Imported material')];
            }
            if (count($sections) > 50) {
                $this->fail('Divide this module into files with up to 50 sections or slides.');
            }
            $manual = ! collect($sections)->contains(fn ($s) => $s['body'] !== '' || $s['tables'] || $s['images']);
            if ($manual) {
                $this->warnings[] = 'No main-body text, table or supported figure could be imported. Add the teaching content manually.';
            }

            return ['title' => mb_substr($title ?: 'Imported module', 0, 200), 'sections' => $sections,
                'warnings' => array_values(array_unique($this->warnings)), 'manualTranscription' => $manual];
        } finally {
            $this->zip->close();
        }
    }

    private function validateArchive(): void
    {
        if ($this->zip->numFiles > 2200) {
            $this->fail('This Office file has too many internal parts. Split or simplify the document.');
        }
        $total = 0;
        $names = [];
        for ($i = 0; $i < $this->zip->numFiles; $i++) {
            $stat = $this->zip->statIndex($i);
            $name = $stat['name'];
            $total += $stat['size'];
            if (isset($names[$name]) || str_contains($name, '\\') || preg_match('~(^/|^[A-Za-z]:|(?:^|/)\.\.(?:/|$)|[\x00-\x1F])~', $name)
                || $total > 80 * 1024 * 1024 || $stat['size'] > 20 * 1024 * 1024 || ($stat['encryption_method'] ?? 0) !== 0) {
                $this->fail('The Office package is encrypted, damaged, or too large to process.');
            }
            $names[$name] = true;
            if (str_ends_with($name, '/')) {
                continue;
            }
            if (preg_match('~(?:vbaProject|vbaData|activeX|/embeddings/|macrosheets|/externalLinks/)~i', $name)) {
                $this->fail('Save a document without macros, active controls or embedded files before uploading.');
            }
            if (preg_match('~/(?:charts|diagrams|notesSlides|comments|drawings|media)/|/(?:comments|footnotes|endnotes|header\d+|footer\d+)\.xml$~i', $name)
                && ! preg_match('~/(?:media)/[^/]+\.(?:png|jpe?g)$~i', $name)) {
                $this->warnings[] = 'Review the original for charts, diagrams, notes, comments or unsupported media. Only visible text, tables and supported raster figures are imported.';
            }
        }
    }

    private function xml(string $name): DOMXPath
    {
        $index = $this->zip->locateName($name);
        if ($index === false || $this->zip->statIndex($index)['size'] > 8 * 1024 * 1024) {
            $this->fail('A required Office document part is missing or exceeds the supported size.');
        }
        $bytes = $this->zip->getFromIndex($index);
        $doc = new DOMDocument;
        if (! is_string($bytes) || $bytes === '' || stripos($bytes, '<!DOCTYPE') !== false
            || ! @$doc->loadXML($bytes, LIBXML_NONET | LIBXML_COMPACT) || $doc->doctype) {
            $this->fail('An Office document part contains malformed or unsupported XML.');
        }

        return new DOMXPath($doc);
    }

    private function relationships(string $part): array
    {
        $rels = dirname($part).'/_rels/'.basename($part).'.rels';
        if ($this->zip->locateName($rels) === false) {
            return [];
        }
        $result = [];
        foreach ($this->xml($rels)->query('//*[local-name()="Relationship"]') as $node) {
            if ($node->getAttribute('TargetMode') === 'External') {
                continue;
            }
            $target = rawurldecode($node->getAttribute('Target'));
            if ($target === '' || preg_match('~[\\\\:\x00-\x1F]~', $target)) {
                continue;
            }
            $parts = str_starts_with($target, '/') ? [] : explode('/', dirname($part));
            foreach (explode('/', $target) as $item) {
                if ($item === '..') {
                    if (! $parts) {
                        continue 2;
                    }
                    array_pop($parts);
                } elseif ($item !== '' && $item !== '.') {
                    $parts[] = $item;
                }
            }
            $result[$node->getAttribute('Id')] = implode('/', $parts);
        }

        return $result;
    }

    private function section(string $heading): array
    {
        return ['heading' => mb_substr($heading, 0, 200), 'body' => '', 'studentVisible' => true, 'tables' => [], 'images' => []];
    }

    private function text(DOMXPath $xml, DOMNode $parent): string
    {
        $paragraphs = $xml->query('descendant-or-self::*[local-name()="p" and not(ancestor::*[local-name()="del" or local-name()="moveFrom"])]', $parent);
        $lines = [];
        foreach ($paragraphs as $p) {
            $line = '';
            foreach ($xml->query('.//*[local-name()="t" or local-name()="br" or local-name()="tab"]', $p) as $node) {
                if ($xml->query('ancestor::*[local-name()="del" or local-name()="moveFrom" or local-name()="txbxContent"] | ancestor::*[local-name()="r"]/*[local-name()="rPr"]/*[local-name()="vanish" or local-name()="webHidden"]', $node)->length) {
                    continue;
                }
                $line .= match ($node->localName) {
                    'tab' => ' ', 'br' => "\n", default => $node->textContent
                };
            }
            $line = trim($line);
            if ($line !== '') {
                $list = $xml->query('./*[local-name()="pPr"]/*[local-name()="numPr" or local-name()="buChar" or local-name()="buAutoNum"]', $p)->length;
                $lines[] = ($list ? '• ' : '').$line;
            }
        }

        return implode("\n", $lines);
    }

    private function table(DOMXPath $xml, DOMElement $table): array
    {
        $rows = [];
        foreach ($xml->query('./*[local-name()="tr"]', $table) as $row) {
            $cells = [];
            foreach ($xml->query('./*[local-name()="tc"]', $row) as $cell) {
                $text = $this->text($xml, $cell);
                if (mb_strlen($text) > 1200) {
                    $this->fail('A table cell exceeds 1,200 characters. Split the cell before uploading.');
                }
                $cells[] = $text;
            }
            if (count($cells) > 12) {
                $this->fail('Split tables wider than 12 columns before uploading.');
            }
            if ($cells) {
                $rows[] = $cells;
            }
        }
        if (count($rows) > 60) {
            $this->fail('Split tables longer than 60 rows before uploading.');
        }

        return ['rows' => $rows];
    }

    private function relationshipsId(DOMElement $element, string $key): string
    {
        foreach ($element->attributes as $attribute) {
            if ($attribute->localName === $key && $attribute->namespaceURI && str_ends_with($attribute->namespaceURI, '/relationships')) {
                return $attribute->value;
            }
        }

        return '';
    }

    private function figures(DOMXPath $xml, DOMNode $parent, array $rels, array &$section): void
    {
        foreach ($xml->query('.//*[local-name()="blip" or local-name()="imagedata"][not(ancestor::*[local-name()="Fallback"]/preceding-sibling::*[local-name()="Choice"]//*[local-name()="blip"])]', $parent) as $node) {
            $file = $rels[$this->relationshipsId($node, $node->localName === 'imagedata' ? 'id' : 'embed')] ?? '';
            if (! preg_match('~^(?:word|ppt)/media/[^/]+\.(?:png|jpe?g)$~i', $file)) {
                $this->warnings[] = 'A linked or unsupported figure needs to be checked against the original.';

                continue;
            }
            if ($this->imageCount >= 20 || count($section['images']) >= 10) {
                $this->fail('Use at most 20 figures per module and 10 per section.');
            }
            $bytes = $this->zip->getFromName($file);
            $info = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
            if (! $info || ! in_array($info['mime'] ?? '', ['image/png', 'image/jpeg'], true) || $info[0] * $info[1] > 8000000) {
                $this->fail('Use a valid PNG or JPEG image of at most 8 megapixels.');
            }
            $image = @imagecreatefromstring($bytes);
            if (! $image) {
                $this->fail('An embedded figure could not be decoded.');
            }
            ob_start();
            if ($info['mime'] === 'image/png') {
                imagesavealpha($image, true);
                imagepng($image, null, 7);
            } else {
                imagejpeg($image, null, 87);
            }
            $clean = ob_get_clean();
            $this->imageBytes += strlen($clean);
            if (strlen($clean) > 2097152 || $this->imageBytes > 6291456) {
                $this->fail('Use smaller figures. A module supports 2 MiB per figure and 6 MiB of figures in total.');
            }
            $this->imageCount++;
            $desc = $xml->query('ancestor::*[local-name()="pic" or local-name()="inline" or local-name()="anchor"][1]//*[local-name()="cNvPr" or local-name()="docPr"][@descr]', $node)->item(0);
            $section['images'][] = ['data' => 'data:'.$info['mime'].';base64,'.base64_encode($clean),
                'caption' => mb_substr(trim($desc?->getAttribute('descr') ?? ''), 0, 500), 'source' => 'Uploaded module'];
        }
    }

    private function word(string $part): array
    {
        $xml = $this->xml($part);
        $rels = $this->relationships($part);
        if ($xml->query('//*[local-name()="oMath" or local-name()="txbxContent" or local-name()="altChunk" or local-name()="sdt"]')->length) {
            $this->warnings[] = 'Check the original for equations, text boxes, grouped controls or other layout-dependent content.';
        }
        $content = $xml->query('//*[local-name()="body"]/*');
        $title = '';
        $sections = [];
        $current = $this->section('Reading');
        foreach ($content as $node) {
            if ($node->localName === 'tbl') {
                $current['tables'][] = $this->table($xml, $node);
            } elseif ($node->localName === 'p') {
                $line = $this->text($xml, $node);
                $style = $xml->evaluate('string(./*[local-name()="pPr"]/*[local-name()="pStyle"]/@*[local-name()="val"])', $node);
                if ($line !== '' && preg_match('/^(?:Title|Heading[1-6])$/i', $style)) {
                    $title = $title ?: $line;
                    if ($current['body'] !== '' || $current['tables'] || $current['images'] || $current['heading'] !== 'Reading') {
                        $sections[] = $current;
                    }
                    $current = $this->section($line);
                } elseif ($line !== '') {
                    $current['body'] .= ($current['body'] !== '' ? "\n\n" : '').$line;
                }
            } elseif (! in_array($node->localName, ['sectPr', 'bookmarkStart', 'bookmarkEnd'], true)) {
                $this->warnings[] = 'Check the original for grouped or unsupported content before confirming this import.';
            }
            $this->figures($xml, $node, $rels, $current);
            if (count($current['tables']) > 10) {
                $this->fail('Use at most 10 tables per section.');
            }
        }
        $sections[] = $current;

        return [$title, $sections];
    }

    private function powerPoint(string $part): array
    {
        $pres = $this->xml($part);
        $rels = $this->relationships($part);
        $sections = [];
        $title = '';
        foreach ($pres->query('//*[local-name()="sldIdLst"]/*[local-name()="sldId"]') as $id) {
            $slide = $rels[$this->relationshipsId($id, 'id')] ?? '';
            if (! preg_match('~^ppt/slides/[^/]+\.xml$~i', $slide)) {
                $this->fail('The presentation contains a missing or unsupported slide.');
            }
            $xml = $this->xml($slide);
            if (in_array($xml->evaluate('string(/*/@show)'), ['0', 'false'], true)) {
                $this->warnings[] = 'Hidden slides were excluded from the editable draft.';

                continue;
            }
            $rel = $this->relationships($slide);
            $section = $this->section('Slide '.(count($sections) + 1));
            foreach ($xml->query('//*[local-name()="spTree"]//*[local-name()="sp" or local-name()="pic" or local-name()="graphicFrame"]') as $shape) {
                $properties = $xml->query('./*/*[local-name()="cNvPr"]', $shape)->item(0);
                $hiddenGroup = $xml->query('ancestor::*[local-name()="grpSp"]/*[local-name()="nvGrpSpPr"]/*[local-name()="cNvPr" and (@hidden="1" or @hidden="true")]', $shape)->length;
                if ($hiddenGroup || in_array($properties?->getAttribute('hidden'), ['1', 'true'], true) || $properties?->getAttribute('name') === 'Module footer') {
                    continue;
                }
                $placeholder = $xml->evaluate('string(.//*[local-name()="ph"]/@type)', $shape);
                if (in_array($placeholder, ['sldNum', 'dt', 'ftr', 'hdr'], true)) {
                    continue;
                }
                if ($shape->localName === 'graphicFrame') {
                    foreach ($xml->query('.//*[local-name()="tbl"]', $shape) as $table) {
                        $section['tables'][] = $this->table($xml, $table);
                    }
                } else {
                    $line = $this->text($xml, $shape);
                    if ($line !== '' && (in_array($placeholder, ['title', 'ctrTitle'], true) || $properties?->getAttribute('name') === 'Module heading')) {
                        $section['heading'] = mb_substr($line, 0, 200);
                        $title = $title ?: $line;
                    } elseif ($line !== '') {
                        $section['body'] .= ($section['body'] !== '' ? "\n\n" : '').$line;
                    }
                }
                $this->figures($xml, $shape, $rel, $section);
            }
            if (count($section['tables']) > 10) {
                $this->fail('Use at most 10 tables per slide.');
            }
            $sections[] = $section;
            if (count($sections) > 50) {
                $this->fail('Split presentations longer than 50 visible slides before uploading.');
            }
        }

        return [$title, $sections];
    }

    private function fail(string $reason): never
    {
        throw ValidationException::withMessages(['file' => $reason]);
    }
}
