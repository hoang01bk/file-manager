<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class PartnerHost
{
    public function handle(Request $request, Closure $next)
    {
        $hosts = array_filter([config('partner_share.host'), 'share.pms-uvi.site', 'share.pms-uvi.test']);
        $portal = in_array(strtolower($request->getHost()), array_map('strtolower', $hosts), true);
        $request->attributes->set('partner_portal', $portal);
        $path = '/'.$request->path();
        if (! $portal) {
            abort_if($request->is('s', 's/*'), 404);

            return $next($request);
        }
        abort_unless($path === '//' || $request->is('/', 's/*', 'partner-office/*'), 404);
        $original = config('session');
        config(['session.cookie' => $original['cookie'].'_partner', 'session.domain' => null]);
        $session = app('session')->driver();
        $originalName = $session->getName();
        $session->setName($original['cookie'].'_partner');
        try {
            $response = $next($request);
            $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
            $response->headers->set('Referrer-Policy', 'same-origin');
            $response->headers->set('X-Content-Type-Options', 'nosniff');
            $response->headers->set('X-Frame-Options', 'SAMEORIGIN');

            return $response;
        } finally {
            $session->setName($originalName);
            config(['session' => $original]);
        }
    }
}
