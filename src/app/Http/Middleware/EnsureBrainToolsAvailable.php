<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Brain tools exist only while BRAIN_TOOLS_ENABLED is on (404 otherwise), and only the account
 * owner manages them (403 for a team member).
 */
class EnsureBrainToolsAvailable
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('netsendo.brain_tools.enabled'), 404);
        abort_unless((bool) $request->user()?->isAdmin(), 403);

        return $next($request);
    }
}
