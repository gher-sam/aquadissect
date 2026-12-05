<?php

namespace App\Http\Controllers;

use App\Services\HelpLibrary;
use App\Services\HelpSession;
use App\Services\ReefHelp;
use App\Services\Reports\LearningReport;
use App\Support\WorkspaceAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class ReefHelpController extends Controller
{
    public function __construct(private HelpSession $session, private HelpLibrary $library) {}

    private function technical(): array
    {
        return ['technical' => true, 'instructions' => ReefHelp::TECHNICAL, 'history' => [], 'sources' => []];
    }

    private function history(Request $request, array $sources): array
    {
        return array_values(array_filter($this->session->history($request), fn ($turn) =>
            collect($turn['citations'])->every(fn ($citation) => isset($sources[$citation['id']]))));
    }

    public function index(Request $request)
    {
        if ($this->session->technical($request)) return response()->json($this->technical());
        $sources = $this->library->for($request->user());
        return response()->json(['technical' => false, 'history' => $this->history($request, $sources),
            'sources' => array_values(array_map($this->library->citation(...), $sources))]);
    }

    public function ask(Request $request, ReefHelp $help)
    {
        $data = $request->validate(['message' => 'required|string|max:700', 'source' => 'nullable|string|max:100']);
        if ($this->session->technical($request)) return response()->json($this->technical());
        $sources = $this->library->for($request->user());
        $last = collect($this->history($request, $sources))->last();
        $generation = $this->session->generation($request);
        $turn = $help->answer($request->user(), $data['message'], $sources, $data['source'] ?? null, $last['citations'][0]['id'] ?? null);
        // A dive may have opened in another tab while the provider was responding.
        if ($this->session->technical($request)) return response()->json($this->technical());
        $turn['question'] = $data['message'];
        if (($turn['citations'][0]['type'] ?? null) === 'Lesson') {
            abort_unless(isset($this->library->for($request->user())[$turn['citations'][0]['id']]), 403);
        }
        $this->session->add($request, $turn, $generation);
        return response()->json(['technical' => false, 'turn' => $turn]);
    }

    public function clear(Request $request)
    {
        $this->session->clear($request);
        return response()->noContent();
    }

    public function assessment(Request $request)
    {
        return response()->json(['token' => $this->session->begin($request)]);
    }

    public function renew(Request $request, string $token)
    {
        $this->session->renew($request, $token);
        return response()->noContent();
    }

    public function finish(Request $request, string $token)
    {
        $this->session->finish($request, $token);
        return response()->noContent();
    }

    public function records(Request $request, LearningReport $reports)
    {
        if ($this->session->technical($request)) return response()->json($this->technical());
        $actor = $request->user();
        $filters = $request->validate(['classId' => 'nullable|integer|min:1', 'learnerId' => 'nullable|integer|min:1']);
        $classes = WorkspaceAccess::classes($actor)->where('status', 'active')
            ->when($actor->role === 'program_head', fn ($q) => $q->whereHas('course', fn ($c) => $c->where('code', 'MB-304L')));
        if (!empty($filters['classId'])) $classes->whereKey($filters['classId']);
        $learners = $actor->role === 'student' ? collect() : $classes->with(['enrollments' => fn ($e) => $e->where('status', 'active')->with('user')])->get()
            ->flatMap->enrollments->pluck('user')->filter(fn ($u) => $u?->role === 'student' && $u->isActive())->unique('id')
            ->map(fn ($u) => ['id' => $u->id, 'name' => trim($u->first_name.' '.$u->last_name)])->sortBy('name')->values();
        if ($actor->role === 'instructor' && !empty($filters['learnerId'])) abort_unless($learners->contains('id', $filters['learnerId']), 403);
        $report = $reports->build($actor, $filters, $actor->role === 'program_head' ? 'MB-304L' : null);
        $rows = collect($report['rows']);
        if ($actor->role === 'instructor') $rows = $rows->whereIn('learnerId', $learners->pluck('id'));
        return response()->json(['technical' => false, 'classes' => $report['options']['classes'], 'learners' => $learners,
            'from' => $report['filters']['from'], 'to' => $report['filters']['to'], 'count' => $rows->count(),
            'rows' => $rows->sortByDesc('date')->take(12)->values()->map(fn ($row) =>
                Arr::only($row, ['activity', 'section', 'learner', 'status', 'date', 'score', 'total']))]);
    }
}
