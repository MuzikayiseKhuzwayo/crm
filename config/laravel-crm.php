<?php

return [

    /*
    |--------------------------------------------------------------------------
    | CRM Owner
    |--------------------------------------------------------------------------
    |
    | This value relates to the primary owner for the crm. It must be set as
    | the email address for the user registered in the users table so that you
    | can access the crm initially. You will need to register this user after
    | the crm is installed if not already.
    |
    */

    'crm_owner' => env('LARAVEL_CRM_OWNER', ''),

    /*
    |--------------------------------------------------------------------------
    | Teams Support
    |--------------------------------------------------------------------------
    |
    | This value relates to the "teams" feature in Laravel Jetstream or Spark.
    | Only set this to true if you are using this feature as it will break
    | your installation if not. It basically allows you to run a multi-tenant
    | crm, and the teams can be different "accounts". You can switch between
    | different teams/accounts and have different users, contacts, leads, etc
    | in each account.
    |
    | PLEASE NOTE! This has nothing to do with the user teams feature within
    | the crm itself, which is simply a way of grouping users within the crm.
    |
    | For Jetstream see https://jetstream.laravel.com/2.x/features/teams.html
    |
    | For Spark Classic see https://spark-classic.laravel.com/docs/11.0/teams
    |
    | IMPORTANT! This package uses the Spatie Permissions package which as of
    | version 5 supports teams. PLease check you have version 5 or higher
    | installed and follow this additional step when installing the package:
    | https://spatie.be/docs/laravel-permission/v5/basic-usage/teams-permissions
    |
    */

    'teams' => env('LARAVEL_CRM_TEAMS', false),

    /*
    |--------------------------------------------------------------------------
    | Host Team Model
    |--------------------------------------------------------------------------
    |
    | The Eloquent model in the host application that represents a team the
    | user can switch to (typically Jetstream or a starter kit's App\Models\Team).
    | When set, the "+ New team" link in the CRM header uses this model to
    | create the team, then switches the user's current team to it.
    | Leave null to auto-detect via the user's ownedTeams() relationship.
    |
    */

    'host_team_model' => env('LARAVEL_CRM_HOST_TEAM_MODEL'),

    /*
    |--------------------------------------------------------------------------
    | Default Settings
    |--------------------------------------------------------------------------
    |
    | These are some default settings. They are also used each time a user
    | creates a new team when team support is enabled above.
    |
    */

    'currency' => env('LARAVEL_CRM_CURRENCY', 'ZAR'),

    'country' => env('LARAVEL_CRM_COUNTRY', 'South Africa'),

    'language' => env('LARAVEL_CRM_LANGUAGE', 'english'),

    'timezone' => env('LARAVEL_CRM_TIMEZONE', 'Africa/Johannesburg'),

    'date_format' => env('LARAVEL_CRM_DATE_FORMAT', 'Y-m-d'),

    'time_format' => env('LARAVEL_CRM_TIME_FORMAT', 'g:i A'),

    'tax_name' => env('LARAVEL_CRM_TAX_NAME', 'Techfusion Automata'),

    'tax_rate' => env('LARAVEL_CRM_TAX_RATE', 14),

    /*
    |--------------------------------------------------------------------------
    | Route Subdomain
    |--------------------------------------------------------------------------
    |
    | This value is used to define whether you wish to use the crm on a subdomain
    |
    | eg. https://subdomain.yourdomain.com
    |
    |
    */

    'route_subdomain' => env('LARAVEL_CRM_ROUTE_SUBDOMAIN', null),

    /*
    |--------------------------------------------------------------------------
    | Route Prefix
    |--------------------------------------------------------------------------
    |
    | This value is used to define whether you wish to use the crm in a
    | subfolder on your domain or just in the main directory. You can change
    | this value to anything you wish or simply set to blank.
    |
    | eg. https://yourdomain.com/crm or https://yourdomain.com
    |
    | Tip: You would use a subfolder if you are using this crm within a
    | current Laravel project that might be an entire application with routes
    | controllers, models, views, etc.
    |
    */

    'route_prefix' => env('LARAVEL_CRM_ROUTE_PREFIX', 'crm'),

    /*
    |--------------------------------------------------------------------------
    | Route Middleware
    |--------------------------------------------------------------------------
    |
    | For any custom middleware you have developed to be added to the crm routes
    |
    */

    'route_middleware' => [],

    /*
    |--------------------------------------------------------------------------
    | Database Table Prefix
    |--------------------------------------------------------------------------
    |
    | The crm tables will be prefixed with this value. It is optional but if you
    | are installing the crm into a current Laravel project it is best to leave
    | as the default "crm" to avoid any possible table name conflicts.
    |
    */

    'db_table_prefix' => env('LARAVEL_CRM_DB_TABLE_PREFIX', 'crm_'),

    /*
    |--------------------------------------------------------------------------
    | Database Table Field Encryption
    |--------------------------------------------------------------------------
    |
    | This is a security feature that will encrypt personal information in
    | certain database table fields as an added layer of privacy protection.
    |
    */

    'encrypt_db_fields' => env('LARAVEL_CRM_ENCRYPT_DB_FIELDS', false),

    /*
    |--------------------------------------------------------------------------
    | Front-end / User Interface
    |--------------------------------------------------------------------------
    |
    | The crm packages comes with a ready to go user interface. If you want to
    | build your own it is recommended to disable this to avoid any conflicts
    | or users coming across the default views. This works by not allowing
    | anything that hits the "laravel-crm" route prefix to load, which also
    | will override the route_prefix you set above.
    |
    */

    'user_interface' => env('LARAVEL_CRM_USER_INTERFACE', true),

    /*
    |--------------------------------------------------------------------------
    | Optional Modules
    |--------------------------------------------------------------------------
    |
    | Some of the features of the CRM package be disabled by removing them here
    | if they are not necessary for the business. An example of the deliveries
    | model which would not be useful if you sell digital only products or
    | services.
    |
    | Modules: "leads", "deals", "quotes", "orders", "invoices", "deliveries"
    |
    */

    'modules' => [
        'leads',
        'deals',
        'quotes',
        'orders',
        'invoices',
        'deliveries',
        'purchase-orders',
        'teams',
        'chat',
        'email-marketing',
        'sms-marketing',
        'features',
        'monitoring',
    ],

    /*
    |--------------------------------------------------------------------------
    | Monitoring
    |--------------------------------------------------------------------------
    |
    | Defaults for the uptime / SSL monitoring module. These values are used
    | by the MonitorService when creating monitors without explicit values and
    | by the MonitorCheckService / RunMonitorCheck job when scheduling and
    | evaluating checks.
    |
    */

    'monitoring' => [
        'default_frequency_minutes' => env('LARAVEL_CRM_MONITORING_DEFAULT_FREQUENCY_MINUTES', 5),
        'default_ssl_days_before_expiry_alert' => env('LARAVEL_CRM_MONITORING_DEFAULT_SSL_DAYS_BEFORE_EXPIRY_ALERT', 14),
        'request_timeout_seconds' => env('LARAVEL_CRM_MONITORING_REQUEST_TIMEOUT_SECONDS', 15),
        'ssl_recheck_hours' => env('LARAVEL_CRM_MONITORING_SSL_RECHECK_HOURS', 12),
        'max_response_bytes' => env('LARAVEL_CRM_MONITORING_MAX_RESPONSE_BYTES', 5 * 1024 * 1024),

        // Set true to allow monitors to target loopback / private / reserved
        // addresses. Off by default to mitigate SSRF from any admin who can
        // create monitors.
        'allow_private_targets' => env('LARAVEL_CRM_MONITORING_ALLOW_PRIVATE_TARGETS', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Portal
    |--------------------------------------------------------------------------
    |
    | Settings for the public-facing portal (feature board, signed quote /
    | invoice / purchase-order links).
    |
    | `team_id` is optional. Under multi-tenant `teams` mode every team has
    | its own public board at /p/features/team/{id}, and the bare /p/features
    | resolves the board from the URL, the session, the signed-in user's
    | current team, or — on an install where only one team has a board — that
    | team. Set `team_id` only to pin the portal to a single team and 404
    | everything outside it. When teams mode is off it is ignored.
    |
    | `allow_registration` opts the host application into letting anonymous
    | visitors create user accounts via /p/register. Off by default: enabling
    | it writes rows to the host app's users table and dispatches Laravel's
    | Registered event for each signup.
    |
    */

    'portal' => [
        'allow_registration' => env('LARAVEL_CRM_PORTAL_ALLOW_REGISTRATION', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | API
    |--------------------------------------------------------------------------
    |
    | Settings for the REST API V2. `token_attempts_per_account` and
    | `token_attempts_decay_seconds` together throttle the POST /api/crm/v2
    | /auth/token endpoint per email address, on top of the IP-keyed
    | throttle:6,1 limiter. Defaults to 5 failed attempts per 10 minutes.
    |
    */

    'api' => [
        'token_attempts_per_account' => env('LARAVEL_CRM_API_TOKEN_ATTEMPTS_PER_ACCOUNT', 5),
        'token_attempts_decay_seconds' => env('LARAVEL_CRM_API_TOKEN_ATTEMPTS_DECAY_SECONDS', 600),
        'allow_chrome_extensions' => env('LARAVEL_CRM_API_ALLOW_CHROME_EXTENSIONS', true),
        'allowed_extension_ids' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('LARAVEL_CRM_API_ALLOWED_EXTENSION_IDS', ''))
        ))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Features
    |--------------------------------------------------------------------------
    |
    | Settings for the public feature board. `view_dedup_minutes` controls how
    | long a single visitor (matched by authenticated user, or hashed IP for
    | anonymous viewers) is treated as the same view before another GET to the
    | public feature page records an additional FeatureView row. Set to 0 to
    | record every request.
    |
    */

    'features' => [
        'view_dedup_minutes' => env('LARAVEL_CRM_FEATURES_VIEW_DEDUP_MINUTES', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Update Notifications
    |--------------------------------------------------------------------------
    |
    | Update this to false if you don't want to show any users that there are
    | package updates available.
    |
    */

    'update_notifications' => env('LARAVEL_CRM_UPDATE_NOTIFICATIONS', false),

    /*
    |--------------------------------------------------------------------------
    | Documentation URL
    |--------------------------------------------------------------------------
    |
    | Where the system check banner points users for release details. Override
    | this if you host your own documentation.
    |
    */

    'docs_url' => env('LARAVEL_CRM_DOCS_URL', 'https://techfusion-alchemy.xyz'),

    /*
    |--------------------------------------------------------------------------
    | Upgrade guide URL
    |--------------------------------------------------------------------------
    |
    | Where every "upgrade guide" link points — the updates page and the system
    | check banner. Separate from docs_url because that one answers "what is in
    | this release?" and this one answers "how do I install it?".
    |
    */

    'upgrade_guide_url' => env('LARAVEL_CRM_UPGRADE_GUIDE_URL', 'https://laravelcrm.com/docs/2.x/upgrading'),

    /*
    |--------------------------------------------------------------------------
    | Models with Global
    |--------------------------------------------------------------------------
    |
    | With multi-tenant support, you can have model rows that are global, using
    | a "global" column in the table. eg. settings
    |
    |
    */

    'model_with_global' => [
        'settings',
    ],

    /*
    |--------------------------------------------------------------------------
    | CRM Ambient Agent Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for the autonomous CRM agent (Gemini inference + Telegram gateway).
    |
    */

    'agent' => [
        'gemini_api_key' => env('GEMINI_API_KEY'),
        'gemini_model' => env('GEMINI_MODEL', 'gemini-2.5-flash'),
        'telegram_bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'telegram_admin_chat_id' => env('TELEGRAM_ADMIN_CHAT_ID'),
        'heartbeat_interval_minutes' => env('CRM_AGENT_HEARTBEAT_INTERVAL', 15),
        'stale_lead_days' => env('CRM_AGENT_STALE_LEAD_DAYS', 3),
        'default_proactivity_mode' => env('CRM_AGENT_PROACTIVITY_MODE', 'balanced'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Multi-Platform Outreach & Sovereign AI Provider
    |--------------------------------------------------------------------------
    |
    | Provider settings for self-hosted and cloud LLM inference (outreach
    | comment drafting, ICP scoring, reply triage). Defaults to `local_openai`
    | targeting dubstrata-llm.service on localhost with $0 token cost and no
    | API key required. Falls back deterministically when unreachable.
    |
    */

    'outreach_ai' => [
        'provider' => env('LARAVEL_CRM_OUTREACH_AI_PROVIDER', 'local_openai'),
        'api_key' => env('LARAVEL_CRM_OUTREACH_AI_API_KEY'),
        'model' => env('LARAVEL_CRM_OUTREACH_AI_MODEL', 'Qwen3-4B-Instruct-2507-Q4_0'),
        'base_url' => env('LARAVEL_CRM_OUTREACH_AI_BASE_URL', 'http://127.0.0.1:8080/v1'),
        'gemini_api_key' => env('LARAVEL_CRM_OUTREACH_GEMINI_API_KEY', env('GEMINI_API_KEY')),
        'gemini_model' => env('LARAVEL_CRM_OUTREACH_GEMINI_MODEL', env('GEMINI_MODEL', 'gemini-2.5-flash')),
        'timeout_seconds' => env('LARAVEL_CRM_OUTREACH_AI_TIMEOUT', 30),
        'reply_autonomy_mode' => env('LARAVEL_CRM_OUTREACH_REPLY_AUTONOMY_MODE', 'hitl'),
        'reply_confidence_threshold' => (float) env('LARAVEL_CRM_OUTREACH_REPLY_CONFIDENCE_THRESHOLD', 0.88),
        'reply_autonomy_unlock_rate' => (float) env('LARAVEL_CRM_OUTREACH_REPLY_AUTONOMY_UNLOCK_RATE', 0.95),
        'reply_booking_url' => env('LARAVEL_CRM_OUTREACH_BOOKING_URL', ''),
        'reply_knowledge_snippet' => env('LARAVEL_CRM_OUTREACH_KNOWLEDGE_SNIPPET', ''),
        'reply_max_age_hours' => (int) env('LARAVEL_CRM_OUTREACH_REPLY_MAX_AGE_HOURS', 24),
        'reply_queue' => env('LARAVEL_CRM_OUTREACH_REPLY_QUEUE', 'default'),
    ],

    'outreach_posts' => [
        'media_disk' => env('LARAVEL_CRM_OUTREACH_MEDIA_DISK', 'public'),
        'media_directory' => env('LARAVEL_CRM_OUTREACH_MEDIA_DIR', 'laravel-crm/outreach-posts'),
        'daily_limits' => [
            'linkedin' => (int) env('LARAVEL_CRM_DAILY_POST_LIMIT_LINKEDIN', 2),
            'skool' => (int) env('LARAVEL_CRM_DAILY_POST_LIMIT_SKOOL', 3),
            'x' => (int) env('LARAVEL_CRM_DAILY_POST_LIMIT_X', 10),
            'instagram' => (int) env('LARAVEL_CRM_DAILY_POST_LIMIT_INSTAGRAM', 2),
            'facebook' => (int) env('LARAVEL_CRM_DAILY_POST_LIMIT_FACEBOOK', 3),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Optional Peer-to-Peer Email Warmup
    |--------------------------------------------------------------------------
    |
    | When enabled, `laravelcrm:email-warmup-tick` pairs active warmup-enabled
    | mailboxes and sends low-volume check-in emails tagged with
    | `X-CRM-Warmup: 1`, strictly respecting each mailbox's warmup governor cap.
    |
    */

    'email_peer_warmup_enabled' => env('LARAVEL_CRM_EMAIL_PEER_WARMUP_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Pre-Call Show-Up & Indoctrination Sequence Engine
    |--------------------------------------------------------------------------
    |
    | Defaults for CRM-native 4-touchpoint pre-call comms (T-7d, T-24h,
    | Day-Of Morning, T-15m), optional PDF collateral attachment, sender
    | identity, and optional IMAP Sent folder archiving.
    |
    */

    'pre_call' => [
        'default_briefing_url' => env('LARAVEL_CRM_PRE_CALL_BRIEFING_URL', 'https://techfusion-ventures.xyz/briefing'),
        'default_pdf_path' => env('LARAVEL_CRM_PRE_CALL_PDF_PATH', ''),
        'default_timezone' => env('LARAVEL_CRM_PRE_CALL_TIMEZONE', 'Africa/Johannesburg'),
        'sender_name' => env('LARAVEL_CRM_PRE_CALL_SENDER_NAME', 'Muzikayise Khuzwayo'),
        'sender_short_name' => env('LARAVEL_CRM_PRE_CALL_SENDER_SHORT_NAME', 'Muzi'),
        'sender_title' => env('LARAVEL_CRM_PRE_CALL_SENDER_TITLE', 'Founder, Techfusion Automata'),
        'sender_email' => env('LARAVEL_CRM_PRE_CALL_SENDER_EMAIL', env('MAIL_FROM_ADDRESS', '')),
        'mailer' => env('LARAVEL_CRM_PRE_CALL_MAILER', null),
        'use_llm_context_polish' => (bool) env('LARAVEL_CRM_PRE_CALL_USE_LLM', false),
        'imap_archive_enabled' => (bool) env('LARAVEL_CRM_PRE_CALL_IMAP_ARCHIVE', false),
        'imap_host' => env('LARAVEL_CRM_PRE_CALL_IMAP_HOST', 'mail.privateemail.com'),
        'imap_port' => (int) env('LARAVEL_CRM_PRE_CALL_IMAP_PORT', 993),
        'imap_mailbox' => env('LARAVEL_CRM_PRE_CALL_IMAP_MAILBOX', 'Sent'),
        'imap_username' => env('LARAVEL_CRM_PRE_CALL_IMAP_USERNAME', env('MAIL_USERNAME', '')),
        'imap_password' => env('LARAVEL_CRM_PRE_CALL_IMAP_PASSWORD', env('MAIL_PASSWORD', '')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Historical Email (IMAP) Backfill Fallback Mailbox
    |--------------------------------------------------------------------------
    |
    | Optional fallback IMAP credentials used by `crm:backfill-email-history`
    | when no active EmailAccount record provides IMAP credentials.
    |
    */

    'email_backfill' => [
        'imap_host' => env('LARAVEL_CRM_EMAIL_BACKFILL_IMAP_HOST', env('LARAVEL_CRM_PRE_CALL_IMAP_HOST', '')),
        'imap_port' => (int) env('LARAVEL_CRM_EMAIL_BACKFILL_IMAP_PORT', env('LARAVEL_CRM_PRE_CALL_IMAP_PORT', 993)),
        'imap_encryption' => env('LARAVEL_CRM_EMAIL_BACKFILL_IMAP_ENCRYPTION', 'ssl'),
        'imap_username' => env('LARAVEL_CRM_EMAIL_BACKFILL_IMAP_USERNAME', env('LARAVEL_CRM_PRE_CALL_IMAP_USERNAME', '')),
        'imap_password' => env('LARAVEL_CRM_EMAIL_BACKFILL_IMAP_PASSWORD', env('LARAVEL_CRM_PRE_CALL_IMAP_PASSWORD', '')),
        'email' => env('LARAVEL_CRM_EMAIL_BACKFILL_EMAIL', env('LARAVEL_CRM_PRE_CALL_SENDER_EMAIL', '')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Unified Calendar Sync (CalDAV + ICS Feeds)
    |--------------------------------------------------------------------------
    |
    | Polls active Private Email / CalDAV mailboxes from `crm_email_accounts`
    | plus any configured ICS feed URLs (e.g. Google Calendar secret iCal URL)
    | and upserts external meetings into `crm_meetings` linked to Leads/People.
    |
    */

    'calendar_sync' => [
        'caldav_default_host' => env('LARAVEL_CRM_CALDAV_DEFAULT_HOST', 'https://dav.privateemail.com'),
        'ics_feeds' => env('LARAVEL_CRM_CALENDAR_ICS_FEEDS', ''),
        'lookback_days' => (int) env('LARAVEL_CRM_CALENDAR_LOOKBACK_DAYS', 1),
        'lookahead_days' => (int) env('LARAVEL_CRM_CALENDAR_LOOKAHEAD_DAYS', 60),
        'default_timezone' => env('LARAVEL_CRM_CALENDAR_TIMEZONE', 'Africa/Johannesburg'),
        'skip_routine_recurring' => (bool) env('LARAVEL_CRM_CALENDAR_SKIP_ROUTINE_RECURRING', true),
    ],

    'paypal' => [
        'mode' => env('PAYPAL_MODE', 'live'),
        'client_id' => env('PAYPAL_CLIENT_ID', ''),
        'client_secret' => env('PAYPAL_CLIENT_SECRET', ''),
        'webhook_id' => env('PAYPAL_WEBHOOK_ID', ''),
    ],

    'public_chat_enabled' => (bool) env('LARAVEL_CRM_PUBLIC_CHAT_ENABLED', false),

    'trustpilot_url' => env('LARAVEL_CRM_TRUSTPILOT_URL', 'https://www.trustpilot.com/evaluate/techfusion-alchemy.xyz'),

    'alchemy_ai' => [
        'provider' => env('ALCHEMY_AI_PROVIDER', 'cloudflare'),
        'writing_model' => env('ALCHEMY_AI_WRITING_MODEL', 'openai/gpt-4.1-mini'),
        'cloudflare' => [
            'account_id' => env('CLOUDFLARE_ACCOUNT_ID', ''),
            'api_token' => env('CLOUDFLARE_AI_API_TOKEN', ''),
            'model' => env('CLOUDFLARE_AI_MODEL', '@cf/meta/llama-3.3-70b-instruct-fp8-fast'),
            'fallback_model' => env('CLOUDFLARE_AI_FALLBACK_MODEL', '@cf/meta/llama-3.1-8b-instruct-fast'),
            'vision_model' => env('CLOUDFLARE_AI_VISION_MODEL', '@cf/meta/llama-4-scout-17b-16e-instruct'),
            'timeout' => (int) env('CLOUDFLARE_AI_TIMEOUT', 30),
        ],
        'openrouter' => [
            'api_key' => env('OPENROUTER_API_KEY', ''),
            'base_url' => env('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'),
            'model' => env('OPENROUTER_MODEL', 'openrouter/free'),
            'vision_model' => env('OPENROUTER_VISION_MODEL', 'nvidia/nemotron-3.5-super-vl:free'),
            'fallback_models' => env('OPENROUTER_FALLBACK_MODELS', 'nvidia/nemotron-3.5-lightning:free,nvidia/nemotron-3.5-super-vl:free,google/gemma-4-26b-a4b-it:free'),
            'timeout' => (int) env('OPENROUTER_TIMEOUT', 30),
            'site_url' => env('OPENROUTER_SITE_URL', env('APP_URL', 'https://engine.techfusion-alchemy.xyz')),
            'app_name' => env('OPENROUTER_APP_NAME', env('APP_NAME', 'Alchemy')),
        ],
    ],

    'email_warmup_seed_pool' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('LARAVEL_CRM_EMAIL_WARMUP_SEED_POOL', ''))
    ))),

    'treg' => [
        'base_url' => env('TREG_BASE_URL', 'https://treg.to'),
        'token' => env('TREG_TOKEN', ''),
        'max_cost_usd' => (string) env('TREG_MAX_COST_USD', '0.02'),
        'timeout' => (int) env('TREG_TIMEOUT', 25),
        'reddit_endpoint' => env('TREG_REDDIT_ENDPOINT', 'treg.reddit.search.posts'),
        'x_endpoint' => env('TREG_X_ENDPOINT', 'treg.x.search.posts'),
        'facebook_endpoint' => env('TREG_FACEBOOK_ENDPOINT', 'justoneapi.facebook-search-post-v1'),
        'instagram_endpoint' => env('TREG_INSTAGRAM_ENDPOINT', 'treg.instagram.hashtag.posts'),
        'instagram_user_posts_endpoint' => env('TREG_INSTAGRAM_USER_POSTS_ENDPOINT', 'treg.instagram.user.posts'),
        'instagram_post_comments_endpoint' => env('TREG_INSTAGRAM_POST_COMMENTS_ENDPOINT', 'treg.instagram.post.comments'),
        'instagram_max_comment_calls_per_run' => (int) env('TREG_INSTAGRAM_MAX_COMMENT_CALLS_PER_RUN', 5),
        'serp_endpoint' => env('TREG_SERP_ENDPOINT', 'treg.google.serp.organic'),
        'linkedin_profile_endpoint' => env('TREG_LINKEDIN_PROFILE_ENDPOINT', 'treg.linkedin.user.profile'),
        'x_profile_endpoint' => env('TREG_X_PROFILE_ENDPOINT', 'treg.x.user.profile'),
        'instagram_profile_endpoint' => env('TREG_INSTAGRAM_PROFILE_ENDPOINT', 'treg.instagram.user.profile'),
        'facebook_profile_endpoint' => env('TREG_FACEBOOK_PROFILE_ENDPOINT', 'treg.facebook.user.profile'),
        'reddit_profile_endpoint' => env('TREG_REDDIT_PROFILE_ENDPOINT', 'tikhub.x.reddit-app-fetch-user-profile'),
        'profile_audit_cache_days' => (int) env('TREG_PROFILE_AUDIT_CACHE_DAYS', 7),
    ],

    'opportunities' => [
        'serper_api_key' => env('SERPER_API_KEY', ''),
        'auto_discover_enabled' => (bool) env('OPPORTUNITIES_AUTO_DISCOVER_ENABLED', true),
        'auto_discover_interval_hours' => (int) env('OPPORTUNITIES_AUTO_DISCOVER_INTERVAL_HOURS', 6),
        'auto_discover_max_per_source' => (int) env('OPPORTUNITIES_AUTO_DISCOVER_MAX_PER_SOURCE', 5),
        'auto_discover_min_intent' => (int) env('OPPORTUNITIES_AUTO_DISCOVER_MIN_INTENT', 55),
        'auto_discover_keywords_per_run' => (int) env('OPPORTUNITIES_AUTO_DISCOVER_KEYWORDS_PER_RUN', 2),
        'max_post_age_days' => (int) env('LARAVEL_CRM_OPPORTUNITIES_MAX_AGE_DAYS', 7),
        'reddit_prune_days' => (int) env('LARAVEL_CRM_OPPORTUNITIES_REDDIT_PRUNE_DAYS', 14),
        'reddit_client_id' => env('REDDIT_CLIENT_ID', ''),
        'reddit_client_secret' => env('REDDIT_CLIENT_SECRET', ''),
        'reddit_user_agent' => env('REDDIT_USER_AGENT', 'AlchemyCRM/1.0 (+https://techfusion-alchemy.xyz)'),
        'reject_undated_serp' => (bool) env('LARAVEL_CRM_OPPORTUNITIES_REJECT_UNDATED_SERP', true),
        'daily_discovery_limits' => [
            'ignition' => (int) env('OPPORTUNITIES_DAILY_LIMIT_IGNITION', 5),
            'velocity' => (int) env('OPPORTUNITIES_DAILY_LIMIT_VELOCITY', 25),
            'scale' => null,
        ],
    ],

    'discovery' => [
        'auto_sweep_on_onboarding' => (bool) env('LARAVEL_CRM_DISCOVERY_AUTO_SWEEP_ON_ONBOARDING', true),
        'auto_promote_leads' => (bool) env('LARAVEL_CRM_DISCOVERY_AUTO_PROMOTE_LEADS', true),
        'auto_promote_min_confidence' => (float) env('LARAVEL_CRM_DISCOVERY_AUTO_PROMOTE_MIN_CONFIDENCE', 0.75),
        'auto_ignore_noise' => (bool) env('LARAVEL_CRM_DISCOVERY_AUTO_IGNORE_NOISE', true),
        'auto_ignore_min_confidence' => (float) env('LARAVEL_CRM_DISCOVERY_AUTO_IGNORE_MIN_CONFIDENCE', 0.85),
    ],

    'digests' => [
        'alerts_enabled' => (bool) env('LARAVEL_CRM_ALERT_DIGEST_ENABLED', true),
        'alerts_send_hour' => (int) env('LARAVEL_CRM_ALERT_DIGEST_HOUR', 8),
        'alerts_window_hours' => (int) env('LARAVEL_CRM_ALERT_DIGEST_WINDOW_HOURS', 6),
        'alerts_max_items' => (int) env('LARAVEL_CRM_ALERT_DIGEST_MAX_ITEMS', 50),
        'aggregate_reminders' => (bool) env('LARAVEL_CRM_ALERT_DIGEST_REMINDERS', true),
        'aggregate_monitors' => (bool) env('LARAVEL_CRM_ALERT_DIGEST_MONITORS', true),
        'opportunities_enabled' => (bool) env('LARAVEL_CRM_OPPORTUNITY_DIGEST_ENABLED', true),
        'opportunities_send_hour' => (int) env('LARAVEL_CRM_OPPORTUNITY_DIGEST_HOUR', 8),
        'opportunities_window_hours' => (int) env('LARAVEL_CRM_OPPORTUNITY_DIGEST_WINDOW_HOURS', 4),
        'opportunities_max_items' => (int) env('LARAVEL_CRM_OPPORTUNITY_DIGEST_MAX_ITEMS', 10),
        'opportunities_min_intent' => (int) env('LARAVEL_CRM_OPPORTUNITY_DIGEST_MIN_INTENT', 55),
    ],

    'meeting_ingest' => [
        'secret' => env('LARAVEL_CRM_MEETING_INGEST_SECRET', ''),
        'domain' => env('LARAVEL_CRM_MEETING_INGEST_DOMAIN', 'ingest.techfusion-alchemy.xyz'),
        'local_prefix' => env('LARAVEL_CRM_MEETING_INGEST_PREFIX', 'notes'),
        'hmac_window_seconds' => (int) env('LARAVEL_CRM_MEETING_INGEST_HMAC_WINDOW', 300),
    ],

    'whop' => [
        'provision_secret' => env('LARAVEL_CRM_WHOP_PROVISION_SECRET', ''),
        'checkout_urls' => [
            'velocity_upgrade' => env('LARAVEL_CRM_WHOP_VELOCITY_URL', 'https://whop.com/checkout/plan_gc19aGxaIXqGL'),
            'scale_upgrade' => env('LARAVEL_CRM_WHOP_SCALE_URL', ''),
            'enterprise_addon' => env('LARAVEL_CRM_WHOP_ENTERPRISE_ADDON_URL', ''),
            'seat_addon' => env('LARAVEL_CRM_WHOP_SEAT_ADDON_URL', ''),
        ],
        'enterprise_addon_plan_id' => env('LARAVEL_CRM_WHOP_ENTERPRISE_ADDON_PLAN_ID', ''),
        'seat_addon_plan_id' => env('LARAVEL_CRM_WHOP_SEAT_ADDON_PLAN_ID', ''),
        'addons' => [
            // Map additional Whop plan IDs to add-on packs:
            // 'plan_xxx' => ['type' => 'enterprise_slot', 'quantity' => 1],
            // 'plan_yyy' => ['type' => 'seat_pack', 'quantity' => 2],
        ],
        'plans' => [
            'plan_WTL7ZFV6KtF6C' => [
                'tier' => 'ignition',
                'is_test' => true,
                'max_seats' => 2,
                'max_mailboxes' => 5,
                'max_linkedin_seats' => 1,
            ],
            'plan_aCkqIRlAT9yZA' => [
                'tier' => 'ignition',
                'is_test' => false,
                'max_seats' => 2,
                'max_mailboxes' => 5,
                'max_linkedin_seats' => 1,
            ],
            'plan_esCvHybdBPa0P' => [
                'tier' => 'ignition',
                'is_test' => false,
                'max_seats' => 2,
                'max_mailboxes' => 5,
                'max_linkedin_seats' => 1,
            ],
            'plan_gc19aGxaIXqGL' => [
                'tier' => 'velocity',
                'is_test' => false,
                'max_seats' => 8,
                'max_mailboxes' => 25,
                'max_linkedin_seats' => 5,
            ],
            'plan_U7KTyIjFjqCGz' => [
                'tier' => 'velocity',
                'is_test' => false,
                'max_seats' => 8,
                'max_mailboxes' => 25,
                'max_linkedin_seats' => 5,
            ],
        ],
    ],

];
