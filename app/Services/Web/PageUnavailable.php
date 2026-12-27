<?php

namespace App\Services\Web;

use RuntimeException;

/** The message is written for the person who asked for the page. */
class PageUnavailable extends RuntimeException {}
