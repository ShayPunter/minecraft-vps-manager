<?php

namespace App\Servers;

use RuntimeException;

/**
 * The file manager won't do that (#6116). The message is shown to the admin.
 */
class FileRefused extends RuntimeException {}
