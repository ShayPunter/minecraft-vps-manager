<?php

namespace App\Servers;

use RuntimeException;

/**
 * An update or rollback (#6115) that can't go ahead. The message is shown to the admin.
 */
class UpdateRefused extends RuntimeException {}
