<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Application Version
    |--------------------------------------------------------------------------
    |
    | Current version of NetSendo application. This is used for version
    | checking and update notifications. DO NOT modify this value manually.
    |
    */

    'version' => '2.18.0',

    /*
    |--------------------------------------------------------------------------
    | AI: ChatGPT plan
    |--------------------------------------------------------------------------
    |
    | The "openai_chatgpt" AI provider: an administrator connects a ChatGPT plan
    | by signing in with a one-time code, so no API key is needed. Switched off,
    | the provider is not offered and a connected plan is not used.
    |
    */

    'ai' => [
        'chatgpt_plan' => [
            'enabled' => env('AI_CHATGPT_PLAN_ENABLED', true),
            'client_id' => 'app_EMoamEEZ73f0CkXaXp7hrann',
            'auth_url' => 'https://auth.openai.com',
            'device_page' => 'https://auth.openai.com/codex/device',
            'api_url' => 'https://chatgpt.com/backend-api/codex',
            'originator' => 'netsendo',
            // Query value of the model list; a lower one may hide newer models
            'client_version' => '99.0.0',
            'reasoning_effort' => 'low',
            'instructions' => 'You are NetSendo Brain, the assistant of a marketing and CRM application.',
            // Seconds: the longest silence, the longest answer in one piece, the longest live one.
            // The first two stay below the 300 after which the web server gives a page up.
            'request_timeout' => 240,
            'request_deadline' => 280,
            'stream_deadline' => 600,
            'renew_before_seconds' => 300,
            // Wait after a usage limit when no reset time is given
            'limit_retry_minutes' => 15,
            'models' => [
                ['model_id' => 'gpt-6.3-astra', 'display_name' => 'GPT-6.3-Astra'],
                ['model_id' => 'gpt-6.2-sol', 'display_name' => 'GPT-6.2-Sol'],
                ['model_id' => 'gpt-6.1-terra', 'display_name' => 'GPT-6.1-Terra'],
                ['model_id' => 'gpt-6-luna', 'display_name' => 'GPT-6-Luna'],
                ['model_id' => 'gpt-5.6-luna', 'display_name' => 'GPT-5.6-Luna'],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | GitHub Repository
    |--------------------------------------------------------------------------
    |
    | GitHub repository for checking available updates.
    |
    */

    'github_repo' => 'NetSendo/NetSendo',
    'github_releases_url' => 'https://github.com/NetSendo/NetSendo/releases',

    /*
    |--------------------------------------------------------------------------
    | License Webhooks
    |--------------------------------------------------------------------------
    |
    | Webhook URLs for license operations. These endpoints handle license
    | requests and validation through the external license server.
    |
    */

    'license_webhook_url' => 'https://a.gregciupek.com/webhook/ddae7ce5-2a11-40f1-aa03-5da2e294777d',

    /*
    |--------------------------------------------------------------------------
    | Stripe Payment Link
    |--------------------------------------------------------------------------
    |
    | Payment link for GOLD subscription ($97/month).
    | Set to null when not yet available.
    |
    */

    // NetSendo store: the licence page sells GOLD there and activates the bought key here
    // automatically (App\Services\GoldPurchaseService). Empty value hides the purchase.
    'store_url' => env('NETSENDO_STORE_URL', 'https://netsendo.com'),

    // The "First Thousand" programme of the store: while the store says it is open, the panel
    // offers GOLD at this price instead of the regular one (App\Services\FirstThousandProgramme).
    // The day counts are used only when the store does not send its own.
    'first_thousand' => [
        'price' => 0,
        'trial_days' => 30,
        'review_days' => 3,
    ],

    // Sleeping NetSendo Cloud instance (its subscription has ended, the data is kept): only
    // unsubscribe links work, nothing is sent and every other page shows "instance asleep".
    // Set by the hosting provider; see App\Http\Middleware\DormantMode.
    'dormant' => (bool) env('NETSENDO_DORMANT', false),

    // How this installation runs: docker, cloud (NetSendo Cloud, set by the hosting provider)
    // or other. Unset: docker when /.dockerenv exists, else other. Used only by telemetry.
    'deployment' => env('NETSENDO_DEPLOYMENT'),

    // How long `php artisan migrate` / `db:seed` wait for another process migrating or seeding
    // the same database before giving up (App\Console\MigrationLock), in seconds. The Docker
    // entrypoint reads the same variable for its own wait.
    'migrations_wait_timeout' => (int) env('NETSENDO_MIGRATIONS_WAIT_TIMEOUT', 1800),

    // Anonymous usage report sent once a day to NetSendo PSA, only when the administrator
    // switches it on (Settings → Telemetry); see docs/TELEMETRY.md and
    // https://netsendo.com/en/docs/telemetry. NETSENDO_TELEMETRY=true/false overrides the
    // panel switch and hides it; unset leaves the choice to the panel (default: off).
    'telemetry' => [
        'enabled' => env('NETSENDO_TELEMETRY'),
        'url' => env('NETSENDO_TELEMETRY_URL', 'https://netsendo.com/api/telemetry'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Brain Tools
    |--------------------------------------------------------------------------
    |
    | Connections from NetSendo Brain to tool servers (MCP). Off by default: while
    | `enabled` is false the feature is not shown anywhere. `allow_private_hosts`
    | additionally allows servers on private addresses, also over plain http.
    |
    */

    'brain_tools' => [
        'enabled' => (bool) env('BRAIN_TOOLS_ENABLED', false),
        'allow_private_hosts' => (bool) env('BRAIN_TOOLS_ALLOW_PRIVATE_HOSTS', false),
        'max_enabled_tools' => 40,
        'max_result_chars' => 20000,
        'max_tools_per_connection' => 200,
        'max_definition_bytes' => 65536,

        // Services the panel connects with one button (their Marketplace pages and Brain → Tools).
        // The owner signs in on the service's own page; the address never comes from the browser.
        'services' => [
            'aderlo-cloud' => ['name' => 'Aderlo Cloud', 'url' => 'https://aderlo.cloud/api/mcp'],
            'telofia' => ['name' => 'Telofia', 'url' => 'https://telofia.com/api/mcp'],
            'voxiora' => ['name' => 'Voxiora', 'url' => 'https://voxiora.com/api/mcp'],
            'gapli' => ['name' => 'GAPLI', 'url' => 'https://gapli.com/mcp'],
            'aiagenthub-social' => ['name' => 'AI Agent HUB Social Media', 'url' => 'https://sms.aiagenthub.pl/mcp'],
            'higgsfield' => ['name' => 'Higgsfield', 'url' => 'https://mcp.higgsfield.ai/mcp'],
            // Tools for Brain only. Payments and sales are connected under Settings → Stripe.
            'stripe' => ['name' => 'Stripe', 'url' => 'https://mcp.stripe.com'],
        ],

        // Brain using the tools itself. The owner can change the limits of a task and of a day.
        'operator' => [
            'task_rounds' => 15,
            'task_calls' => 30,
            'task_minutes' => 10,
            // Every round sends the whole conversation again, so a task needs more than a plan of Brain
            'task_tokens' => (int) env('BRAIN_OPERATOR_TASK_TOKENS', 300000),
            'daily_tasks' => 300,
            'daily_sends' => 30,
            'daily_changes' => 200,
            'daily_irreversible' => 10,
            'recipients_per_message' => 5,
            'approval_hours' => 24,
            'sync_seconds' => 45, // of one chat request; the task goes on in the queue
            'content_days' => 30, // transcripts, arguments and results
            'trail_months' => 12, // what was called, when and by whose decision
            'stale_minutes' => 30, // without progress, then a running task counts as interrupted
            // Ollama cuts longer conversations without a word; more needs more memory on its server
            'ollama_num_ctx' => (int) env('BRAIN_OPERATOR_OLLAMA_NUM_CTX', 16384),
        ],
    ],

    // Photos and PDFs added to the Brain chat
    'brain_attachments' => [
        'enabled' => (bool) env('BRAIN_ATTACHMENTS_ENABLED', true),

        // What one message and one file may hold
        'max_files' => 5,
        'max_image_bytes' => 10 * 1024 * 1024,
        'max_image_pixels' => 40_000_000,
        'max_pdf_bytes' => 20 * 1024 * 1024,

        // How files are stored
        'image_long_edge' => 2000, // Anthropic refuses larger ones in a request with many pictures
        'thumb_long_edge' => 480,
        'jpeg_quality' => 85,
        'pdf_pages_read' => 100,
        'pdf_pages_rendered' => 20,
        'pdf_page_long_edge' => 1600,
        'pdf_text_max_bytes' => 2 * 1024 * 1024, // of all page texts of one PDF

        // What goes into one request to a model
        'request_images' => 30,
        'request_image_bytes' => 12 * 1024 * 1024,
        'request_pdf_chars' => 200000,
        'preread_images' => 20,
        'preread_pdf_chars' => 80000,
        'preread_window' => 6,
        'tokens_per_image' => 1500,
        'timeout_plain' => 120, // seconds
        'timeout_stream' => 300,
        'refusal_memory_hours' => 24,
        'refusal_retry_minutes' => 60, // when no other model is left to ask

        'unsent_hours' => 24,
        'process_timeout' => 60, // seconds, of one program that reads a PDF
        'poppler_path' => env('BRAIN_POPPLER_PATH', ''), // folder with the three binaries; '' = PATH
    ],

    /*
    |--------------------------------------------------------------------------
    | License Plans
    |--------------------------------------------------------------------------
    |
    | Available license plans configuration.
    |
    */

    'plans' => [
        // The single list of what each plan includes, shown on the Licence page
        // (Pages/License/Activate.vue). Items are keys of license.plan_features.* and sections
        // of license.plan_sections.<plan>.* in resources/js/locales. Every App\Licensing\Feature
        // must be listed under GOLD (tests/Feature/GoldFeatureGatingTest checks it), and the
        // pricing on netsendo.com must say the same.
        'SILVER' => [
            'name' => 'SILVER',
            'price' => 0,
            'duration' => 'lifetime',
            'sections' => [
                'marketing' => ['email_sms', 'lists_forms_templates', 'automations_funnels', 'stats'],
                'crm' => ['crm', 'live_webinars'],
                'ai' => ['ai_assistants', 'brain_chat', 'brain_projects', 'ai_campaigns_3'],
                'integrations' => ['all_integrations', 'api_mcp', 'affiliate'],
                'team' => ['team_one', 'community_support'],
            ],
        ],
        'GOLD' => [
            'name' => 'GOLD',
            'price' => 97,
            'duration' => 'monthly',
            'sections' => [
                'everything' => ['everything_silver'],
                'ai' => ['unlimited_ai_campaigns', 'advanced_ai', 'brain_autonomy', 'semantic_knowledge', 'brain_external_tools', 'campaign_auditor'],
                'growth' => ['ab_tests', 'funnel_ab_split', 'auto_webinars', 'hybrid_webinars', 'segmentation_dashboard'],
                'deliverability' => ['deliverability_shield', 'mail_infrastructure'],
                'team' => ['unlimited_team_members', 'priority_support'],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Plugin Versions
    |--------------------------------------------------------------------------
    |
    | Plugin version configuration for WordPress and WooCommerce integrations.
    | Update these values when releasing new plugin versions.
    |
    */

    'plugins' => [
        'wordpress' => [
            'version' => '1.1.2',
            'download_url' => '/plugins/wordpress/netsendo-wordpress.zip',
            'min_wp_version' => '5.8',
            'min_php_version' => '7.4',
        ],
        'woocommerce' => [
            'version' => '1.2.0',
            'download_url' => '/plugins/woocommerce/netsendo-woocommerce.zip',
            'min_wp_version' => '5.8',
            'min_wc_version' => '5.0',
            'min_php_version' => '7.4',
        ],
        /*
        | Integrations distributed through npm rather than as a downloadable
        | archive. They report in through plugin/heartbeat like the WordPress
        | plugins do, so the account owner can see which version each n8n
        | instance or MCP client is running; download_url points at the
        | registry page (an absolute URL passes through url() untouched).
        */
        'n8n' => [
            'version' => '1.3.4',
            'download_url' => 'https://www.npmjs.com/package/n8n-nodes-netsendo',
        ],
        'mcp' => [
            'version' => '1.7.0',
            'download_url' => 'https://www.npmjs.com/package/@netsendo/mcp-client',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Email Settings
    |--------------------------------------------------------------------------
    |
    | Configuration for email processing and delivery.
    |
    */

    'email' => [
        // Convert images with class="img_to_b64" to inline base64
        'convert_inline_images' => env('EMAIL_CONVERT_INLINE_IMAGES', true),

        // Maximum size for inline images (in bytes, default 500KB)
        'max_inline_image_size' => env('EMAIL_MAX_INLINE_IMAGE_SIZE', 512000),

        // Timeout for fetching remote images (in seconds)
        'image_fetch_timeout' => env('EMAIL_IMAGE_FETCH_TIMEOUT', 10),

        /*
        | Transient SMTP failure handling (issue #21 — "421 Too many connections").
        | Transient 4xx responses (throttling, connection/rate limits, greylisting)
        | are released back to the queue with a backoff delay and retried instead
        | of being marked as permanently failed. Permanent 5xx errors (invalid
        | recipient, mailbox not found) still fail immediately.
        */
        'transient_retry' => env('EMAIL_TRANSIENT_RETRY', true),

        // Base backoff in seconds. Actual delay = base * attempt + random jitter,
        // so the first retry waits ~base..base+jitter, the second ~2*base.., etc.
        'transient_backoff_base' => env('EMAIL_TRANSIENT_BACKOFF_BASE', 15),

        // Upper bound (seconds) of the random jitter added to each backoff, so
        // retries from the same burst don't all reconnect at the same instant.
        'transient_backoff_jitter' => env('EMAIL_TRANSIENT_BACKOFF_JITTER', 15),

        /*
        | Staggered dispatch: spread each cron run's sends across the sending
        | window instead of dispatching them all at once. Dispatching the whole
        | minute's allowance simultaneously opens a burst of concurrent SMTP
        | connections, which many providers reject with "421 Too many connections".
        */
        'stagger_sends' => env('EMAIL_STAGGER_SENDS', true),

        // Window (seconds) across which a minute's worth of sends is spread.
        // Kept just under 60 so a run finishes before the next cron tick.
        'stagger_window_seconds' => env('EMAIL_STAGGER_WINDOW', 55),

        /*
        | Stuck "queued" recovery.
        | A queue entry is marked `queued` the moment its send job is dispatched;
        | only the job itself can move it to `sent`/`failed`. If the job never
        | runs — worker down, container restarted while jobs were still pending,
        | job lost — the entry would sit in `queued` forever, because the cron
        | only ever picks up `planned` entries. Entries queued longer than this
        | many minutes without being sent are reset to `planned` and dispatched
        | again. Keep it comfortably above the worst-case dispatch delay
        | (stagger window + transient retries) so a send that is merely slow is
        | not duplicated; set to 0 to disable the recovery entirely.
        */
        'stuck_queued_minutes' => env('EMAIL_STUCK_QUEUED_MINUTES', 30),

        /*
        | Autoresponder backfill grace window (minutes).
        | Queue entries are normally created the moment somebody subscribes; the
        | cron backfill is the safety net for recipients that never got one. A
        | day-0 message is due at the signup instant, so it is already overdue by
        | the time cron runs — without a grace window those recipients could
        | never be backfilled and were reported as "skipped". Entries are
        | backfilled when their send time passed no longer than this many minutes
        | ago; anything older stays "missed" and needs the explicit "Send to
        | missed" action, so activating a sequence on an old list never blasts it.
        */
        'autoresponder_backfill_grace_minutes' => env('EMAIL_AUTORESPONDER_BACKFILL_GRACE_MINUTES', 60),

        /*
        | Master HTML layout (issue #22 — HTML_MIME_NO_HTML_TAG).
        | Fragment content produced by the editor/API (e.g. starting straight
        | with a <div> or preheader) is wrapped in a full HTML document
        | (<!DOCTYPE html>, <html>, <head>, <body>) before sending, so messages
        | are not penalised by spam filters for lacking an <html> tag. Content
        | that is already a full document is left untouched. Disable to restore
        | the previous send-content-verbatim behaviour.
        */
        'wrap_html_document' => env('EMAIL_WRAP_HTML_DOCUMENT', true),

        /*
        | text/plain alternative.
        | Every e-mail goes out as multipart/alternative: the HTML part plus a
        | plain-text part — the message's own plain text when it has one, else
        | text generated from the HTML. HTML-only mail scores worse with spam
        | filters (SpamAssassin MIME_HTML_ONLY) and is unreadable in text-only
        | clients. Disable to send HTML only, as before.
        */
        'plain_text_alternative' => env('EMAIL_PLAIN_TEXT_ALTERNATIVE', true),

        /*
        | RFC 8058 one-click unsubscribe.
        | Broadcasts and autoresponders sent to a list get List-Unsubscribe
        | (a signed HTTPS URL) and List-Unsubscribe-Post: List-Unsubscribe=One-Click,
        | which Gmail and Yahoo require from bulk senders. A List-Unsubscribe
        | configured on the mailbox, list, account or message wins; it gets the
        | Post header only when it carries NetSendo's own unsubscribe URL.
        */
        'list_unsubscribe' => env('EMAIL_LIST_UNSUBSCRIBE', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | One-to-one Mail
    |--------------------------------------------------------------------------
    |
    | Threads with a single person. A reply that does not name a mail of ours
    | still joins the thread written to within reply_match_days (0 turns this
    | off). Thread content is kept retention_months after its newest mail
    | (0 keeps it until the person is deleted).
    |
    */

    'direct_mail' => [
        'reply_match_days' => (int) env('DIRECT_MAIL_REPLY_MATCH_DAYS', 30),
        'retention_months' => (int) env('DIRECT_MAIL_RETENTION_MONTHS', 12),
    ],

    /*
    |--------------------------------------------------------------------------
    | Bounce Webhooks
    |--------------------------------------------------------------------------
    |
    | /webhooks/bounce/{provider}/{mailbox} accepts only authenticated requests
    | (secrets per mailbox, Settings → Mailboxes). Providers that sign with a
    | timestamp (SendGrid, Mailgun) are accepted only within this many seconds
    | of it, and every signature only once, so a captured request cannot be
    | replayed.
    |
    */

    'bounce_webhooks' => [
        'timestamp_tolerance' => (int) env('BOUNCE_WEBHOOK_TIMESTAMP_TOLERANCE', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Supported Languages
    |--------------------------------------------------------------------------
    |
    | Available languages for subscriber preferences and message translations.
    |
    */

    'languages' => [
        'pl' => 'Polski',
        'en' => 'English',
        'de' => 'Deutsch',
        'fr' => 'Français',
        'es' => 'Español',
        'it' => 'Italiano',
        'pt' => 'Português',
        'nl' => 'Nederlands',
        'cs' => 'Čeština',
        'sk' => 'Slovenčina',
        'uk' => 'Українська',
        'ru' => 'Русский',
        'sv' => 'Svenska',
        'no' => 'Norsk',
        'da' => 'Dansk',
    ],

];
