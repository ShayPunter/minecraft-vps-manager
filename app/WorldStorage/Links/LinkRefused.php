<?php

namespace App\WorldStorage\Links;

use RuntimeException;

/** A link import (#6094) that can't go ahead. The message is safe to show the admin. */
class LinkRefused extends RuntimeException {}
