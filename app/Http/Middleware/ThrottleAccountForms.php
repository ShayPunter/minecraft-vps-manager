<?php

namespace App\Http\Middleware;

use App\Http\TooManyTries;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * Card 7182: Fortify has no setting for a limit on its two password reset
 * routes. The limits themselves are in TooManyTries. Goes after
 * RefuseListInput, so the email is text by now.
 */
class ThrottleAccountForms
{
    public function __construct(private readonly ThrottleRequests $throttle) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $limiter = match (true) {
            $request->routeIs('password.email') => TooManyTries::RESET_LINK,
            $request->routeIs('password.update') => TooManyTries::RESET,
            default => null,
        };

        return $limiter === null ? $next($request) : $this->throttle->handle($request, $next, $limiter);
    }
}
