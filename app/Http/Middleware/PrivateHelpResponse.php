<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class PrivateHelpResponse
{
    public function handle(Request $request, Closure $next)
    {
        $actor = $request->user();
        $expected = $request->header('X-Aqua-Workspace');
        abort_if($expected !== null && $expected !== $actor->id.'|'.$actor->role, 409, 'Your workspace account changed. Reload this page.');
        return $next($request)->header('Cache-Control', 'private, no-store');
    }
}
