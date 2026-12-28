<?php

namespace App\Http\Responses;

use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Http\Responses\FailedPasswordResetResponse;

/**
 * Card 7182: a reset with a made-up link says the link is wrong, also when
 * the address has no account.
 */
class NeutralPasswordResetResponse extends FailedPasswordResetResponse
{
    public function __construct(string $status)
    {
        parent::__construct($status === Password::InvalidUser ? Password::InvalidToken : $status);
    }
}
