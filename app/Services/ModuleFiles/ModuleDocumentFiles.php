<?php

namespace App\Services\ModuleFiles;

use App\Services\DiagramRenderer;
use App\Services\TeachingModuleAssets;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class ModuleDocumentFiles
{
    public function inspect(UploadedFile $file): array
    {
        $format = strtolower($file->getClientOriginalExtension());
        if (! in_array($format, ['docx', 'pdf', 'pptx'], true) || ! $file->isValid() || ! $file->getSize() || $file->getSize() > 20 * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => 'Choose a Word (.docx), PDF or PowerPoint (.pptx) file of up to 20 MiB.']);
        }
        $path = $file->getRealPath();
        $result = $format === 'pdf' ? $this->readPdf($path) : (new ModuleOfficeReader)->read($path, $format);
        $teacherEdition = false;
        foreach ($result['sections'] as $section) {
            if (mb_strlen($section['body']) > 20000) {
                throw ValidationException::withMessages(['file' => 'A section exceeds 20,000 characters. Add headings or split the material before importing.']);
            }
            $teacherEdition = $teacherEdition || str_contains($section['body'], 'AquaDissect teacher edition');
        }
        $private = false;
        foreach ($result['sections'] as &$section) {
            $privateHeading = '/^(?:teacher notes|teacher verdict|instructor notes|answer key|AI assistance)\s*$/imu';
            if ($teacherEdition || preg_match($privateHeading, $section['heading']) || preg_match($privateHeading, $section['body'])) {
                $section['studentVisible'] = false;
                $private = true;
            }
        }
        unset($section);
        if ($private) {
            $result['warnings'][] = 'Teacher-edition material or sections marked as private were set to instructor-only. Check each section before sharing it with students.';
        }

        return ['format' => $format] + $result;
    }

    private function readPdf(string $path): array
    {
        if (! str_starts_with(file_get_contents($path, false, null, 0, 8), '%PDF-')) {
            throw ValidationException::withMessages(['file' => 'The uploaded contents do not match a PDF.']);
        }
        $config = new Config;
        $config->setRetainImageContent(false);
        $config->setDecodeMemoryLimit(8 * 1024 * 1024);
        $config->setMaxNestingDepth(40);
        try {
            $pdf = (new Parser([], $config))->parseFile($path);
            $pages = $pdf->getPages();
            if (! $pages || count($pages) > 50) {
                throw ValidationException::withMessages(['file' => 'Upload a PDF with 1–50 pages. Split longer modules before importing.']);
            }
            $sections = [];
            $title = '';
            $empty = [];
            foreach (array_values($pages) as $index => $page) {
                $body = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $page->getText()) ?? '');
                if ($body === '') {
                    $empty[] = $index + 1;
                } elseif ($title === '') {
                    foreach (preg_split('/\R/u', $body) as $line) {
                        $line = trim($line);
                        if ($line !== '' && $line !== 'AquaDissect / Learning module') {
                            $title = mb_substr($line, 0, 200);
                            break;
                        }
                    }
                }
                $sections[] = ['heading' => 'Page '.($index + 1), 'body' => $body, 'studentVisible' => true, 'tables' => [], 'images' => []];
            }
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => 'This PDF could not be read. Use a valid, unencrypted PDF or upload a Word or PowerPoint copy.']);
        }
        $warnings = ['PDF import extracts selectable text in page order. Review its reading order and add any figures, tables or layout-dependent material from the source.'];
        if ($empty) {
            $warnings[] = 'No selectable text on page(s) '.implode(', ', $empty).'. Transcribe these pages before using their contents.';
        }

        return ['title' => $title ?: 'Imported PDF module', 'sections' => $sections, 'warnings' => $warnings, 'manualTranscription' => (bool) $empty];
    }

    /** The controller supplies its authorized teacher or learner edition. */
    public function download(array $canonical, string $format): Response
    {
        abort_unless(in_array($format, ['docx', 'pdf', 'pptx'], true), 404);
        $document = $this->projection($canonical);

        return $this->deliver($document, $format);
    }

    public function visual(array $module, string $type, string $format): Response
    {
        abort_unless(in_array($format, ['png', 'pdf'], true), 404);
        $diagram = ModuleVisualDocument::diagram($module, $type);
        if ($format === 'png') {
            $filename = (Str::limit(Str::slug($diagram['title']), 70, '') ?: $type).'-'.($module['edition'] ?? 'student').'.png';

            return response((new DiagramRenderer)->png($diagram), 200, ['Content-Type' => 'image/png',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        }

        return $this->deliver(['title' => $diagram['title'], 'version' => (string) ($module['version'] ?? ''), 'status' => $module['status'] ?? '',
            'edition' => $module['edition'] ?? 'student', 'category' => $type === 'mind-map' ? 'Mind map' : 'Infographic',
            'blocks' => ModuleVisualDocument::blocks($diagram, true)], $format);
    }

    public function teacherReport(array $module, string $format): Response
    {
        abort_unless(($module['edition'] ?? '') === 'teacher' && in_array($format, ['docx', 'pdf'], true), 403);
        $report = $module['teacherReport'] ?? TeachingModuleAssets::guide($module);
        $blocks = [['heading' => 'Module', 'body' => $module['title']]];
        foreach ($report['sections'] as $section) {
            $blocks[] = ['heading' => $section['heading'], 'body' => $section['body'] ?? ''];
        }

        return $this->deliver(['title' => $report['title'], 'version' => (string) ($module['version'] ?? ''), 'status' => $module['status'] ?? '',
            'edition' => 'teacher', 'blocks' => $blocks, 'category' => 'Teacher’s Detailed Report'], $format);
    }

    private function deliver(array $document, string $format): Response
    {
        $slug = Str::limit(Str::slug($document['title']), 80, '') ?: 'learning-module';
        $edition = $document['edition'];
        $filename = $slug.($document['version'] !== '' ? '-'.Str::slug($document['version']) : '').($edition !== '' ? '-'.$edition : '').'.'.$format;
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        if ($format === 'pptx') {
            return response()->json(['filename' => $filename] + $document, 200, $headers);
        }
        $directory = storage_path('app/private/module-exports/'.Str::uuid());
        File::ensureDirectoryExists($directory, 0700);
        $path = $directory.'/module.'.$format;
        try {
            if ($format === 'pdf') {
                $this->writePdf($document, $path);
            } else {
                $this->writeWord($document, $path);
            }
        } catch (Throwable $error) {
            File::deleteDirectory($directory);
            throw $error;
        }

        return response()->streamDownload(function () use ($directory, $path) {
            try {
                readfile($path);
            } finally {
                File::deleteDirectory($directory);
            }
        }, $filename, $headers + ['Content-Type' => $format === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']);
    }

    private function projection(array $module): array
    {
        $blocks = [];
        $list = fn (array $values) => implode("\n", array_map(fn ($value) => '• '.$value, $values));
        if ($module['objectives'] ?? []) {
            $blocks[] = ['heading' => 'Learning objectives', 'body' => $list($module['objectives'])];
        }
        foreach ($module['sections'] ?? [] as $section) {
            $figures = [];
            foreach ($section['images'] ?? [] as $image) {
                $url = $image['data'] ?? '';
                if (! preg_match('~^data:image/(png|jpeg);base64,([a-zA-Z0-9+/=]+)$~D', $url, $match)) {
                    throw ValidationException::withMessages(['images' => 'The saved figure could not be decoded for export.']);
                }
                $bytes = base64_decode($match[2], true);
                $size = $bytes === false ? false : @getimagesizefromstring($bytes);
                if (! $size || $size['mime'] !== 'image/'.$match[1]) {
                    throw ValidationException::withMessages(['images' => 'The saved figure does not match its declared image format.']);
                }
                $figures[] = ['dataUrl' => $url, 'width' => $size[0], 'height' => $size[1], 'caption' => $image['caption'] ?? '', 'source' => $image['source'] ?? ''];
            }
            $blocks[] = ['heading' => $section['heading'], 'body' => $section['body'] ?? '', 'tables' => $section['tables'] ?? [], 'images' => $figures];
        }
        foreach (TeachingModuleAssets::TYPES as $type => $key) {
            if (empty($module[$key])) {
                continue;
            }
            if (($module['edition'] ?? 'student') !== 'teacher' &&
                (empty($module[$key]['studentVisible']) || ! TeachingModuleAssets::publicSources($module[$key], array_column(TeachingModuleAssets::identify($module['sections'] ?? []), null, 'id')))) {
                continue;
            }
            array_push($blocks, ...ModuleVisualDocument::blocks(ModuleVisualDocument::diagram($module, $type)));
        }
        if ($module['activities'] ?? []) {
            $blocks[] = ['heading' => 'Learning activities', 'body' => $list($module['activities'])];
        }
        if ($scenario = $module['simulation'] ?? null) {
            $nodes = array_column($scenario['nodes'], 'prompt', 'id');
            $blocks[] = ['heading' => $scenario['title'], 'body' => 'Practice simulation'];
            foreach ($scenario['nodes'] as $i => $node) {
                $text = [$node['prompt']];
                foreach ($node['choices'] as $choice) {
                    $target = array_search($choice['next'] ?? null, array_keys($nodes), true);
                    $text[] = $choice['label']."\n".$choice['feedback']."\n".($target === false ? 'End of this path.' : 'Continue to scenario step '.($target + 1).'.');
                }
                $blocks[] = ['heading' => 'Scenario step '.($i + 1), 'body' => implode("\n\n", $text)];
            }
        }
        if ($module['references'] ?? []) {
            $blocks[] = ['heading' => 'References', 'body' => implode("\n", $module['references'])];
        }
        foreach (['teacherNotes' => 'Teacher notes', 'teacherVerdict' => 'Teacher verdict'] as $key => $heading) {
            if (trim($module[$key] ?? '') !== '') {
                $blocks[] = ['heading' => $heading, 'body' => $module[$key]];
            }
        }
        if ($module['aiAssisted'] ?? []) {
            $blocks[] = ['heading' => 'AI assistance', 'body' => 'AI assisted the teacher with '.implode(', ', $module['aiAssisted']).'.'];
        }
        $edition = in_array($module['edition'] ?? '', ['teacher', 'student'], true) ? $module['edition'] : '';

        return ['title' => $module['title'], 'version' => (string) ($module['version'] ?? ''), 'status' => (string) ($module['status'] ?? ''), 'edition' => $edition, 'blocks' => $blocks];
    }

    private function writePdf(array $document, string $path): void
    {
        // Dompdf paginates between table rows. Split tall cells into continuation rows first.
        foreach ($document['blocks'] as &$block) {
            foreach ($block['tables'] ?? [] as $index => $table) {
                $block['tables'][$index]['rows'] = $this->pdfRows($table['rows']);
            }
        }
        unset($block);
        $options = new Options(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false, 'defaultFont' => 'DejaVu Sans',
            'tempDir' => dirname($path), 'fontCache' => dirname($path)]);
        $pdf = new Dompdf($options);
        $pdf->setPaper('A4');
        $pdf->loadHtml(view('modules.document-export', $document)->render(), 'UTF-8');
        $pdf->render();
        $pdf->addInfo('Title', $document['title']);
        $pdf->addInfo('Author', 'AquaDissect');
        $pdf->getCanvas()->page_text(490, 802, '{PAGE_NUM} / {PAGE_COUNT}', $pdf->getFontMetrics()->getFont('DejaVu Sans'), 9, [.25, .31, .37]);
        file_put_contents($path, $pdf->output());
    }

    private function pdfRows(array $rows): array
    {
        if (! $rows) {
            return [];
        }
        $columns = max(1, ...array_map('count', $rows));
        $width = max(3, (int) floor(76 / $columns) - 1);
        $result = [];
        foreach ($rows as $row) {
            $chunks = [];
            foreach (array_pad($row, $columns, '') as $cell) {
                $lines = [];
                foreach (preg_split('/\R/u', $cell) as $line) {
                    while (mb_strlen($line) > $width) {
                        $space = mb_strrpos(mb_substr($line, 0, $width + 1), ' ');
                        $end = $space ?: $width;
                        $lines[] = mb_substr($line, 0, $end);
                        $line = ltrim(mb_substr($line, $end), ' ');
                    }
                    $lines[] = $line;
                }
                $chunks[] = array_map(fn ($lines) => implode("\n", $lines), array_chunk($lines, 18));
            }
            for ($part = 0, $count = max(array_map('count', $chunks)); $part < $count; $part++) {
                $result[] = array_map(fn ($cell) => $cell[$part] ?? '', $chunks);
            }
        }

        return $result;
    }

    private function writeWord(array $document, string $path): void
    {
        $escaped = Settings::isOutputEscapingEnabled();
        Settings::setOutputEscapingEnabled(true);
        try {
            $word = new PhpWord;
            $word->getDocInfo()->setCreator('AquaDissect')->setLastModifiedBy('AquaDissect')->setTitle($document['title']);
            $word->setDefaultFontName('Calibri');
            $word->setDefaultFontSize(12);
            $word->addTitleStyle(1, ['size' => 24, 'color' => '18384A', 'bold' => true], ['spaceAfter' => 160, 'keepNext' => true]);
            $word->addTitleStyle(2, ['size' => 16, 'color' => '145A70', 'bold' => true], ['spaceBefore' => 170, 'spaceAfter' => 80, 'keepNext' => true]);
            $page = $word->addSection(['paperSize' => 'A4', 'marginLeft' => 1100, 'marginRight' => 1100, 'marginTop' => 1000, 'marginBottom' => 1000]);
            $page->addHeader()->addText('AquaDissect    /    '.($document['category'] ?? 'Learning module'), ['size' => 10, 'color' => '455968']);
            $page->addFooter()->addPreserveText('{PAGE} / {NUMPAGES}', ['size' => 10], ['alignment' => 'right']);
            $page->addTitle($document['title'], 1);
            $page->addText(trim(implode('   ', array_filter([$document['edition'] !== '' ? 'AquaDissect '.$document['edition'].' edition' : '',
                $document['version'] !== '' ? 'Version '.$document['version'] : '', ucfirst($document['status'])]))), ['size' => 10]);
            foreach ($document['blocks'] as $block) {
                $page->addTitle($block['heading'], 2);
                foreach (preg_split('/\R/u', $block['body'], -1, PREG_SPLIT_NO_EMPTY) as $line) {
                    $page->addText($line, null, ['spaceAfter' => 70]);
                }
                foreach ($block['tables'] ?? [] as $table) {
                    if (! $table['rows']) {
                        continue;
                    }
                    $columns = max(array_map('count', $table['rows']));
                    $native = $page->addTable(['borderSize' => 4, 'borderColor' => '96AAB5', 'cellMargin' => 65]);
                    foreach ($table['rows'] as $i => $row) {
                        $native->addRow(null, ['tblHeader' => $i === 0]);
                        foreach (array_pad($row, $columns, '') as $value) {
                            $cell = $native->addCell((int) (9400 / max(1, $columns)), $i === 0 ? ['bgColor' => 'E8F2F4'] : []);
                            foreach (preg_split('/\R/u', $value) as $line) {
                                $cell->addText($line, ['size' => 10, 'bold' => $i === 0]);
                            }
                        }
                    }
                }
                foreach ($block['images'] ?? [] as $figure) {
                    $ratio = min(1, 520 / $figure['width'], 540 / $figure['height']);
                    $page->addImage(base64_decode(explode(',', $figure['dataUrl'], 2)[1]), ['width' => $figure['width'] * $ratio, 'height' => $figure['height'] * $ratio]);
                    foreach ([$figure['caption'], $figure['source'] !== '' ? 'Source: '.$figure['source'] : ''] as $text) {
                        if ($text !== '') {
                            $page->addText($text, ['italic' => true, 'size' => 10]);
                        }
                    }
                }
            }
            IOFactory::createWriter($word, 'Word2007')->save($path);
        } finally {
            Settings::setOutputEscapingEnabled($escaped);
        }
    }
}
