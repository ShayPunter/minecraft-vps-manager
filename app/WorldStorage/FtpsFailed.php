<?php

namespace App\WorldStorage;

use RuntimeException;

/**
 * curl couldn't do something on FTPS storage. The message never holds the login.
 */
final class FtpsFailed extends RuntimeException
{
    /**
     * @param  int  $curl  curl's error code
     * @param  int  $reply  the FTP server's last reply code, 0 without one
     * @param  bool  $certificate  the server's certificate wasn't accepted
     */
    public function __construct(string $message, public readonly int $curl, public readonly int $reply, public readonly bool $certificate = false)
    {
        parent::__construct($message);
    }
}
