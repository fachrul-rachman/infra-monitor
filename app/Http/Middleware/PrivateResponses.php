<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class PrivateResponses
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->isLocal() && config('app.local_loopback_only')
            && ! in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true)) {
            abort(403);
        }

        $response = $next($request);
        if ($request->is('up') && $request->isMethod('GET') && ! $request->expectsJson() && $response->getStatusCode() === 200) {
            $response->setContent("infra-monitor-up\n");
            $response->headers->set('Content-Type', 'text/plain; charset=UTF-8');
            $response->headers->remove('Content-Length');
        }

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
