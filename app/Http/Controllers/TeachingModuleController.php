<?php

namespace App\Http\Controllers;

use App\Models\TeachingModule;
use App\Models\TeachingModuleAssignment;
use App\Models\TeachingModuleVersion;
use App\Services\ModuleFiles\ModuleDocumentFiles;
use App\Services\TeachingModuleAccess;
use App\Services\TeachingModuleContent;
use App\Services\TeachingModuleImports;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TeachingModuleController extends Controller
{
    public function __construct(private TeachingModuleAccess $access, private TeachingModuleContent $content) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $sections = $this->access->sections($user);
        $versions = $this->access->visible($user, $sections)->with($this->relations())->latest('id')
            ->get(['id', 'teaching_module_id', 'version', 'title', 'status', 'revision', 'original', 'reviewer_id',
                'review_notes', 'review_evidence', 'contributor_ids']);

        return response()->json(['modules' => $versions->map(fn ($v) => $this->access->payload($user, $v, $sections)),
            'sections' => $sections->map(fn ($name, $id) => ['id' => (int) $id, 'name' => $name])->values()]);
    }

    public function show(Request $request, TeachingModuleVersion $version)
    {
        $this->allowView($request, $version);

        return $this->detail($request, $version);
    }

    public function store(Request $request, TeachingModuleImports $imports)
    {
        $data = $request->validate(['content' => 'required|array', 'importToken' => 'nullable|uuid',
            'confirmImport' => $request->filled('importToken') ? 'required|accepted' : 'sometimes|boolean']);
        $content = $this->content->normalize($data['content']);
        $actor = $request->user();
        $version = DB::transaction(function () use ($content, $data, $actor, $imports) {
            $original = isset($data['importToken']) ? $imports->take($data['importToken'], $actor) : null;
            $module = TeachingModule::create(['owner_id' => $actor->id]);

            return $module->versions()->create(['version' => 1, 'revision' => 1, 'status' => 'draft',
                'content' => $content, 'title' => $content['title'], 'original' => $original, 'author_id' => $actor->id,
                'contributor_ids' => [(int) $actor->id]]);
        });

        return $this->detail($request, $version, 201);
    }

    public function update(Request $request, TeachingModuleVersion $version)
    {
        $input = $request->validate(['content' => 'required|array']);

        return $this->mutate($request, $version, function ($v) use ($request, $input) {
            abort_unless($this->access->author($request->user(), $v), 403);
            $this->status($v, 'draft');
            $content = $this->content->normalize($input['content'], $v->content);
            $v->fill(['content' => $content, 'title' => $content['title'], 'contributor_ids' => array_values(array_unique([
                ...$v->contributor_ids, (int) $request->user()->id,
            ]))]);
        });
    }

    public function revise(Request $request, TeachingModuleVersion $version)
    {
        $revision = $request->validate(['revision' => 'required|integer|min:1'])['revision'];
        $actor = $request->user();
        $draft = DB::transaction(function () use ($actor, $version, $revision) {
            $module = TeachingModule::query()->lockForUpdate()->findOrFail($version->teaching_module_id);
            $source = $module->versions()->lockForUpdate()->findOrFail($version->id);
            $source->setRelation('module', $module);
            abort_unless($this->access->author($actor, $source), 403);
            $this->current($source, $revision);
            abort_if($source->status === 'draft' || $module->versions()->where('status', 'draft')->exists(), 409, 'Open the existing working draft.');
            $source->revision++;
            $source->save();

            return $module->versions()->create(['version' => 1 + (int) $module->versions()->max('version'),
                'revision' => 1, 'status' => 'draft', 'content' => $source->content, 'title' => $source->title, 'original' => $source->original,
                'author_id' => $actor->id, 'contributor_ids' => array_values(array_unique([...$source->contributor_ids, (int) $actor->id]))]);
        });

        return $this->detail($request, $draft, 201);
    }

    public function submit(Request $request, TeachingModuleVersion $version)
    {
        return $this->mutate($request, $version, function ($v) use ($request) {
            abort_unless($this->access->author($request->user(), $v), 403);
            $this->status($v, 'draft');
            $this->content->ready($v->content);
            $v->status = 'review';
            $v->contributor_ids = array_values(array_unique([...$v->contributor_ids, (int) $request->user()->id]));
        });
    }

    public function review(Request $request, TeachingModuleVersion $version)
    {
        $data = $request->validate(['decision' => 'required|in:approved,changes_requested',
            'notes' => 'required|string|max:3000', 'evidenceReference' => 'required_if:decision,approved|nullable|string|max:500']);

        return $this->mutate($request, $version, function ($v) use ($request, $data) {
            abort_unless($this->access->canReview($request->user(), $v), 403, 'An independent faculty reviewer is required.');
            $v->fill(['status' => $data['decision'], 'reviewer_id' => $request->user()->id, 'review_notes' => $data['notes'],
                'review_evidence' => $data['evidenceReference'] ?? null, 'reviewed_at' => now()]);
        });
    }

    public function publish(Request $request, TeachingModuleVersion $version)
    {
        return $this->mutate($request, $version, function ($v) {
            $this->status($v, 'approved');
            abort_unless($v->reviewer_id && $v->review_evidence && ! in_array((int) $v->reviewer_id, $v->contributor_ids, true), 409, 'A current independent review is required.');
            $v->fill(['status' => 'published', 'published_at' => now()]);
        });
    }

    public function assign(Request $request, TeachingModuleVersion $version)
    {
        $ids = $request->validate(['classIds' => 'present|array|list|max:500', 'classIds.*' => 'integer|distinct|min:1'])['classIds'];

        return $this->mutate($request, $version, function ($v) use ($request, $ids) {
            $actor = $request->user();
            $this->status($v, 'published');
            $allowed = $this->access->sections($actor)->keys();
            abort_if(collect($ids)->diff($allowed)->isNotEmpty(), 403, 'Choose active MB 304L sections that you manage.');
            $assignments = TeachingModuleAssignment::where('teaching_module_id', $v->teaching_module_id)
                ->whereIn('class_id', $allowed)->lockForUpdate()->get()->keyBy('class_id');
            foreach ($assignments as $assignment) {
                if ((int) $assignment->teaching_module_version_id === (int) $v->id && ! in_array($assignment->class_id, $ids)) {
                    $assignment->delete();
                }
            }
            foreach ($ids as $id) {
                $assignment = $assignments->get($id);
                if ($assignment && (int) $assignment->teaching_module_version_id === (int) $v->id) {
                    continue;
                }
                $assignment ??= new TeachingModuleAssignment(['teaching_module_id' => $v->teaching_module_id, 'class_id' => $id]);
                // Invalidate open assignment forms for the prior version in the same transaction.
                if ($assignment->exists) {
                    $prior = TeachingModuleVersion::lockForUpdate()->findOrFail($assignment->teaching_module_version_id);
                    $prior->revision++;
                    $prior->save();
                }
                $assignment->fill(['teaching_module_version_id' => $v->id, 'assigned_by' => $actor->id])->save();
            }
        });
    }

    public function previewImport(Request $request, TeachingModuleImports $imports, ModuleDocumentFiles $files)
    {
        $file = $request->validate(['file' => 'required|file|max:20480'])['file'];

        return response()->json($imports->preview($file, $request->user(), $files));
    }

    public function original(Request $request, TeachingModuleVersion $version, TeachingModuleImports $imports)
    {
        abort_unless($this->access->author($request->user(), $version), 403);
        abort_unless($version->original, 404);

        return response()->download($imports->verifiedPath($version->original), 'module-original.'.$version->original['format'],
            ['Content-Type' => 'application/octet-stream']);
    }

    public function export(Request $request, TeachingModuleVersion $version, string $format, ModuleDocumentFiles $files)
    {
        return $files->download($this->edition($request, $version), $format);
    }

    public function visual(Request $request, TeachingModuleVersion $version, string $type, string $format, ModuleDocumentFiles $files)
    {
        return $files->visual($this->edition($request, $version), $type, $format);
    }

    public function teacherReport(Request $request, TeachingModuleVersion $version, string $format, ModuleDocumentFiles $files)
    {
        $this->allowView($request, $version);
        abort_unless($this->access->author($request->user(), $version), 403);

        return $files->teacherReport($this->content->authoring($version->content) + [
            'version' => (string) $version->version, 'status' => $version->status, 'edition' => 'teacher',
        ], $format);
    }

    private function edition(Request $request, TeachingModuleVersion $version): array
    {
        $this->allowView($request, $version);
        $edition = $request->validate(['edition' => 'sometimes|in:teacher,student'])['edition'] ?? 'student';
        if ($edition === 'teacher') {
            abort_unless($this->access->author($request->user(), $version), 403);
        }
        $data = $edition === 'teacher' ? $this->content->authoring($version->content) : $this->content->learner($version->content);

        return $data + ['version' => (string) $version->version, 'status' => $version->status, 'edition' => $edition];
    }

    private function allowView(Request $request, TeachingModuleVersion $version): void
    {
        $user = $request->user();
        $sections = $this->access->sections($user);
        if ($user->role === 'student' && $request->has('classId')) {
            $sections = $sections->only([$request->integer('classId')]);
        }
        abort_unless($this->access->visible($user, $sections)->whereKey($version->id)->exists(), 403);
    }

    private function mutate(Request $request, TeachingModuleVersion $version, Closure $operation)
    {
        $this->allowView($request, $version);
        $revision = $request->validate(['revision' => 'required|integer|min:1'])['revision'];
        $result = DB::transaction(function () use ($version, $revision, $operation) {
            $module = TeachingModule::lockForUpdate()->findOrFail($version->teaching_module_id);
            $v = TeachingModuleVersion::lockForUpdate()->findOrFail($version->id);
            $v->setRelation('module', $module);
            $this->current($v, $revision);
            $operation($v);
            $v->revision++;
            $v->save();

            return $v;
        });

        return $this->detail($request, $result);
    }

    private function current(TeachingModuleVersion $v, int $revision): void
    {
        abort_if($v->revision !== $revision, 409, 'The module changed. Reload this version before saving.');
    }

    private function status(TeachingModuleVersion $v, string $required): void
    {
        abort_unless($v->status === $required, 409, 'This action is unavailable for the current version status.');
    }

    private function relations(): array
    {
        return ['module.versions:id,teaching_module_id,status', 'assignments:id,teaching_module_version_id,class_id'];
    }

    private function detail(Request $request, TeachingModuleVersion $v, int $status = 200)
    {
        $user = $request->user();
        $v->load($this->relations());

        return response()->json(['module' => $this->access->payload($user, $v, $this->access->sections($user), true)], $status);
    }
}
