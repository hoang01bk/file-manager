<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class IsolateFileResponses
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        if ($response instanceof BinaryFileResponse) {
            $mime = $response->headers->get('Content-Type') ?? $response->getFile()->getMimeType();
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            if ($mime && preg_match('~(?:html|xml|svg)$~i', trim(explode(';', $mime, 2)[0]))) {
                $response->headers->set('Content-Security-Policy', 'sandbox');
            }
        }

        return $response;
    }
}
