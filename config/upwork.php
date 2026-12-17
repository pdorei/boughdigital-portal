<?php

/*
| Upwork proposal automation. Laravel never calls Upwork. Claude cloud
| scheduled tasks ("routines") do the Upwork work with Claude's own Upwork
| connector and report back through the /mcp/upwork endpoint. Laravel fires
| those tasks, keeps the data, applies the rules and runs the review UI.
|
| The task fire URLs and tokens are entered in Admin > Connections and stored
| encrypted in platform_integrations, never in this file or the environment.
*/
return [

    'job_url' => 'https://www.upwork.com/jobs/',

    // Claude Code routine "fire" API. Fire URLs are only accepted on this
    // host, so a saved URL can never send a routine token anywhere else.
    'routines' => [
        'base_url' => 'https://api.anthropic.com/v1/claude_code/routines',
        'beta' => 'experimental-cc-routine-2026-04-01',
        'timeout' => 30,
    ],

    // Discovery: minimum interval between fired runs, when an open run blocks
    // a new one, and when an open run is given up as timed out.
    'discovery' => [
        'min_interval_minutes' => 30,
        'open_run_blocks_minutes' => 30,
        'timeout_minutes' => 45,
        'seen_days' => 7,
        'max_jobs_per_call' => 100,
    ],

    // Submitting an approved proposal through the apply task.
    'submission' => [
        'token_minutes' => 20,
        // A report for an expired token is still accepted for this long, so a
        // late but real result is never lost (the token stays single-use).
        'late_report_minutes' => 120,
        'freelancer_name' => 'Robert Reeve',
    ],

    // Business timezone for "today" (Connects cap, overview counts).
    'timezone' => env('UPWORK_TIMEZONE', 'Australia/Sydney'),

    'queue' => env('UPWORK_QUEUE', 'upwork'),
];
