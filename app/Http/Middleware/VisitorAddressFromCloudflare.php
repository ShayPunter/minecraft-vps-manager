<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Takes the visitor's address from the one header Cloudflare sets itself
 * (#8379, from MCPacks).
 *
 * X-Forwarded-For is a list that every hop adds to. CF-Connecting-IP holds one
 * address: who connected to Cloudflare. So on a request from Cloudflare the
 * list is replaced by that address, before anything reads it. Without the
 * header the last entry is used, which is the one Cloudflare added.
 *
 * Runs before TrustProxies. A request from anywhere else is left alone: its
 * forwarded headers are not trusted at all.
 */
class VisitorAddressFromCloudflare
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->headers->has('X-Forwarded-For') || $request->headers->has('CF-Connecting-IP')) {
            $this->setVisitorAddress($request);
        }

        return $next($request);
    }

    private function setVisitorAddress(Request $request): void
    {
        if (! $this->comesFromCloudflare((string) $request->server->get('REMOTE_ADDR'))) {
            return;
        }

        $forwarded = explode(',', implode(',', $request->headers->all('X-Forwarded-For')));

        foreach ([$request->headers->get('CF-Connecting-IP'), end($forwarded)] as $address) {
            $address = trim((string) $address);

            if (filter_var($address, FILTER_VALIDATE_IP) !== false) {
                $request->headers->set('X-Forwarded-For', $address);

                return;
            }
        }

        $request->headers->remove('X-Forwarded-For');
    }

    private function comesFromCloudflare(string $address): bool
    {
        $proxies = config('trustedproxy.proxies');

        if (is_string($proxies)) {
            $proxies = array_map(trim(...), explode(',', $proxies));
        }

        return array_intersect((array) $proxies, ['*', '**']) !== []
            || ($address !== '' && IpUtils::checkIp($address, (array) $proxies));
    }
}
