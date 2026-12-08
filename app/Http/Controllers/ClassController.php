<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\TablePage;
use App\Support\WorkspaceAccess;

use App\Support\ClassPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClassController extends Controller
{
    public function index(Request $request, ClassPresenter $presenter): JsonResponse
    {
        $user = $request->user();
        if (!$request->has('table')) {
            return response()->json(['classes' => $presenter->for($user)]);
        }
        abort_if($user->role === 'student', 403);
        $table = $request->input('table');
        if ($table === 'section-students') {
            $section = WorkspaceAccess::classes($user)->findOrFail($request->integer('classId'));
            $students = $presenter->one($section, $user)['students'];

            return TablePage::from($request, $students, fn ($row) => [
                $row['name'], $row['identityNumber'], $row['accountStatus'],
                $row['safetyLabel'].($row['moduleStatus']['safetyStatus'] === 'completed' && $row['moduleStatus']['safetyExceptionActive'] ? ' · Exception active' : ''),
                $row['attemptCount'], $row['latestResult']['score'] ?? '',
            ]);
        }
        abort_unless(in_array($table, ['classes', 'activities', 'sections'], true), 422);
        if ($table === 'sections') abort_unless($user->role === 'admin', 403);
        if ($table === 'activities') abort_unless($user->role === 'instructor', 403);
        $classes = WorkspaceAccess::classes($user)->select('classes.*')
            ->withCount(['enrollments as active_students' => fn ($q) => $q->where('status', 'active')])
            ->addSelect(['first_instructor' => User::query()->select('users.first_name')
                ->join('class_instructors', 'class_instructors.user_id', '=', 'users.id')
                ->whereColumn('class_instructors.class_id', 'classes.id')->orderBy('users.first_name')->limit(1)]);
        if ($table === 'activities') $classes->where('status', 'active');
        $columns = $table === 'sections'
            ? [['name'], ['academic_year'], ['semester'], ['active_students'], ['first_instructor'], ['status']]
            : [['name'], ['code'], ['status']];
        return TablePage::database($request, $classes, $columns,
            fn ($q, $like) => $q->where('name', 'like', $like)->orWhere('code', 'like', $like)
                ->orWhere('academic_year', 'like', $like)->orWhere('semester', 'like', $like)->orWhere('status', 'like', $like)
                ->orWhereHas('instructors.user', fn ($u) => $u->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like))
                ->orWhereHas('assignments.species', fn ($sp) => $sp->where('common_name', 'like', $like)),
            fn ($section) => $presenter->one($section, $user));
    }
}
