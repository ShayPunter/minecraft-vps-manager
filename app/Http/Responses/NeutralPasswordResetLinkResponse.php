<?php

namespace App\Http\Responses;

use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Http\Responses\SuccessfulPasswordResetLinkRequestResponse;

/**
 * Card 7182: "forgot password" answers the same for an address without an
 * account (and one asked for again within a minute) as for one with.
 */
class NeutralPasswordResetLinkResponse extends SuccessfulPasswordResetLinkRequestResponse implements FailedPasswordResetLinkRequestResponse
{
    public function __construct()
    {
        parent::__construct(Password::ResetLinkSent);
    }
}
