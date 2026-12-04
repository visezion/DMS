<?php

namespace App\Http\Middleware;

use App\Services\GroupPolicy\GroupPolicyAvailability;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The Group Policy module exists only while an enabled Samba AD connection exists; otherwise its pages do not exist (404). */
class EnsureGroupPolicyAvailable
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(app(GroupPolicyAvailability::class)->enabled(), 404);

        return $next($request);
    }
}
