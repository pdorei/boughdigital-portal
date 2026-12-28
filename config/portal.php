<?php

return [
    /*
    | dry_run: client and prospect emails are recorded as simulated and nothing
    | leaves the portal. mail: they are sent with the configured mailer. gmail:
    | they are sent from the connected Google mailbox. Turn either on only after
    | the sending account has been approved.
    */
    'outbound_mail' => env('PORTAL_OUTBOUND_MAIL', 'dry_run'),

    /*
    | Saving email addresses found on websites. Off, and it stays off until legal
    | approval is confirmed. App\Services\Web\WebsiteReader is the only place that
    | looks for one. Contact pages and addresses people enter or import are not affected.
    */
    'collect_website_emails' => (bool) env('PORTAL_COLLECT_WEBSITE_EMAILS', false),

    'sender' => [
        'name' => env('PORTAL_SENDER_NAME', 'Bough Digital'),
        // Commercial email must carry a postal address (Spam Act, CAN-SPAM).
        'address' => env('PORTAL_SENDER_ADDRESS'),
    ],

    // Served in this order when one worker does everything. Upwork has its own queue (config/upwork.php).
    'queues' => ['default', 'outreach', 'ai', 'reports', 'connectors'],

    /*
    | Editing a piece with several people needs the server in collaboration/.
    | Without both values the editor saves for one person at a time.
    */
    'collaboration' => [
        'url' => env('COLLABORATION_URL'),
        'secret' => env('COLLABORATION_SECRET'),
    ],

    'margin_percent' => 35,
    'word_tolerance_percent' => 5,
    'quiz_pass_percent' => 80,
    // A writer's average over 90 days against the 90 days before.
    'writer_score_drop' => 5,
    // How long single MCP calls stay on the list. Tokens themselves live 180 days at most.
    'mcp_log_days' => 180,
    'survey_months' => 6,
    'invoice_terms_days' => 7,
    // Next month's invoices are prepared as drafts from this day on. Zero switches that off.
    'invoice_draft_day' => 25,
    // The day in the next month writers are paid. Nothing is paid by the portal.
    'pay_run_day' => 0,
    'invoice_reminder_days' => [7, 14, 21],

    // Retainers below the first figure are weekly, up to the second daily with a weekly summary, above it daily.
    'keyword_cadence' => ['weekly_below' => 1500, 'daily_above' => 4000],

    // Used to size a planned month: how many words one planned piece is expected to have.
    'planned_piece_words' => 1000,

    // A published piece that is online longer than this and has fewer views is listed as weak.
    'weak_piece_days' => 30,
    'weak_piece_views' => 100,

    // Meta publishes no limit for Facebook posts; this is the length its editor is widely reported to accept.
    'facebook_post_characters' => 63206,

    // How many words a writer finishes in an hour. Only used to estimate the hours a writer has left.
    'writer_words_per_hour' => 300,

    /*
    | Semrush: figures for leads, keyword positions and gaps. Without a key they
    | come from imported files. The limit stops automatic use for the month.
    */
    // Weekly exchange rates come from Xero once it is connected. "ecb" fills in what Xero does not have from the European Central Bank.
    'fx' => ['source' => env('PORTAL_FX_SOURCE'), 'timezone' => 'Australia/Sydney'],

    // A search figure that moved this much in a month is marked in the monthly comparison.
    'snapshot_change_percent' => 20,

    'semrush' => [
        'key' => env('SEMRUSH_API_KEY'),
        'database' => env('SEMRUSH_DATABASE', 'au'),
        'monthly_units' => (int) env('SEMRUSH_MONTHLY_UNITS', 100000),
    ],

    // Optional copies of portal notifications to one Slack channel. Each person switches their own copies on.
    'slack' => ['webhook' => env('PORTAL_SLACK_WEBHOOK_URL')],

    'satisfaction_weights' => ['nps' => 35, 'tone' => 25, 'on_time' => 25, 'performance' => 15],

    'sales' => ['daily_limit' => 45, 'daily_limits' => [40, 50], 'weekends' => true, 'window' => ['07:30', '21:00'], 'gap_minutes' => [3, 30]],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        // Only accounts from this Workspace domain may sign in.
        'domain' => env('GOOGLE_WORKSPACE_DOMAIN'),
    ],

    /*
    | Outside accounts connected in Admin > Connections. Keys and tokens are
    | entered there, never here. Scopes can be narrowed when a provider only
    | approves part of them; the portal then hides what it may not do.
    */
    'connectors' => [
        'google' => [
            // The shared account that owns every document and sends every email. The portal warns when another one is connected.
            'account' => env('PORTAL_GOOGLE_ACCOUNT', 'marketing@boughdigital.com'),
            'authorize_url' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_url' => 'https://oauth2.googleapis.com/token',
            'scopes' => env('PORTAL_GOOGLE_SCOPES', 'openid email https://www.googleapis.com/auth/gmail.send https://www.googleapis.com/auth/gmail.readonly https://www.googleapis.com/auth/drive.file https://www.googleapis.com/auth/spreadsheets https://www.googleapis.com/auth/analytics.readonly https://www.googleapis.com/auth/webmasters.readonly https://www.googleapis.com/auth/business.manage'),
        ],
        'xero' => [
            'authorize_url' => 'https://login.xero.com/identity/connect/authorize',
            'token_url' => 'https://identity.xero.com/connect/token',
            // Xero gives newer apps narrower scopes; check the list of the app before connecting.
            'scopes' => env('PORTAL_XERO_SCOPES', 'openid profile email offline_access accounting.transactions accounting.contacts'),
        ],
        'whatsapp' => ['version' => env('PORTAL_WHATSAPP_VERSION', 'v27.0')],
    ],

    // Super Admins and workspace Admins must use two-factor. Admins from before this rule get some days to set it up.
    'require_two_factor' => (bool) env('PORTAL_REQUIRE_TWO_FACTOR', true),
    'two_factor_grace_days' => (int) env('PORTAL_TWO_FACTOR_GRACE_DAYS', 7),

    /*
    | False: no connection to an outside service may create, change, send or
    | publish anything there. Every such call checks this first.
    */
    'live_services' => (bool) env('PORTAL_LIVE_SERVICES', true),

    // True: the portal reaches nothing but this computer. For browser tests (App\Support\OfflineMode).
    'offline' => (bool) env('PORTAL_OFFLINE', false),

    /*
    | A staging copy never reaches a client, a prospect or an outside account.
    | These win over .env when APP_ENV=staging (App\Support\StagingSafety).
    | Add the switch of every new outside service here.
    */
    'staging_overrides' => [
        'portal.outbound_mail' => 'dry_run',
        'portal.live_services' => false,
        'portal.collect_website_emails' => false,
        'portal.slack.webhook' => null,
        'upwork.driver' => 'fake',
    ],
    // Mail programs that only show mail and never pass it on. Staging may use these, and nothing else.
    'mail_catchers' => ['127.0.0.1', 'localhost', '::1', 'mailpit'],

    // On staging: what production uses, so portal:check-config can refuse to share it. Names only, no secrets.
    'production_names' => [
        'host' => env('PORTAL_PRODUCTION_HOST'),
        'database' => env('PORTAL_PRODUCTION_DATABASE'),
        'redis_prefix' => env('PORTAL_PRODUCTION_REDIS_PREFIX'),
        'bucket' => env('PORTAL_PRODUCTION_BUCKET'),
    ],
];
