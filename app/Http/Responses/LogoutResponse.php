<?php

namespace App\Http\Responses;

use Inertia\Inertia;
use Laravel\Fortify\Http\Responses\LogoutResponse as FortifyLogoutResponse;

/**
 * Card 7184: the browser throws away the key to the pages it kept, so Back shows none of them.
 */
class LogoutResponse extends FortifyLogoutResponse
{
    public function toResponse($request)
    {
        // Kept in the new session until the next page, which passes it on to the browser.
        Inertia::clearHistory();

        return parent::toResponse($request);
    }
}
