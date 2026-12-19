<?php

namespace App\Services\Upwork\Client;

/**
 * The daily Upwork API budget is used up (or discovery's share of it). No
 * request was sent. Callers stop instead of trying the next call.
 */
class UpworkBudgetExceededException extends UpworkApiException {}
