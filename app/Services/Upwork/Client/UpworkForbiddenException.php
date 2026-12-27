<?php

namespace App\Services\Upwork\Client;

/** Upwork knows the token but refuses this request. For a job search that means connecting again; for an extra read only that read is off. */
class UpworkForbiddenException extends UpworkAuthenticationException {}
