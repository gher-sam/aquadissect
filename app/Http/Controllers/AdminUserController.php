<?php

namespace App\Http\Controllers;

use App\Support\TablePage;

use App\Models\User;
use App\Services\DelayedCloneWrite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminUserController extends Controller
{
    public function pending(Request $request): JsonResponse
    {
        return TablePage::database($request, User::pendingInstructors(), [['first_name', 'last_name'], ['email'], ['role'], ['status']],
            fn ($q, $like) => $q->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like)
                ->orWhere('email', 'like', $like)->orWhere('role', 'like', $like)->orWhere('status', 'like', $like),
            fn (User $user) => $user->portalProfile());
    }

    public function approve(User $user, DelayedCloneWrite $writes): JsonResponse
    {
        abort_unless($user->role === User::ROLE_INSTRUCTOR, 422, 'Only instructor requests require approval.');

        return $writes->transaction(function () use ($user): JsonResponse {
            $user->update(['status' => User::STATUS_ACTIVE]);

            return response()->json(['user' => $user->portalProfile()]);
        });
    }
}
