<?php

namespace App\Http\Middleware;

use App\Support\Access;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a route to roles without the permission, for example
 * `->middleware('permission:surveys.edit')`. With several, any one is enough.
 * The permissions are listed in App\Support\PermissionCatalog.
 *
 * A guest is passed on to the controllers' own `auth` check, as in RequireRole.
 */
class RequirePermission
{
    public function __construct(private Access $access)
    {
    }

    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        if ($request->user() === null || $this->access->allows(...$permissions)) {
            return $next($request);
        }

        return RequireRole::refuse($request);
    }
}
