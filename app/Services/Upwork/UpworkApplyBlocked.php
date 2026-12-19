<?php

namespace App\Services\Upwork;

use RuntimeException;

/**
 * Apply cannot go ahead; the message says why and is safe to show.
 */
class UpworkApplyBlocked extends RuntimeException {}
