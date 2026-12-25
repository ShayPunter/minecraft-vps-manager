<?php

namespace App\Http;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The limits of the signed-in pages (#6751). Each kind of action has its own named limiter:
 * Laravel counts every unnamed one (`throttle:10,1`) of a user together, so browsing files used
 * up the test alerts. And over a limit the page says so, instead of a bare "429".
 */
class TooManyTries
{
    public const MESSAGE = 'Too many tries. Wait a minute.';

    public const START_MESSAGE = 'Too many tries. Wait a minute, then press Start again.';

    /** Start, which guests press too. */
    private const STARTS = ['servers.start', 'share.start'];

    /** Tries a minute, per user. */
    public const PER_MINUTE = [
        'version-update' => 10,
        'version-mods' => 30,
        'server-files' => 240,
        'file-download' => 30,
        'log-download' => 30,
        'storage-test' => 10,
        'world-link' => 10,
        'dns-save' => 10,
        'alert-save' => 10,
        'alert-test' => 10,
        'password-change' => 6,
        // Fortify's own page; without a name in config/fortify.php it's an unnamed 6,1.
        'password-confirm' => 6,
    ];

    /** Called with fetch(): like their own refusals, a 200 with `error`. */
    private const FETCHED = ['admin.servers.files.*', 'admin.servers.version.mods'];

    public static function register(): void
    {
        foreach (self::PER_MINUTE as $name => $tries) {
            RateLimiter::for($name, fn (Request $request): Limit => Limit::perMinute($tries)
                ->by($request->user()?->id !== null ? 'user:'.$request->user()->id : 'ip:'.$request->ip()));
        }

        // Signed out as a rule (#6768): said next to the field, since a 429 has no page there.
        RateLimiter::for('password-link', fn (Request $request): Limit => Limit::perMinute(10)
            ->by('ip:'.$request->ip())
            ->response(fn () => back(303)->withErrors(['password' => self::MESSAGE])));
    }

    /**
     * Null = Laravel's own 429: signed-out pages without a place for a message, and plain requests.
     */
    public static function render(ThrottleRequestsException $e, Request $request): ?Response
    {
        if ($request->routeIs(...self::FETCHED) && ! $request->header('X-Inertia')) {
            return response()->json(['error' => self::MESSAGE], 200, $e->getHeaders());
        }

        if (! $request->header('X-Inertia') || ($request->user() === null && ! $request->routeIs(...self::STARTS))) {
            return null;
        }

        Inertia::flash('toast', ['type' => 'error', 'message' => $request->routeIs(...self::STARTS) ? self::START_MESSAGE : self::MESSAGE]);

        // 303, so a PUT is followed with a GET.
        return back(303);
    }
}
