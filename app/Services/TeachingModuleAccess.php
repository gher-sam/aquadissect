<?php

namespace App\Services;

use App\Models\TeachingModuleVersion;
use App\Models\User;
use App\Support\WorkspaceAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class TeachingModuleAccess
{
    public function sections(User $actor): Collection
    {
        return WorkspaceAccess::classes($actor)->where('status', 'active')
            ->whereHas('course', fn ($q) => $q->where('code', 'MB-304L'))->orderBy('name')
            ->get(['id', 'name'])->pluck('name', 'id');
    }

    public function visible(User $actor, Collection $sections): Builder
    {
        $query = TeachingModuleVersion::query();

        return match ($actor->role) {
            'admin' => $query,
            'instructor' => $query->where(fn ($q) => $q->whereHas('module', fn ($m) => $m->where('owner_id', $actor->id))
                ->orWhereIn('status', ['review', 'published'])->orWhere('reviewer_id', $actor->id)),
            'program_head' => $query->where(fn ($q) => $q->whereIn('status', ['review', 'approved', 'published'])->orWhere('reviewer_id', $actor->id)),
            'student' => $query->where('status', 'published')->whereHas('assignments', fn ($q) => $q->whereIn('class_id', $sections->keys())),
            default => abort(403),
        };
    }

    public function author(User $actor, TeachingModuleVersion $version): bool
    {
        return $actor->role === 'admin' || ($actor->role === 'instructor' && (int) $version->module->owner_id === (int) $actor->id);
    }

    public function canReview(User $actor, TeachingModuleVersion $v): bool
    {
        return in_array($actor->role, ['admin', 'instructor', 'program_head'], true) && $v->status === 'review'
            && (int) $v->module->owner_id !== (int) $actor->id && ! in_array((int) $actor->id, $v->contributor_ids, true);
    }

    public function staffContent(User $actor, TeachingModuleVersion $v): bool
    {
        return $this->author($actor, $v) || $this->canReview($actor, $v)
            || ($actor->role !== 'student' && (int) $v->reviewer_id === (int) $actor->id)
            || ($actor->role === 'program_head' && $v->status === 'approved');
    }

    public function payload(User $actor, TeachingModuleVersion $v, Collection $sections, bool $detail = false): array
    {
        $author = $this->author($actor, $v);
        $staffContent = $this->staffContent($actor, $v);
        $assignments = $v->assignments->filter(fn ($a) => $sections->has($a->class_id));
        $published = $v->status === 'published';
        $data = [
            'id' => $v->id, 'moduleId' => $v->teaching_module_id, 'title' => $v->title, 'status' => $v->status,
            'version' => $v->version, 'revision' => $v->revision, 'owner' => (int) $v->module->owner_id === (int) $actor->id,
            'canEdit' => $author && $v->status === 'draft', 'canSubmit' => $author && $v->status === 'draft',
            'canReview' => $this->canReview($actor, $v), 'canPublish' => $actor->role === 'admin' && $v->status === 'approved',
            'canRevise' => $author && $v->status !== 'draft' && ! $v->module->versions->contains('status', 'draft'),
            'canAssign' => $published && in_array($actor->role, ['admin', 'instructor'], true) && $sections->isNotEmpty(),
            'canExport' => true, 'canExportTeacher' => $author, 'hasOriginal' => $author && (bool) $v->original,
            'canDownloadOriginal' => $author && (bool) $v->original, 'originalFormat' => $author ? ($v->original['format'] ?? null) : null,
            'assignments' => $assignments->map(fn ($a) => ['classId' => (int) $a->class_id, 'name' => $sections[$a->class_id]])->values()->all(),
            'reviewNotes' => $staffContent ? ($v->review_notes ?? '') : '', 'reviewEvidence' => $staffContent ? ($v->review_evidence ?? '') : '',
        ];
        if ($detail) {
            $projection = app(TeachingModuleContent::class);
            $data['content'] = $author || $data['canReview'] ? $projection->authoring($v->content) : $projection->learner($v->content);
        }

        return $data;
    }
}
