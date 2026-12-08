<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Collector Python executable
    |--------------------------------------------------------------------------
    |
    | The Python used to invoke the vendored collector tools
    | (collectors/*.py). Only needed where collection actually runs —
    | the import/export commands do not shell out to Python.
    |
    */
    'python' => env('GEOVIS_COLLECTOR_PYTHON', 'python3'),

    /*
    |--------------------------------------------------------------------------
    | Collectors directory
    |--------------------------------------------------------------------------
    |
    | The vendored Python tools live here (repo-root collectors/).
    |
    */
    'dir' => env('GEOVIS_COLLECTORS_DIR', base_path('collectors')),

    /*
    |--------------------------------------------------------------------------
    | Collector data directory
    |--------------------------------------------------------------------------
    |
    | Default home for prompt banks, entity registries, raw runs,
    | extractions, and Douyin snapshots. The default lives under
    | storage/, which the Docker setup already shares with the host
    | through the repo bind mount (./:/var/www/html) — so host-side
    | collection and container-side import see the same files with no
    | extra volume. Only a data dir OUTSIDE the repo would need its
    | own host mount. The app never writes browser profiles here.
    |
    */
    'data_dir' => env('GEOVIS_COLLECTOR_DATA_DIR', storage_path('app/collector-data')),

    /*
    |--------------------------------------------------------------------------
    | CDP ports
    |--------------------------------------------------------------------------
    |
    | Remote-debugging ports for the Chrome instances the collectors
    | attach to. Doubao uses one port per account (18800-18802 for
    | account-0/1/2, matching the collector docs). Douyin uses a
    | separate port so the two collectors never share a browser.
    |
    */
    'cdp_ports' => [
        'doubao' => [18800, 18801, 18802],
        'douyin' => (int) env('GEOVIS_DOUYIN_CDP_PORT', 18810),
    ],

    /*
    |--------------------------------------------------------------------------
    | Chrome profile directories
    |--------------------------------------------------------------------------
    |
    | Per-account Chrome user-data-dirs for logged-in collection. Null
    | by default: the user supplies them (paths only — never profile
    | contents, cookies, or credentials). The Doubao collector needs
    | one logged-in profile per account; the Douyin adapter can run
    | anonymous headless without one.
    |
    */
    'profiles' => [
        'doubao' => [
            'account-0' => env('GEOVIS_DOUBAO_PROFILE_ACCOUNT_0'),
            'account-1' => env('GEOVIS_DOUBAO_PROFILE_ACCOUNT_1'),
            'account-2' => env('GEOVIS_DOUBAO_PROFILE_ACCOUNT_2'),
        ],
        'douyin' => env('GEOVIS_DOUYIN_PROFILE_DIR'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Collector process timeout
    |--------------------------------------------------------------------------
    |
    | Seconds Symfony Process waits for a collector invocation. The
    | Douyin adapter waits up to 30s per video by default, so a batch
    | of videos needs a long budget. 0 disables the timeout.
    |
    */
    'process_timeout' => (int) env('GEOVIS_COLLECTOR_PROCESS_TIMEOUT', 1800),

    /*
    |--------------------------------------------------------------------------
    | Host agent
    |--------------------------------------------------------------------------
    |
    | The long-running host daemon (collectors/geovis_agent.py) that
    | runs the browser tools on the user's machine. The app talks to it
    | over HTTP for control only (start a job, poll
    | status); results still cross through the shared data dir, so the
    | agent never touches the database. It listens on the Docker
    | host (WSL when Docker Engine runs there). Bearer tokens protect
    | control requests: environment, then settings, then agent.json.
    |
    */
    'agent' => [
        // Inside Docker, 127.0.0.1 is the container, not the host: the
        // agent listens on all interfaces and the app reaches it as
        // host.docker.internal (built in on Docker Desktop; mapped via
        // extra_hosts in docker-compose.yml for Linux).
        'url' => env('GEOVIS_AGENT_URL', 'http://host.docker.internal:18900'),
        'token' => env('GEOVIS_AGENT_TOKEN'),
        // The agent's own config file (bind-mounted): the token the agent
        // generated on first run. Read only when no env/settings token is set.
        'token_file' => env('GEOVIS_AGENT_TOKEN_FILE', base_path('collectors/agent.json')),
    ],
];
