<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Production only: bounce every plain-HTTP request to its HTTPS twin.
 * The site must never be usable over http - some phones/browsers that
 * open an http link and fail the automatic secure upgrade show a
 * "site doesn't support a secure connection" warning (owner report
 * 2026-12-08). Local and testing environments stay untouched.
 */
class ForceHttps
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->environment('production') && ! $request->secure()) {
            return redirect()->secure($request->getRequestUri(), 301);
        }

        return $next($request);
    }
}
