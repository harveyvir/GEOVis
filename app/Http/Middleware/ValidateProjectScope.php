<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The reserved project scope (plan §9 Q2): v0.1 is single-tenant with
 * Brand as the root, but the API accepts an optional `project` query
 * param so clients can adopt the project-shaped scope early. The value
 * is validated (a non-empty string, max 255 chars) and ignored — no
 * `Project` model exists yet, and nothing is filtered by it. When
 * multi-brand lands, this middleware is where project resolution plugs
 * in.
 */
class ValidateProjectScope
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->query->has('project')) {
            $project = $request->query('project');
            if (is_string($project) && trim($project) === '') {
                // An empty value is the same as no scope — ignore it.
            } elseif (! is_string($project) || mb_strlen($project) > 255) {
                return response()->json([
                    'detail' => "Invalid 'project' scope: expected a non-empty string (max 255 chars). Project scoping is reserved for multi-brand later — the value is validated and ignored in v0.1.",
                ], 400);
            }
        }

        return $next($request);
    }
}
