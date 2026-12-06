<?php

namespace Tests\Feature;

use App\Services\ModuleFiles\ModuleDocumentFiles;
use Dompdf\Dompdf;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;
use ZipArchive;

class TeachingModuleFilesTest extends TestCase
{
    private string $directory;

    private ModuleDocumentFiles $files;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/module-test-'.Str::uuid();
        File::makeDirectory($this->directory);
        $this->files = new ModuleDocumentFiles;
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    private function stream(StreamedResponse $response): string
    {
        ob_start();
        try {
            $response->sendContent();

            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function inspect(string $bytes, string $format): array
    {
        $path = $this->directory.'/'.Str::uuid().'.'.$format;
        file_put_contents($path, $bytes);

        return $this->files->inspect(new UploadedFile($path, 'private-filename.'.$format, null, null, true));
    }

    private function pngUrl(): string
    {
        $image = imagecreatetruecolor(80, 40);
        imagefill($image, 0, 0, imagecolorallocate($image, 25, 90, 107));
        ob_start();
        imagepng($image);

        return 'data:image/png;base64,'.base64_encode(ob_get_clean());
    }

    /** A native slide package with slides in logical order, separate hidden notes and a hidden slide. */
    private function presentation(bool $teacher = false): string
    {
        $path = $this->directory.'/source.pptx';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addEmptyDir('ppt/embeddings');
        $ns = 'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
        $relationships = 'http://schemas.openxmlformats.org/package/2006/relationships';
        $types = '<Override PartName="/ppt/presentation.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml"/>';
        $refs = $ids = '';
        foreach ([2, 1, 3] as $i) {
            $types .= '<Override PartName="/ppt/slides/slide'.$i.'.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slide+xml"/>';
            $ids .= '<p:sldId id="'.(255 + $i).'" r:id="rId'.$i.'"/>';
            $refs .= '<Relationship Id="rId'.$i.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide" Target="slides/slide'.$i.'.xml"/>';
            $shape = fn ($text, $title) => '<p:sp><p:nvSpPr><p:cNvPr id="1" name="Text"/><p:nvPr>'.($title ? '<p:ph type="title"/>' : '').'</p:nvPr></p:nvSpPr><p:txBody><a:p><a:r><a:t>'.$text.'</a:t></a:r></a:p></p:txBody></p:sp>';
            $zip->addFromString('ppt/slides/slide'.$i.'.xml', '<p:sld '.$ns.($i === 3 ? ' show="0"' : '').'><p:cSld><p:spTree>'.
                $shape('Slide title '.$i, true).$shape($i === 3 ? 'private hidden slide' : 'Observe the operculum '.$i, false).
                ($teacher && $i === 2 ? $shape('AquaDissect teacher edition   Version 1   approved', false) : '').'</p:spTree></p:cSld></p:sld>');
        }
        $zip->addFromString('ppt/notesSlides/notesSlide2.xml', '<notes>private presenter annotation</notes>');
        $zip->addFromString('docProps/core.xml', '<properties>private author metadata</properties>');
        $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'.$types.'</Types>');
        $zip->addFromString('ppt/presentation.xml', '<p:presentation '.$ns.'><p:sldIdLst>'.$ids.'</p:sldIdLst></p:presentation>');
        $zip->addFromString('ppt/_rels/presentation.xml.rels', '<Relationships xmlns="'.$relationships.'">'.$refs.'</Relationships>');
        $zip->close();

        return file_get_contents($path);
    }

    public function test_import_each_format_edit_once_and_export_each_format(): void
    {
        $source = ['title' => 'Fish anatomy', 'sections' => [['heading' => 'Gills', 'body' => 'Observe the operculum & record its position.',
            'tables' => [['rows' => [['Structure', 'Observation'], ['Operculum', 'Bony cover']]]],
            'images' => [['data' => $this->pngUrl(), 'caption' => 'Study figure', 'source' => 'Course illustration']]]]];
        $inputs = ['docx' => $this->stream($this->files->download($source, 'docx')),
            'pdf' => $this->stream($this->files->download($source, 'pdf')), 'pptx' => $this->presentation()];
        foreach ($inputs as $format => $bytes) {
            $draft = $this->inspect($bytes, $format);
            $this->assertSame($format, $draft['format']);
            $this->assertFalse($draft['manualTranscription']);
            $this->assertStringContainsString('Observe the operculum', implode(' ', array_column($draft['sections'], 'body')));
            if ($format === 'docx') {
                $section = collect($draft['sections'])->firstWhere('heading', 'Gills');
                $this->assertSame('Bony cover', $section['tables'][0]['rows'][1][1]);
                $this->assertStringStartsWith('data:image/png;base64,', $section['images'][0]['data']);
            } elseif ($format === 'pptx') {
                $this->assertSame(['Slide title 2', 'Slide title 1'], array_column($draft['sections'], 'heading'));
                $this->assertStringNotContainsString('private', json_encode($draft));
                $this->assertStringContainsString('Hidden slides', implode(' ', $draft['warnings']));
            }
            $draft['sections'][0]['body'] .= "\nReviewed edit for class.";
            foreach (['docx', 'pdf', 'pptx'] as $output) {
                $response = $this->files->download($draft, $output);
                if ($output === 'pptx') {
                    $deck = $response->getData(true);
                    $this->assertStringEndsWith('.pptx', $deck['filename']);
                    $text = implode(' ', array_column($deck['blocks'], 'body'));
                } else {
                    $download = $this->stream($response);
                    $this->assertStringStartsWith($output === 'pdf' ? '%PDF-' : 'PK', $download);
                    $reread = $this->inspect($download, $output);
                    $text = implode(' ', array_column($reread['sections'], 'body'));
                }
                $this->assertStringContainsString('Reviewed edit for class.', $text, "$format to $output");
            }
        }
    }

    public function test_pdf_pages_without_text_remain_in_place_for_manual_transcription(): void
    {
        $pdf = new Dompdf;
        $pdf->loadHtml('<h1>Gill cover</h1><div style="page-break-before:always"><img src="'.$this->pngUrl().'"></div>');
        $pdf->render();
        $mixed = $this->inspect($pdf->output(), 'pdf');
        $this->assertTrue($mixed['manualTranscription']);
        $this->assertSame(['Page 1', 'Page 2'], array_column($mixed['sections'], 'heading'));
        $this->assertSame('', $mixed['sections'][1]['body']);
        $this->assertStringContainsString('page(s) 2', implode(' ', $mixed['warnings']));
        $pdf = new Dompdf;
        $pdf->loadHtml('<img src="'.$this->pngUrl().'">');
        $pdf->render();
        $scan = $this->inspect($pdf->output(), 'pdf');
        $this->assertTrue($scan['manualTranscription']);
        $this->assertSame('', $scan['sections'][0]['body']);
    }

    public function test_imported_teacher_editions_require_explicit_learner_visibility(): void
    {
        $source = ['title' => 'Fish anatomy', 'edition' => 'teacher', 'teacherVerdict' => 'Private draft verdict.',
            'sections' => [['heading' => 'External anatomy', 'body' => 'Observe the operculum.']]];
        foreach (['docx', 'pdf', 'pptx'] as $format) {
            $bytes = $format === 'pptx' ? $this->presentation(true) : $this->stream($this->files->download($source, $format));
            $preview = $this->inspect($bytes, $format);
            $this->assertNotEmpty($preview['sections']);
            $this->assertNotContains(true, array_column($preview['sections'], 'studentVisible'), $format);
            $this->assertStringContainsString('instructor-only', implode(' ', $preview['warnings']));
        }
        $source['edition'] = 'student';
        unset($source['teacherVerdict']);
        $preview = $this->inspect($this->stream($this->files->download($source, 'docx')), 'docx');
        $this->assertNotContains(false, array_column($preview['sections'], 'studentVisible'));
    }

    public function test_mislabeled_or_damaged_inputs_are_rejected(): void
    {
        foreach ([['not a PDF', 'pdf'], ['broken Office file', 'docx'], [$this->presentation(), 'docx']] as [$bytes, $format]) {
            try {
                $this->inspect($bytes, $format);
                $this->fail('Expected a format validation error.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('file', $error->errors());
            }
        }
    }

    public function test_long_material_and_tall_table_cells_continue_across_pdf_pages(): void
    {
        $records = array_map(fn ($n) => 'Field observation '.$n.' was recorded.', range(1, 90));
        $long = implode("\n", array_merge(['Cell start'], array_fill(0, 68, 'Line'), ['Cell finish']));
        $module = ['title' => 'Observation record', 'sections' => [['heading' => 'Practice', 'body' => implode("\n", $records),
            'tables' => [['rows' => [['Structure', 'Record'], ['Gill cover', $long]]]]]]];
        $pdf = $this->inspect($this->stream($this->files->download($module, 'pdf')), 'pdf');
        $this->assertGreaterThan(2, count($pdf['sections']));
        $text = implode(' ', array_column($pdf['sections'], 'body'));
        foreach (['Field observation 1 was recorded.', 'Field observation 90 was recorded.', 'Cell start', 'Cell finish'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
    }
}
