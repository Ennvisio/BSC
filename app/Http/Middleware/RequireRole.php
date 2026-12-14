<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a route to everyone but the named roles, for example
 * `->middleware('role:super-admin,gm-srd')`. As route middleware it answers
 * before form validation and before the controller loads any record.
 *
 * A guest is passed on, so the controllers' own `auth` check sends them to
 * the login page as before.
 */
class RequireRole
{
    private const MESSAGE = 'Your account is not allowed to do this. Please ask a Superadmin.';

    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if ($user === null || in_array($user->role->role ?? null, $roles, true)) {
            return $next($request);
        }

        return self::refuse($request);
    }

    public static function refuse(Request $request): Response
    {
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => self::MESSAGE], 403);
        }

        abort(403, self::MESSAGE);
    }
}
