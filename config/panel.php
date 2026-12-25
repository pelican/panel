<?php

return [

    // Public demo instance: read-only accounts, no API access or keys, no settings page.
    // Never enable this on a real panel.
    'demo' => env('PANEL_DEMO', false),

    // Never write to the .env file, for setups where it is managed outside the panel.
    // The settings page and anything else that would change .env are disabled.
    'env_read_only' => env('PANEL_ENV_READ_ONLY', false),

    'auth' => [
        '2fa_required' => env('APP_2FA_REQUIRED', 0),
        // Signed-in devices that haven't been used for this many days are signed out. 0 (the default) disables it.
        'session_inactivity_days' => env('APP_SESSION_INACTIVITY_DAYS', 0),
        '2fa' => [
            'bytes' => 32,
            'window' => env('APP_2FA_WINDOW', 4),
            'verify_newer' => true,
        ],
    ],

    'guzzle' => [
        'timeout' => env('GUZZLE_TIMEOUT', 15),
        'connect_timeout' => env('GUZZLE_CONNECT_TIMEOUT', 5),
    ],

    'cdn' => [
        'cache_time' => 60,
        'egg_index_url' => env('PANEL_EGG_INDEX_URL', 'https://raw.githubusercontent.com/pelican-eggs/pelican-eggs.github.io/refs/heads/main/content/pelican.json'),
    ],

    'wings' => [
        // Oldest Wings this Panel supports. Older nodes get a warning, nothing is blocked.
        'min_version' => env('PANEL_WINGS_MIN_VERSION', '1.0.0'),
    ],

    'client_features' => [
        'databases' => [
            'enabled' => env('PANEL_CLIENT_DATABASES_ENABLED', true),
            'allow_random' => env('PANEL_CLIENT_DATABASES_ALLOW_RANDOM', true),
        ],

        'schedules' => [
            // The total number of tasks that can exist for any given schedule at once.
            'per_schedule_task_limit' => env('PANEL_PER_SCHEDULE_TASK_LIMIT', 10),
        ],

        'allocations' => [
            'enabled' => env('PANEL_CLIENT_ALLOCATIONS_ENABLED', false),
            'create_new' => env('PANEL_CLIENT_ALLOCATIONS_CREATE_NEW', true),
            'range_start' => env('PANEL_CLIENT_ALLOCATIONS_RANGE_START'),
            'range_end' => env('PANEL_CLIENT_ALLOCATIONS_RANGE_END'),
        ],
    ],

    'transfers' => [
        // Minutes a batch waits on one server's transfer before failing it and moving on. 0 waits forever.
        'batch_timeout' => env('PANEL_TRANSFER_BATCH_TIMEOUT', 1440),
    ],

    'files' => [
        'max_edit_size' => env('PANEL_FILES_MAX_EDIT_SIZE', 1024 * 1024 * 4),
    ],

    'email' => [
        // Should an email be sent to a new user when their account is created?
        'send_account_created_notification' => env('PANEL_SEND_ACCOUNT_CREATED_NOTIFICATION', true),
        // Should an email be sent to a user when they are added as a subuser to a server?
        'send_added_to_server_notification' => env('PANEL_SEND_ADDED_TO_SERVER_NOTIFICATION', true),
        // Should an email be sent to a user when they are removed as a subuser from a server?
        'send_removed_from_server_notification' => env('PANEL_SEND_REMOVED_FROM_SERVER_NOTIFICATION', true),
        // Should an email be sent to a server owner once their server has completed it's first install process?
        'send_install_notification' => env('PANEL_SEND_INSTALL_NOTIFICATION', true),
        // Should an email be sent to a server owner whenever their server is reinstalled?
        'send_reinstall_notification' => env('PANEL_SEND_REINSTALL_NOTIFICATION', true),
    ],

    'filament' => [
        'display-width' => env('FILAMENT_WIDTH', 'screen-2xl'),
        'avatar-provider' => env('FILAMENT_AVATAR_PROVIDER', 'gravatar'),
        'uploadable-avatars' => env('FILAMENT_UPLOADABLE_AVATARS', false),
        'default-navigation' => env('FILAMENT_DEFAULT_NAVIGATION', 'sidebar'),
        'default-theme' => env('FILAMENT_DEFAULT_THEME', 'none'),
        'force-theme' => env('FILAMENT_FORCE_THEME', false),
    ],

    'use_binary_prefix' => env('PANEL_USE_BINARY_PREFIX', true),

    'editable_server_descriptions' => env('PANEL_EDITABLE_SERVER_DESCRIPTIONS', true),

    'mcp' => [
        // The /mcp endpoint for AI assistants (Model Context Protocol). Off until an admin turns it on.
        'enabled' => env('PANEL_MCP_ENABLED', false),
    ],

    'api' => [
        'key_limit' => env('API_KEYS_LIMIT', 25),
        'key_expire_time' => env('API_KEYS_EXPIRE_TIME', 720),
    ],

    'webhook' => [
        'prune_days' => env('APP_WEBHOOK_PRUNE_DAYS', 30),

        /*
        | Request timeout in seconds used when delivering a webhook. A webhook type can
        | override this by implementing its own deliver() method.
        */
        'timeout' => env('APP_WEBHOOK_TIMEOUT', 30),

        /*
        | Webhooks are only delivered to public addresses. List the hosts, addresses or CIDR ranges
        | on your own network that may receive them too, separated by commas:
        | APP_WEBHOOK_ALLOWED_HOSTS="n8n.lan,192.168.1.10,10.0.0.0/8"
        */
        'allowed_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('APP_WEBHOOK_ALLOWED_HOSTS', ''))))),
    ],

    'eggs' => [
        /*
        | Eggs are only downloaded from public addresses. List the hosts, addresses or CIDR ranges
        | on your own network they may be downloaded from too, separated by commas:
        | APP_EGG_ALLOWED_HOSTS="git.lan,192.168.1.10,10.0.0.0/8"
        */
        'allowed_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('APP_EGG_ALLOWED_HOSTS', ''))))),
    ],

    'plugin' => [
        'dev_mode' => env('PANEL_PLUGIN_DEV_MODE', false),
        // Skip loading every plugin, to get back into a panel a broken plugin keeps crashing. If the config
        // is cached, delete bootstrap/cache/config.php after setting it, since a cached config ignores .env.
        'safe_mode' => env('PANEL_PLUGIN_SAFE_MODE', false),
        'max_import_size' => env('PANEL_PLUGIN_MAX_IMPORT_SIZE', 1024 * 1024 * 100),
        // Optional Pelican Hub key for this panel. Only sent to hub_url over https,
        // so the Hub can serve beta builds this panel was explicitly enrolled in.
        'hub_url' => env('PANEL_PLUGIN_HUB_URL', 'https://pelican.dev'),
        'hub_api_key' => env('PANEL_PLUGIN_HUB_API_KEY'),
    ],

    'update' => [
        // Offer the one-click update on the admin dashboard. Updating with `php artisan p:update` is unaffected.
        'dashboard_enabled' => env('PANEL_DASHBOARD_UPDATE_ENABLED', true),
    ],
];
