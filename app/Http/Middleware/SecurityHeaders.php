<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers on every response (#5533, the same shape as MDG's), sent by the app:
 * Forge's nginx adds X-Frame-Options and nosniff to 2xx/3xx responses only, and no HSTS.
 * Global middleware, so error pages and the routes outside the web group (/version, the
 * run-log intake) get them too.
 *
 * - frame-ancestors 'none': nothing frames this app, its own pages included. No
 *   X-Frame-Options here: nginx already sends SAMEORIGIN and frame-ancestors wins over it.
 * - The full policy (#7185) is report-only for now: browsers log what it would block. Scripts
 *   need the page's own nonce, which Vite's tags and the layout's inline script carry.
 *   Style attributes and icons on any https address (Modrinth's, a server's own) stay allowed.
 * - A page that sets its own Referrer-Policy keeps it (the share page sends no-referrer, so
 *   its token never leaves in a Referer).
 */
class SecurityHeaders
{
    public const CONTENT_SECURITY_POLICY = "base-uri 'self'; object-src 'none'; frame-ancestors 'none'";

    /** Request attribute: the other origins this page sends requests to. */
    public const CONNECT_TO = 'csp.connect-to';

    public const PERMISSIONS_POLICY = 'camera=(), microphone=(), geolocation=(), payment=(), usb=()';

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Str::random(40);
        Vite::useCspNonce($nonce);

        $response = $next($request);

        // A year, no includeSubDomains and no preload yet (#5533). Browsers ignore it on
        // plain-http responses, so local dev is unaffected.
        $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        $response->headers->set('Content-Security-Policy', self::CONTENT_SECURITY_POLICY);

        // Not with the Vite dev server: that one is another origin, and adds its own scripts.
        if (str_starts_with((string) $response->headers->get('Content-Type'), 'text/html') && ! Vite::isRunningHot()) {
            /** @var list<string> $connectTo */
            $connectTo = $request->attributes->get(self::CONNECT_TO, []);
            $response->headers->set('Content-Security-Policy-Report-Only', self::fullPolicy($nonce, $connectTo));
        }

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Permissions-Policy', self::PERMISSIONS_POLICY);

        if (! $response->headers->has('Referrer-Policy')) {
            $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }

        return $response;
    }

    /**
     * @param  list<string>  $connectTo
     */
    private static function fullPolicy(string $nonce, array $connectTo): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: https:",
            implode(' ', ["connect-src 'self'", ...$connectTo]),
            "form-action 'self'",
            self::CONTENT_SECURITY_POLICY,
        ]);
    }
}
