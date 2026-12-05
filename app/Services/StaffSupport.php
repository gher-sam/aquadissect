<?php

namespace App\Services;

use App\Models\SupportThread;
use App\Models\User;
use App\Models\WorkspaceNotification;
use App\Support\WorkspaceAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StaffSupport
{
    public function destinations(User $actor, string $category): array
    {
        $queue = ['key' => 'admin', 'label' => 'Administrator support team', 'classId' => null, 'instructorId' => null];
        if ($actor->role !== 'student' || $category !== 'academic') {
            return [$queue];
        }
        $classes = WorkspaceAccess::classes($actor)->where('status', 'active')
            ->with('instructors.user')->orderBy('name')->get();
        $options = [];
        foreach ($classes as $class) {
            $teachers = $class->instructors->pluck('user')->filter(fn ($u) => $u?->role === 'instructor' && $u->isActive());
            if ($teachers->isEmpty()) {
                $options[] = ['key' => "section-{$class->id}-admin", 'label' => $class->name.' · Administrator support team', 'classId' => $class->id, 'instructorId' => null];
            }
            foreach ($teachers as $teacher) {
                $options[] = ['key' => "section-{$class->id}-{$teacher->id}", 'label' => $class->name.' · '.$this->name($teacher), 'classId' => $class->id, 'instructorId' => $teacher->id];
            }
        }
        return $options ?: [$queue];
    }

    private function name(?User $user): string
    {
        return trim(($user?->first_name ?? '').' '.($user?->last_name ?? '')) ?: 'Former account';
    }

    // Compare both ends of the original assignment against current membership on every read and write.
    private function assigned(Builder $q): void
    {
        $q->where('requester_role', 'student')->whereHas('requester', fn ($u) => $u->where('role', 'student')->where('status', 'active'))
            ->whereHas('instructor', fn ($u) => $u->where('role', 'instructor')->where('status', 'active'))
            ->whereHas('section', fn ($s) => $s->where('status', 'active')
                ->whereHas('enrollments', fn ($e) => $e->where('status', 'active')->whereColumn('class_enrollments.user_id', 'support_threads.requester_id'))
                ->whereHas('instructors', fn ($i) => $i->whereColumn('class_instructors.user_id', 'support_threads.instructor_id')));
    }

    public function visible(User $actor): Builder
    {
        abort_unless($actor->isActive(), 403);
        return SupportThread::query()->where(fn ($age) => $age->whereNull('closed_at')->orWhere('closed_at', '>', now()->subDays(90)))
            ->where(function ($q) use ($actor) {
            $q->where(fn ($own) => $own->where('requester_id', $actor->id)->where('requester_role', $actor->role));
            if ($actor->role === 'instructor') {
                $q->orWhere(fn ($assigned) => $assigned->where('instructor_id', $actor->id)->where($this->assigned(...)));
            } elseif ($actor->role === 'admin') {
                $q->orWhereNot($this->assigned(...));
            }
        });
    }

    public function card(SupportThread $thread): array
    {
        return ['id' => $thread->id, 'category' => $thread->category, 'requester' => $this->name($thread->requester),
            'destination' => $thread->instructor_id && SupportThread::whereKey($thread->id)->where($this->assigned(...))->exists()
                ? $this->name($thread->instructor).' · '.$thread->section?->name : 'Administrator support team',
            'closed' => (bool) $thread->closed_at, 'updatedAt' => $thread->updated_at->toIso8601String()];
    }

    public function create(User $actor, array $data): SupportThread
    {
        return DB::transaction(function () use ($actor, $data) {
            // Serialize retries from this requester, including simultaneous double submissions.
            User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $existing = $this->visible($actor)->where('requester_id', $actor->id)->where('request_uuid', $data['requestId'])->first();
            if ($existing) return $existing;
            $choice = collect($this->destinations($actor, $data['category']))->firstWhere('key', $data['destination']);
            abort_unless($choice, 409, 'The recipient has changed. Review the destination and send again.');
            $thread = SupportThread::create(['requester_id' => $actor->id, 'requester_role' => $actor->role,
                'category' => $data['category'], 'request_uuid' => $data['requestId'],
                'class_id' => $choice['classId'], 'instructor_id' => $choice['instructorId']]);
            $this->append($thread, $actor, $data);
            return $thread;
        }, 3);
    }

    public function reply(User $actor, int $id, array $data): void
    {
        DB::transaction(function () use ($actor, $id, $data) {
            $thread = $this->visible($actor)->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($thread->messages()->where('request_uuid', $data['requestId'])->where('author_id', $actor->id)->exists()) return;
            abort_if($thread->closed_at, 409, 'Reopen this conversation before replying.');
            $this->append($thread, $actor, $data);
        }, 3);
    }

    private function append(SupportThread $thread, User $actor, array $data): void
    {
        $thread->messages()->create(['author_id' => $actor->id, 'author_role' => $actor->role,
            'request_uuid' => $data['requestId'], 'body' => $data['message']]);
        $thread->touch();
        $this->notifyParticipants($thread, $actor);
    }

    public function setClosed(User $actor, int $id, bool $closed): void
    {
        DB::transaction(function () use ($actor, $id, $closed) {
            $thread = $this->visible($actor)->whereKey($id)->lockForUpdate()->firstOrFail();
            if ((bool) $thread->closed_at === $closed) return;
            $thread->update(['closed_at' => $closed ? now() : null]);
            $this->notifyParticipants($thread, $actor);
        }, 3);
    }

    private function notifyParticipants(SupportThread $thread, User $actor): void
    {
        $staff = SupportThread::whereKey($thread->id)->where($this->assigned(...))->exists()
            ? collect([$thread->instructor_id]) : User::where('role', 'admin')->where('status', 'active')->pluck('id');
        $key = 'support-'.$thread->id.'-'.Str::uuid();
        foreach ($staff->push($thread->requester_id)->unique() as $id) {
            if ($id == $actor->id) continue;
            WorkspaceNotification::create(['user_id' => $id, 'event_key' => $key, 'type' => 'StaffSupport',
                'summary' => 'There is an update in staff support.', 'destination' => 'support', 'class_id' => null]);
        }
    }

    public function prune(): int
    {
        $cutoff = now()->subDays(90);
        $removed = 0;
        SupportThread::where('closed_at', '<=', $cutoff)->select('id')->chunkById(100, function ($threads) use ($cutoff, &$removed) {
            foreach ($threads as $thread) {
                $removed += DB::transaction(function () use ($thread, $cutoff) {
                    $old = SupportThread::whereKey($thread->id)->where('closed_at', '<=', $cutoff)->lockForUpdate()->first();
                    if (!$old) return 0;
                    WorkspaceNotification::where('type', 'StaffSupport')->where('event_key', 'like', 'support-'.$old->id.'-%')
                        ->eachById(fn ($notice) => $notice->delete());
                    $old->delete();
                    return 1;
                });
            }
        });
        return $removed;
    }
}
