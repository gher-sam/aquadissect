<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ModuleFiles\ModuleDocumentFiles;
use App\Services\TeachingModuleAssets;
use App\Services\TeachingModuleContent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TeachingModuleVisualExportTest extends TestCase
{
    use RefreshDatabase;

    private function module(): array
    {
        $image = imagecreatetruecolor(45, 15);
        imagefill($image, 0, 0, imagecolorallocate($image, 21, 88, 105));
        ob_start();
        imagepng($image);
        $png = 'data:image/png;base64,'.base64_encode(ob_get_clean());

        return ['title' => 'Field observations', 'sections' => [
            ['id' => 'src', 'heading' => 'Visible structures', 'body' => 'Observe the fin outline.', 'studentVisible' => true,
                'images' => [['data' => $png, 'caption' => 'Sample diagram', 'source' => 'Course illustration']]],
            ['id' => 'private', 'heading' => 'Private rationale', 'body' => 'Staff planning detail.', 'studentVisible' => false],
        ], 'teacherNotes' => 'Private preparation.', 'teacherVerdict' => 'Fictional feedback.',
            'mindMap' => ['title' => 'Observation concepts', 'studentVisible' => true, 'sourceSectionIds' => ['src'], 'nodes' => [
                ['id' => 'child', 'parentId' => 'root', 'label' => 'Fin outline', 'detail' => 'Identify the edge.'],
                ['id' => 'root', 'parentId' => null, 'label' => 'Observation', 'detail' => 'Name the structure.']]],
            'infographic' => ['title' => 'Staff-only steps', 'studentVisible' => false, 'sourceSectionIds' => ['src', 'private'], 'blocks' => [
                ['heading' => 'Check conditions', 'body' => 'Private staff procedure.', 'caption' => 'Example', 'figure' => ['sectionId' => 'src', 'index' => 0]]]],
            'teacherReport' => ['title' => 'Faculty lesson guide', 'sections' => [['heading' => 'Facilitation notes', 'body' => 'Custom private guidance.']]]];
    }

    public function test_visibility_and_figure_links_follow_their_original_source_after_edits(): void
    {
        $content = new TeachingModuleContent;
        $first = $content->normalize($this->module());
        $view = $content->learner($first);
        $this->assertSame(['src'], $view['mindMap']['sourceSectionIds']);
        $this->assertArrayNotHasKey('infographic', $view);
        $this->assertArrayNotHasKey('teacherReport', $view);
        $relinked = $first;
        $relinked['infographic']['sourceSectionIds'] = ['src'];
        $relinked['infographic']['studentVisible'] = true;
        $saved = $first;
        foreach ([1, 2] as $attempt) {
            $saved = $content->normalize($relinked, $saved);
            $this->assertArrayNotHasKey('infographic', $content->learner($saved));
            $this->assertContains('private', $saved['infographic']['sourceSectionIds']);
        }
        $updated = $first;
        $updated['sections'][0]['body'] = 'Revised observer instructions.';
        $second = $content->normalize($updated, $first);
        $this->assertFalse($second['mindMap']['studentVisible']);
        $updated = $first;
        $updated['sections'][0]['studentVisible'] = false;
        $updated['infographic']['studentVisible'] = true;
        $second = $content->normalize($updated, $first);
        $this->assertArrayNotHasKey('infographic', $content->learner($second));
        $this->assertArrayNotHasKey('mindMap', $content->learner($second));
        $updated = $first;
        $updated['sections'][0]['images'] = [];
        $second = $content->normalize($updated, $first);
        $this->assertNull($second['infographic']['blocks'][0]['figure']);
        $updated['sections'] = [$updated['sections'][1]];
        $this->assertArrayNotHasKey('mindMap', $content->learner($content->normalize($updated, $first)));
        $legacy = ['sections' => [['heading' => 'First', 'body' => 'Text', 'studentVisible' => true]]];
        $this->assertSame('section-1', $content->authoring($legacy)['sections'][0]['id']);
    }

    public function test_map_validation_rejects_disconnected_cycles_and_unknown_sources(): void
    {
        foreach (['cycle', 'source', 'figure'] as $case) {
            $bad = $this->module();
            if ($case === 'cycle') {
                $bad['mindMap']['nodes'][0]['parentId'] = 'child';
            }
            if ($case === 'source') {
                $bad['mindMap']['sourceSectionIds'] = ['missing'];
            }
            if ($case === 'figure') {
                $bad['infographic']['blocks'][0]['figure']['index'] = 9;
            }
            try {
                (new TeachingModuleContent)->normalize($bad);
                $this->fail("Invalid $case accepted");
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('content', $error->errors());
            }
        }
    }

    public function test_content_projections_generate_png_pdf_word_and_native_deck_material(): void
    {
        $model = new TeachingModuleContent;
        $content = $model->normalize($this->module());
        $teacher = $content + ['edition' => 'teacher', 'version' => '2', 'status' => 'draft'];
        $student = $model->learner($content) + ['edition' => 'student', 'version' => '2', 'status' => 'draft'];
        $files = new ModuleDocumentFiles;
        foreach (['mind-map', 'infographic'] as $type) {
            $png = $files->visual($teacher, $type, 'png')->getContent();
            $this->assertSame('image/png', getimagesizefromstring($png)['mime']);
            $this->assertStringContainsString('iTXtDescription', $png);
            $this->assertStringContainsString($type === 'mind-map' ? 'Identify the edge.' : 'Course illustration', $png);
            $pdf = $this->readExport($files, $files->visual($teacher, $type, 'pdf'), 'pdf');
            $this->assertStringContainsString('Text alternative', $pdf);
            $this->assertStringContainsString($type === 'mind-map' ? 'Identify the edge.' : 'Course illustration', $pdf);
        }
        foreach (['docx', 'pdf'] as $format) {
            $text = $this->readExport($files, $files->teacherReport($teacher, $format), $format);
            $this->assertStringContainsString('Custom private guidance.', $text);
            foreach ([$teacher, $student] as $edition) {
                $text = $this->readExport($files, $files->download($edition, $format), $format);
                $this->assertStringContainsString('Identify the edge.', $text);
                if ($edition['edition'] === 'teacher') {
                    $this->assertStringContainsString('Private staff procedure.', $text);
                } else {
                    $this->assertStringNotContainsString('Private staff procedure.', $text);
                }
            }
        }
        $deck = $files->download($student, 'pptx')->getData(true);
        $this->assertTrue(collect($deck['blocks'])->contains(fn ($b) => $b['heading'] === 'Observation concepts' && count($b['images']) > 0));
        $this->assertStringNotContainsString('Staff-only steps', json_encode($deck));
        $guide = TeachingModuleAssets::guide($teacher);
        $this->assertCount(8, $guide['sections']);
        $this->assertStringContainsString('Course illustration', json_encode($guide));
    }

    private function readExport(ModuleDocumentFiles $files, $response, string $format): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ad-render-');
        try {
            ob_start();
            $response->sendContent();
            file_put_contents($path, ob_get_clean());
            $parsed = $files->inspect(new UploadedFile($path, 'review.'.$format, null, null, true));

            return implode("\n", array_map(fn ($s) => $s['heading']."\n".$s['body'], $parsed['sections']));
        } finally {
            unlink($path);
        }
    }

    public function test_download_routes_separate_review_from_private_export_access(): void
    {
        $author = User::factory()->create(['role' => 'instructor']);
        $other = User::factory()->create(['role' => 'instructor']);
        $student = User::factory()->create(['role' => 'student']);
        $v = $this->actingAs($author)->postJson('/api/teaching-modules', ['content' => $this->module()])->assertCreated()->json('module');
        $url = '/api/teaching-modules/'.$v['id'];
        $this->get($url.'/visuals/mind-map/png')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get($url.'/visuals/infographic/png?edition=student')->assertNotFound();
        $this->get($url.'/visuals/infographic/png?edition=teacher')->assertOk();
        $this->get($url.'/teacher-report/docx')->assertOk();
        $this->actingAs($other)->get($url.'/visuals/mind-map/png')->assertForbidden();
        $this->actingAs($author)->postJson($url.'/submit', ['revision' => 1])->assertOk();
        $this->actingAs($other)->getJson($url)->assertJsonPath('module.content.teacherReport.title', 'Faculty lesson guide');
        $this->get($url.'/teacher-report/pdf')->assertForbidden();
        $this->get($url.'/visuals/infographic/png?edition=teacher')->assertForbidden();
        $this->actingAs($student)->get($url.'/visuals/mind-map/png')->assertForbidden();
        $this->get($url.'/teacher-report/pdf')->assertForbidden();
    }
}
