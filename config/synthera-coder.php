<?php

$models = [
    'qwen/qwen3.5-9b' => [
        'provider' => 'lmstudio',
        'model' => 'qwen/qwen3.5-9b',
        'context_window' => 32768,
        'max_steps' => 12,
        'timeout' => 600,
    ],

    // Smaller model that fits fully on GPU — handy for quick testing.
    'qwen3.5-4b' => [
        'provider' => 'lmstudio',
        'model' => 'qwen3.5-4b',
        'context_window' => 32768,
        'max_steps' => 12,
        'timeout' => 600,
    ],
];

$defaultModel = env('LM_STUDIO_MODEL', 'qwen/qwen3.5-9b');

if (! array_key_exists($defaultModel, $models)) {
    $defaultModel = array_key_first($models);
}

return [
    /*
    |--------------------------------------------------------------------------
    | Turn Execution
    |--------------------------------------------------------------------------
    |
    | When true (default), agent turns run inline in the web request so the app
    | works with Laravel Herd out of the box with no separate queue worker. Set
    | SYNTHERA_RUN_TURNS_INLINE=false to instead push turns onto the queue — in
    | that case you must run a worker (e.g. `php artisan queue:work`).
    |
    */
    'run_turns_inline' => (bool) env('SYNTHERA_RUN_TURNS_INLINE', true),

    /*
    |--------------------------------------------------------------------------
    | Session Context Storage
    |--------------------------------------------------------------------------
    |
    | Directory holding each chat session's context file, stored as
    | `{sessions_path}/{session id}/context.json`. Feature tests point this at
    | a temporary directory so they never touch real session context.
    |
    */
    'sessions_path' => env('SYNTHERA_SESSIONS_PATH', app_path('Ai/Sessions')),

    /*
    |--------------------------------------------------------------------------
    | Chat Models
    |--------------------------------------------------------------------------
    |
    | Each entry maps a UI-visible model label (stored per session as
    | `current_model`) to the AI provider, the concrete model identifier sent
    | to that provider, and generation limits. Adding a model is config-only:
    | no agent class is required. The label must match what LM Studio reports.
    |
    */
    'models' => $models,

    // Flat list of labels for the UI model picker.
    'chat_models' => array_keys($models),

    'default_chat_model' => $defaultModel,

    'chat_types' => [
        'ask' => 'question-mark-circle',
        'plan' => 'list-bullet',
        'agent' => 'rocket-launch',
    ],

    'default_chat_type' => 'agent',

    /*
    |--------------------------------------------------------------------------
    | Agent Setup (Soul, Guidelines, Instructions)
    |--------------------------------------------------------------------------
    |
    | System prompts are composed from markdown files in `setup_path`, which
    | holds a `Soul`, `Guidelines` and `Instructions` folder. Each profile
    | names the files (without `.md`) an agent loads, joined in that order;
    | `{{ placeholders }}` in them are filled in at run time. A profile with
    | no `soul` key uses `default_soul`; `'soul' => null` loads none. The
    | chat modes (ask / plan / agent) use the profile of the same name.
    |
    */
    'setup_path' => app_path('Ai/Setup'),

    'default_soul' => env('SYNTHERA_SOUL', 'synthera'),

    'agent_profiles' => [
        'ask' => [
            'guidelines' => ['laravel', 'small-models'],
            'instructions' => ['ask', 'workspace'],
        ],
        'plan' => [
            'guidelines' => ['laravel', 'tool-use', 'docs-first', 'small-models'],
            'instructions' => ['plan', 'workspace'],
        ],
        'agent' => [
            'guidelines' => ['laravel', 'tool-use', 'docs-first', 'conventions', 'small-models'],
            'instructions' => ['agent', 'workspace'],
        ],
        'condense' => [
            'soul' => null,
            'instructions' => ['condense'],
        ],
        'title' => [
            'soul' => null,
            'instructions' => ['title'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Web Docs (approved docs sites, read from snapshots)
    |--------------------------------------------------------------------------
    |
    | The agent never fetches the web. `php artisan synthera:refresh-docs`
    | (weekly, or from the setup page) fetches the listed pages of each
    | approved source into markdown snapshots in `web_docs_path`; the SearchDocs
    | and ReadDoc tools read only those, and the agent cites their URLs. A page
    | is a path under its source's `base_url` (https only); a redirect may not
    | leave the source's host. Sources edited on the setup page are stored in
    | the database over these, like the agent profiles.
    |
    | `stubs_path` holds starting files (e.g. a Livewire 4 single-file
    | component), each citing the docs page it follows on a `Source:` line.
    |
    */
    'web_docs_path' => env('SYNTHERA_WEB_DOCS_PATH', app_path('Ai/WebDocs')),

    'stubs_path' => resource_path('views/Ai/stubs'),

    'doc_sources' => [
        'laravel' => [
            'name' => 'Laravel 13',
            'base_url' => 'https://laravel.com/docs/13.x/',
            'pages' => [
                'structure', 'routing', 'middleware', 'controllers', 'requests', 'validation', 'blade',
                'eloquent', 'eloquent-relationships', 'migrations', 'queues', 'artisan', 'testing', 'http-tests',
            ],
        ],
        'livewire' => [
            'name' => 'Livewire 4',
            'base_url' => 'https://livewire.laravel.com/docs/4.x/',
            'pages' => [
                'components', 'pages', 'properties', 'actions', 'forms', 'validation', 'events', 'lifecycle-hooks',
                'nesting', 'computed-properties', 'islands', 'testing', 'wire-model', 'wire-loading', 'upgrading',
            ],
        ],
        'flux' => [
            'name' => 'Flux UI 2',
            'base_url' => 'https://fluxui.com/',
            'pages' => [
                'docs/installation', 'components/button', 'components/input', 'components/select',
                'components/modal', 'components/table', 'components/card', 'components/badge', 'components/field',
            ],
        ],
    ],

    // Snapshots of a source not checked for this many days are shown as stale.
    'docs_stale_after_days' => (int) env('SYNTHERA_DOCS_STALE_AFTER_DAYS', 14),

    // The largest page the refresh will read (bytes), and how long it waits for one (seconds).
    'docs_max_page_bytes' => 3 * 1024 * 1024,

    'docs_timeout' => 30,

    // A CA bundle for the refresh's HTTPS, for machines whose antivirus or proxy re-signs TLS.
    'docs_ca_bundle' => env('SYNTHERA_DOCS_CA_BUNDLE'),

    /*
    |--------------------------------------------------------------------------
    | Project Commands
    |--------------------------------------------------------------------------
    |
    | The one-click commands the sidebar offers, by key. Only these can be run
    | from the page: the browser sends a key, never a command line. Each runs
    | in the selected project as a background process (so a long `composer
    | update` is not cut off by the web server), its output shown as it comes.
    |
    */
    'commands' => [
        'composer-audit' => ['group' => 'Composer', 'label' => 'Audit', 'icon' => 'shield-check', 'command' => 'composer audit'],
        'composer-outdated' => ['group' => 'Composer', 'label' => 'Outdated', 'icon' => 'clock', 'command' => 'composer outdated --direct'],
        'composer-update' => ['group' => 'Composer', 'label' => 'Update', 'icon' => 'chevron-double-up', 'command' => 'composer update'],
        'npm-audit' => ['group' => 'npm', 'label' => 'Audit', 'icon' => 'shield-check', 'command' => 'npm audit'],
        'npm-audit-fix' => ['group' => 'npm', 'label' => 'Audit fix', 'icon' => 'wrench', 'command' => 'npm audit fix'],
        'npm-outdated' => ['group' => 'npm', 'label' => 'Outdated', 'icon' => 'clock', 'command' => 'npm outdated'],
        'npm-update' => ['group' => 'npm', 'label' => 'Update', 'icon' => 'chevron-double-up', 'command' => 'npm update'],
        'tests' => ['group' => 'Tests', 'label' => 'Run tests', 'icon' => 'beaker', 'command' => 'php artisan test'],
        'pint' => ['group' => 'Tests', 'label' => 'Pint', 'icon' => 'sparkles', 'command' => 'vendor/bin/pint'],
        'git-status' => ['group' => 'Git', 'label' => 'Status', 'icon' => 'document-magnifying-glass', 'command' => 'git status'],
        'git-log' => ['group' => 'Git', 'label' => 'Log', 'icon' => 'list-bullet', 'command' => 'git log --oneline -15'],
        'git-diff' => ['group' => 'Git', 'label' => 'Diff vs main', 'icon' => 'document-magnifying-glass', 'command' => 'git diff main...HEAD'],
        'git-pull' => ['group' => 'Git', 'label' => 'Pull', 'icon' => 'arrow-down', 'command' => 'git pull --ff-only'],
        'git-push' => ['group' => 'Git', 'label' => 'Push', 'icon' => 'arrow-up', 'command' => 'git push'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Quality Checks
    |--------------------------------------------------------------------------
    |
    | The checks the agent may propose running in the target project (the
    | RunProjectCheck tool, CodingTools::runCheck), by key. As with the
    | sidebar commands, the model names a key, never a command line, and the
    | user approves each run. Rector runs as a dry run so it only reports.
    |
    */
    'quality_checks' => [
        'pint' => 'php vendor/bin/pint',
        'rector' => 'php vendor/bin/rector process --dry-run',
        'phpstan' => 'php vendor/bin/phpstan analyse --no-progress',
        'tests' => 'php artisan test --compact',
        'routes' => 'php artisan route:list --except-vendor',
    ],

    /*
    |--------------------------------------------------------------------------
    | MCP: Laravel Boost
    |--------------------------------------------------------------------------
    |
    | When the target project has Laravel Boost installed, Plan and Agent mode
    | start its MCP server (`php artisan boost:mcp`, over stdio) and give the
    | model the Boost tools listed here: read-only ones only (no tinker, no
    | writing rules). Its tools join the turn as `mcp_tools_<name>`. Turn it
    | off with SYNTHERA_BOOST_MCP=false.
    |
    */
    'mcp' => [
        'boost' => [
            'enabled' => (bool) env('SYNTHERA_BOOST_MCP', true),
            'tools' => ['search-docs', 'database-schema', 'database-connections', 'last-error', 'read-log-entries', 'browser-logs', 'get-absolute-url'],
            'timeout' => (int) env('SYNTHERA_BOOST_MCP_TIMEOUT', 30),
        ],
    ],

    // How much of the target project's AGENTS.md goes into the system prompt (characters).
    'agents_md_max_characters' => (int) env('SYNTHERA_AGENTS_MD_MAX_CHARACTERS', 12000),

    // The longest a project command may run (seconds).
    'command_timeout' => (int) env('SYNTHERA_COMMAND_TIMEOUT', 1800),

    // The PHP CLI that runs background commands; found automatically when empty.
    'php_binary' => env('SYNTHERA_PHP_BINARY'),

    /*
    |--------------------------------------------------------------------------
    | Security Searcher (opencode)
    |--------------------------------------------------------------------------
    |
    | `php artisan synthera:security-search app/Services/CodingTools.php` runs
    | the read-only `security-searcher` agent (.opencode/agents) through
    | opencode over a starting file and a batch of others, and saves its
    | findings as a Markdown report in `reports_path`. The model and provider
    | are set in opencode.json (`agent.security-searcher.model`), or per run
    | with --model. Unlike the chat, this sends the files to that provider.
    |
    */
    'security_searcher' => [
        'binary' => env('SYNTHERA_OPENCODE_BINARY', 'opencode'),
        'agent' => 'security-searcher',
        'project_path' => base_path(),
        'reports_path' => storage_path('app/security-reports'),
        'batch_limit' => (int) env('SYNTHERA_SECURITY_BATCH_LIMIT', 12),
        'timeout' => (int) env('SYNTHERA_SECURITY_TIMEOUT', 1800),
    ],

    /*
    |--------------------------------------------------------------------------
    | Model Loading
    |--------------------------------------------------------------------------
    |
    | Seconds a model may sit idle in LM Studio before it unloads itself (sent
    | as `ttl` with each request; LM Studio loads the model when first asked).
    | Short by default, so the GPU is free again soon after you stop asking.
    | 0 leaves loading and unloading to LM Studio's own settings.
    |
    */
    'model_ttl' => (int) env('SYNTHERA_MODEL_TTL', 300),
];
