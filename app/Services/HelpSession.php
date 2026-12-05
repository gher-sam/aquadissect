<?php

namespace App\Services;

use App\Models\RoleChangeEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class HelpSession
{
    private function key(Request $request, User $user, string $item): string
    {
        $roleVersion = $request->attributes->get('helpRoleVersion');
        if ($roleVersion === null) {
            $roleVersion = RoleChangeEvent::where('user_id', $user->id)->max('id') ?? 0;
            $request->attributes->set('helpRoleVersion', $roleVersion);
        }
        return 'aqua-help:'.hash('sha256', implode('|', [$request->session()->getId(), $user->id, $user->role, $roleVersion])).':'.$item;
    }

    private function leaseMinutes(): int
    {
        return max(1, (int) config('session.lifetime'));
    }

    public function begin(Request $request): string
    {
        $token = (string) Str::uuid();
        $this->leases($request, function (&$leases) use ($token) {
            $leases[$token] = now()->addMinutes($this->leaseMinutes())->timestamp;
        });
        return $token;
    }

    public function renew(Request $request, string $token): void
    {
        $this->leases($request, function (&$leases) use ($token) {
            abort_unless(isset($leases[$token]), 410, 'Open a new technical help session.');
            $leases[$token] = now()->addMinutes($this->leaseMinutes())->timestamp;
        });
    }

    public function finish(Request $request, string $token): void
    {
        $this->leases($request, function (&$leases) use ($token) { unset($leases[$token]); });
    }

    private function leases(Request $request, callable $change): void
    {
        $key = $this->key($request, $request->user(), 'quizzes');
        Cache::lock($key.':lock', 5)->block(3, function () use ($key, $change) {
            $leases = array_filter(Cache::get($key, []), fn ($expires) => $expires > now()->timestamp);
            $change($leases);
            if ($leases) Cache::put($key, $leases, now()->addMinutes($this->leaseMinutes()));
            else Cache::forget($key);
        });
    }

    public function technical(Request $request): bool
    {
        return (bool) array_filter(Cache::get($this->key($request, $request->user(), 'quizzes'), []), fn ($expiry) => $expiry > now()->timestamp);
    }

    private function conversationKey(Request $request, User $actor): string
    {
        return hash('sha256', $request->session()->getId().'|'.$actor->id);
    }

    private function roleVersion(User $actor): int
    {
        return (int) RoleChangeEvent::where('user_id', $actor->id)->max('id');
    }

    public function generation(Request $request): string
    {
        return Cache::get($this->key($request, $request->user(), 'generation'), '');
    }

    public function history(Request $request): array
    {
        $actor = $request->user();
        $row = DB::table('help_conversations')->where('session_key', $this->conversationKey($request, $actor))
            ->where('role', $actor->role)->where('role_version', $this->roleVersion($actor))->where('expires_at', '>', now())->first();
        return $row ? json_decode(Crypt::decryptString($row->turns), true, flags: JSON_THROW_ON_ERROR) : [];
    }

    public function add(Request $request, array $turn, string $generation): void
    {
        $actor = $request->user();
        DB::transaction(function () use ($request, $actor, $turn, $generation) {
            $current = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless($current->isActive() && $current->role === $actor->role && $this->generation($request) === $generation
                && $request->attributes->get('helpRoleVersion') == $this->roleVersion($current), 409, 'Your help session changed. Reopen Reef Help.');
            $turns = $this->history($request);
            $turns[] = $turn;
            DB::table('help_conversations')->updateOrInsert(['session_key' => $this->conversationKey($request, $actor)],
                ['user_id' => $actor->id, 'role' => $actor->role, 'role_version' => $this->roleVersion($actor),
                    'turns' => Crypt::encryptString(json_encode(array_slice($turns, -8), JSON_THROW_ON_ERROR)),
                    'expires_at' => now()->addMinutes((int) config('session.lifetime'))]);
        }, 3);
    }

    public function clear(Request $request, ?User $actor = null): void
    {
        $user = $actor ?? $request->user();
        DB::transaction(function () use ($request, $user) {
            User::whereKey($user->id)->lockForUpdate()->first();
            DB::table('help_conversations')->where('session_key', $this->conversationKey($request, $user))->delete();
            Cache::put($this->key($request, $user, 'generation'), (string) Str::uuid(), now()->addMinute());
        }, 3);
        if ($actor) Cache::forget($this->key($request, $user, 'quizzes'));
    }
}
