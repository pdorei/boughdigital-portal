<?php

/*
| Upwork proposal automation. Only Upwork's official GraphQL API with OAuth2 is
| used: no scraping and no browser automation. A proposal is only submitted
| when a person confirms it (Apply), and only when that is switched on.
|
| The Upwork API key (client ID and secret) is entered on Admin > Connections
| and stored encrypted in platform_integrations, never in the environment.
| The connected account's tokens are stored there too.
|
| GraphQL field names are cited from Upwork's GraphQL docs, saved outside the
| repository as upwork-docs/upwork-graphql-docs.html (see docs/integrations.md).
*/
return [

    // "graphql" calls the real API; "fake" reads fixtures. Required in
    // production: an unset driver fails loudly there instead of silently
    // using fixtures (see UpworkDriver). Outside production it defaults to fake.
    'driver' => env('UPWORK_DRIVER'),

    'redirect_uri' => env('UPWORK_REDIRECT_URI'),

    // docs: upwork-graphql-docs.html:1686 (authorize), :1725 (token)
    'authorize_url' => 'https://www.upwork.com/ab/account-security/oauth2/authorize',
    'token_url' => 'https://www.upwork.com/api/v3/oauth2/token',
    'graphql_url' => 'https://api.upwork.com/graphql',
    'job_url' => 'https://www.upwork.com/jobs/',

    'fixtures_path' => database_path('fixtures/upwork/jobs.json'),

    'timeout' => 30,

    // Each search call counts towards Upwork's limits; a run stops at this cap.
    'max_api_calls_per_run' => (int) env('UPWORK_MAX_API_CALLS_PER_RUN', 60),

    // Pages of 50 jobs read for one search. The next page is only read while its
    // jobs can still be new enough, and every page is one counted call.
    'max_pages_per_search' => 3,

    // Daily budget for every Upwork HTTP call (business day, see timezone).
    // Discovery (searches and job details) stops at discovery_daily_calls so
    // the rest stays free for token refreshes, tests, checks and Apply.
    'budget' => [
        'daily_calls' => 500,
        'discovery_daily_calls' => 450,
        // Reading replies, outcomes and contracts (part of the 450, see UpworkCapabilities).
        'activity_daily_calls' => 60,
    ],

    // Reading what happens after a proposal was sent. Off by default. Set one
    // to true only after Upwork approved the permission for the API key; the
    // schema check and the access check must then pass as well. Never sends.
    'reads' => [
        'messages' => filter_var(env('UPWORK_READ_MESSAGES', false), FILTER_VALIDATE_BOOLEAN),
        'outcomes' => filter_var(env('UPWORK_READ_OUTCOMES', false), FILTER_VALIDATE_BOOLEAN),
        'contracts' => filter_var(env('UPWORK_READ_CONTRACTS', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // After Upwork answers with a rate limit, no call is made for this long
    // (docs: upwork-graphql-docs.html:1538, HTTP 429). Nothing is retried.
    'rate_limit_cooldown_minutes' => 60,

    // Automatic (scheduled) checking is off. While false the scheduler never
    // starts a search and the page cannot switch it on; jobs are found with
    // "Check for new jobs". Set it only after Upwork approved regular checks.
    'automatic_checking' => filter_var(env('UPWORK_AUTOMATIC_CHECKING', false), FILTER_VALIDATE_BOOLEAN),

    // Manual "Check for new jobs".
    'manual_check' => [
        'min_minutes_between' => 5,
        // A queued check nobody picked up after this long means the queue
        // worker (cron) is not running.
        'worker_stalled_after_seconds' => 120,
        // Estimated job-details calls per search when there is no history yet.
        'default_details_per_search' => 2,
        'max_details_per_search' => 5,
    ],

    // Shortest allowed gap between scheduled discovery runs.
    'min_run_interval_minutes' => 60,

    // A schema check (and the freelancer identity used by Apply) is reused for
    // this long; Upwork's terms do not allow caching API data for longer.
    'schema_check_ttl_hours' => 24,

    // The schema check asks one type per request. The pause keeps it below
    // Upwork's 300 requests a minute (docs: upwork-graphql-docs.html:1538).
    'schema_check' => ['pause_ms' => 300],

    // Contact details are stripped from proposal text before it is saved or
    // sent. Links to allowed domains stay; our own domains are always removed.
    'contact_sanitizer' => [
        'allowed_domains' => ['upwork.com'],
        'own_domains' => ['boughdigital.com', 'boughdigital.com.au'],
    ],

    // Business timezone for "today" (API budget, Connects cap, overview counts).
    'timezone' => env('UPWORK_TIMEZONE', 'Australia/Sydney'),

    'queue' => env('UPWORK_QUEUE', 'upwork'),
];
