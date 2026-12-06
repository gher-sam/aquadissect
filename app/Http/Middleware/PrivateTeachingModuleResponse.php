<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class PrivateTeachingModuleResponse
{
    public function handle(Request $request, Closure $next)
    {
        $expected = $request->header('X-Aqua-Workspace');
        $user = $request->user();
        abort_if($expected !== null && $expected !== $user->id.'|'.$user->role, 409, 'Your workspace changed. Reload the module.');
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
