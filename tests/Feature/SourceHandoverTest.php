<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\SourceRelease;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class SourceHandoverTest extends TestCase
{
    use RefreshDatabase;
    private SourceRelease $release;
    private const REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    protected function setUp(): void
    {
        parent::setUp();
        $this->release = new class extends SourceRelease {
            public function directory(): string { return storage_path('framework/testing/source-handover'); }
        };
        $this->app->instance(SourceRelease::class,$this->release);
        $dir=$this->release->directory(); if(!is_dir($dir)) mkdir($dir,0750,true);
        $revision=str_repeat('a',40); $zip=new ZipArchive;
        $zip->open($dir.'/'.$revision.'.zip',ZipArchive::CREATE|ZipArchive::OVERWRITE);
        $zip->addFromString('app/Example.php','<?php echo "<script>test</script>";');
        $zip->addFromString('public/species/sample.png',"\0binary");
        $definition = ['title'=>'System components','summary'=>'How a sample release works.','kind'=>'components',
            'items'=>[['heading'=>'Accounts','body'=>'Account roles govern access.','files'=>['app/Example.php','app/Absent.php','storage/private.log']]]];
        $catalog = ['system'=>$definition,'module-workflow'=>array_replace($definition,['kind'=>'sequence','title'=>'Module lifecycle'])];
        $zip->addFromString('resources/handover/components.json',json_encode($catalog,JSON_THROW_ON_ERROR));
        $zip->close();
        $files=[['path'=>'app/Example.php','bytes'=>35],['path'=>'public/species/sample.png','bytes'=>7],['path'=>'resources/handover/components.json','bytes'=>strlen(json_encode($catalog))]];
        $zip->open($dir.'/'.$revision.'.zip',ZipArchive::RDONLY);
        $diagrams = $this->release->diagrams($zip, $files);
        $zip->close();
        file_put_contents($dir.'/current.json',json_encode(['revision'=>$revision,'sha256'=>hash_file('sha256',$dir.'/'.$revision.'.zip'),'bytes'=>filesize($dir.'/'.$revision.'.zip'),'files'=>$files,'diagrams'=>$diagrams]));
    }
    protected function tearDown(): void
    {
        foreach(glob($this->release->directory().'/*') as $file) if(is_file($file)) unlink($file);
        parent::tearDown();
    }
    public function test_only_active_admins_can_access_all_source_endpoints(): void
    {
        $this->get('/source-handover')->assertRedirect('/login');
        $paths=['/api/admin/source-handover','/api/admin/source-handover/preview?path=app/Example.php','/api/admin/source-handover/file?path=app/Example.php','/api/admin/source-handover/download','/api/admin/source-handover/diagram/system/png?revision='.self::REVISION];
        foreach($paths as $path) $this->getJson($path)->assertUnauthorized();
        foreach(['student','instructor','program_head'] as $role) {
            $this->actingAs(User::factory()->create(['role'=>$role,'status'=>'active']));
            $this->get('/source-handover')->assertForbidden();
            foreach($paths as $path) $this->getJson($path)->assertForbidden();
        }
        $this->actingAs(User::factory()->create(['role'=>'admin','status'=>'pending']));
        foreach($paths as $path) $this->getJson($path)->assertForbidden();
    }
    public function test_admin_downloads_and_previews_share_a_private_allowlist(): void
    {
        $user=User::factory()->create(['role'=>'admin','status'=>'active']); $this->actingAs($user);
        $this->get('/source-handover')->assertOk();
        $this->getJson('/api/admin/source-handover')->assertOk()->assertJsonCount(3,'files')->assertJsonPath('diagrams.system.items.0.files',['app/Example.php']);
        $this->getJson('/api/admin/source-handover/preview?revision='.self::REVISION.'&path=app/Example.php')->assertOk()->assertJsonPath('content','<?php echo "<script>test</script>";');
        foreach(['../.env','.env','storage/logs/laravel.log','app/Missing.php','/etc/passwd','app/../config/app.php'] as $path) {
            $this->getJson('/api/admin/source-handover/preview?revision='.self::REVISION.'&path='.urlencode($path))->assertNotFound();
            $this->getJson('/api/admin/source-handover/file?revision='.self::REVISION.'&path='.urlencode($path))->assertNotFound();
        }
        $this->getJson('/api/admin/source-handover/preview?revision='.self::REVISION.'&path=public/species/sample.png')->assertUnprocessable();
        $file=$this->get('/api/admin/source-handover/file?revision='.self::REVISION.'&path=app/Example.php')->assertOk();
        $this->assertStringContainsString('no-store',$file->headers->get('Cache-Control'));
        $this->get('/api/admin/source-handover/download?revision='.self::REVISION)->assertOk()->assertDownload('AquaDissect-source-aaaaaaaaaaaa.zip');
        $lines=file($this->release->directory().'/downloads.jsonl'); $this->assertCount(2,$lines);
        $this->assertSame($user->id,json_decode($lines[0],true)['user_id']);
        $this->assertStringNotContainsString($user->email,implode('',$lines));
    }
    public function test_allowlist_and_corruption_fail_closed(): void
    {
        foreach(['.env','.git/config','bootstrap/cache/config.php','database/database.sqlite','public/deploy-hook.php','resources/views/.secret.php','deliverables/report.docx','app/link/../../.env','scripts/deployment/deploy.sh'] as $path) $this->assertFalse(SourceRelease::allowed($path),$path);
        $this->assertTrue(SourceRelease::allowed('app/Models/User.php'));
        $this->actingAs(User::factory()->create(['role'=>'admin','status'=>'active']));
        file_put_contents($this->release->directory().'/'.str_repeat('a',40).'.zip','corrupt');
        $this->get('/api/admin/source-handover/download?revision='.self::REVISION)->assertStatus(503);
        unlink($this->release->directory().'/current.json');
        $this->getJson('/api/admin/source-handover')->assertStatus(503);
    }

    public function test_revision_is_required_and_a_new_release_cannot_mix_with_an_open_map(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'admin','status'=>'active']));
        foreach (['preview','file','download','diagram/system/pdf','diagram/module-workflow/png'] as $action) {
            $endpoint = '/api/admin/source-handover/'.$action.'?path=app/Example.php';
            $this->getJson($endpoint)->assertJsonValidationErrors('revision');
            $this->getJson($endpoint.'&revision='.str_repeat('b',40))->assertConflict();
        }
        $this->assertFileDoesNotExist($this->release->directory().'/downloads.jsonl');
    }

    public function test_both_diagrams_export_as_real_png_and_searchable_pdf(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'admin','status'=>'active']));
        foreach (['system','module-workflow'] as $id) {
            $path = '/api/admin/source-handover/diagram/'.$id;
            $image = $this->get($path.'/png?revision='.self::REVISION)->assertOk()->assertHeader('Content-Type','image/png');
            $this->assertSame('image/png',getimagesizefromstring($image->getContent())['mime']);
            $pdf = $this->get($path.'/pdf?revision='.self::REVISION)->assertOk()->assertHeader('Content-Type','application/pdf');
            $document = (new \Smalot\PdfParser\Parser)->parseContent($pdf->getContent());
            $this->assertStringContainsString('Account roles govern access.',$document->getText());
            $this->assertStringContainsString(self::REVISION,$document->getText());
        }
        $this->assertCount(4,file($this->release->directory().'/downloads.jsonl'));
    }
}
