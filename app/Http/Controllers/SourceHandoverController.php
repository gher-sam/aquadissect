<?php
namespace App\Http\Controllers;

use App\Services\SourceRelease;
use App\Services\DiagramRenderer;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Request;

class SourceHandoverController extends Controller
{
    private const HEADERS = ['Cache-Control'=>'private, no-store, max-age=0','X-Content-Type-Options'=>'nosniff'];
    public function index(SourceRelease $release) { return response()->json($release->manifest())->withHeaders(self::HEADERS); }
    private function selectedRelease(Request $request, SourceRelease $release): array
    {
        $data = $request->validate(['revision' => 'required|string|regex:/^[a-f0-9]{40}$/D']);
        return $release->manifest($data['revision']);
    }
    public function preview(Request $request, SourceRelease $release)
    {
        $data=$request->validate(['path'=>'required|string|max:240']); $m=$this->selectedRelease($request,$release);
        $content=$release->read($m,$data['path']);
        abort_if(strlen($content)>262144 || !mb_check_encoding($content,'UTF-8') || str_contains($content,"\0"),422,'Preview is available for UTF-8 text files up to 256 KB. Download this file instead.');
        return response()->json(['path'=>$data['path'],'content'=>$content])->withHeaders(self::HEADERS);
    }
    public function download(Request $request, SourceRelease $release)
    {
        $m=$this->selectedRelease($request,$release); $path=$release->archive($m);
        $release->audit($request->user()->id,$m['revision'],'archive');
        return response()->download($path,'AquaDissect-source-'.substr($m['revision'],0,12).'.zip',self::HEADERS);
    }
    public function file(Request $request, SourceRelease $release)
    {
        $data=$request->validate(['path'=>'required|string|max:240']); $m=$this->selectedRelease($request,$release);
        $content=$release->read($m,$data['path']); $release->audit($request->user()->id,$m['revision'],$data['path']);
        return response($content)->withHeaders(self::HEADERS+['Content-Type'=>'application/octet-stream','Content-Disposition'=>'attachment; filename="'.basename($data['path']).'"']);
    }

    public function diagram(Request $request, SourceRelease $release, DiagramRenderer $renderer, string $diagram, string $format)
    {
        $manifest = $this->selectedRelease($request, $release);
        $definition = $manifest['diagrams'][$diagram] ?? null;
        abort_unless($definition, 404);
        $release->archive($manifest);
        if ($format === 'png') {
            $steps = $definition['items'];
            if ($definition['kind'] === 'components') {
                $steps = array_map(fn ($item, $index) => $item + ['id'=>'component-'.$index,'depth'=>1,'parent'=>'system'], $steps, array_keys($steps));
                array_unshift($steps, ['id'=>'system','heading'=>'AquaDissect','body'=>'','depth'=>0]);
            }
            $bytes = $renderer->png([
                'title' => $definition['title'], 'caption' => $definition['summary'],
                'kind' => $definition['kind'] === 'sequence' ? 'sequence' : 'tree',
                'steps' => $steps, 'source' => 'AquaDissect source release '.$manifest['revision'],
            ]);
        } else {
            $options = new Options;
            $options->set('isRemoteEnabled', false);
            $pdf = new Dompdf($options);
            $pdf->loadHtml(view('reports.source-diagram', ['diagram'=>$definition, 'revision'=>$manifest['revision']])->render(), 'UTF-8');
            $pdf->setPaper('A4');
            $pdf->render();
            $pdf->addInfo('Title',$definition['title']);
            $pdf->addInfo('Author','AquaDissect');
            $bytes = $pdf->output();
        }
        $name = 'AquaDissect-'.$diagram.'-'.substr($manifest['revision'],0,12).'.'.$format;
        $release->audit($request->user()->id, $manifest['revision'], 'diagram/'.$diagram.'/'.$format);
        return response($bytes)->withHeaders(self::HEADERS + [
            'Content-Type' => $format === 'png' ? 'image/png' : 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ]);
    }
}
