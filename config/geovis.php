<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Assistants
    |--------------------------------------------------------------------------
    |
    | The probed AI assistants. Every metric is computed per assistant and
    | displayed side by side — visibility scores are never blended across
    | assistants. `provider` is the API channel; `label` is the display name.
    | The API-vs-web distinction is carried by the run's `channel` (see
    | `channels` below), not by the assistant label: Doubao runs arrive
    | via the Ark API (`api`) and via the web collector (`web`).
    |
    */
    'assistants' => [
        'gpt' => [
            'label' => 'GPT',
            'provider' => 'gpt_responses',
        ],
        'doubao' => [
            'label' => 'Doubao',
            'provider' => 'doubao_ark_responses',
        ],
        'deepseek' => [
            'label' => 'DeepSeek',
            'provider' => 'deepseek_responses',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Collection channels
    |--------------------------------------------------------------------------
    |
    | How a probe run's answer was collected: `api` (live provider API
    | probing) or `web` (imported from the Doubao web collector). Ark
    | results and doubao.com results are never blended — the channel
    | badge and filter on the answers list keep them distinct.
    |
    */
    'channels' => [
        'api' => [
            'label' => 'API',
        ],
        'web' => [
            'label' => 'Web',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Provider API configuration
    |--------------------------------------------------------------------------
    |
    | API keys and model ids come from the environment first, with the
    | accounts panel as fallback: an operator can save them on
    | /dashboard/accounts instead of editing `.env` (see
    | `App\Services\GeoVis\ProviderSettings`). Environment always wins
    | over a stored value. Stored values are encrypted at rest, never
    | logged, and never rendered back to the page. Without a key, a
    | provider runs in fixture mode (the probe job refuses live mode
    | with a clear error naming the env var and the accounts page).
    |
    */
    'providers' => [
        'gpt' => [
            'model' => env('GEOVIS_GPT_MODEL', 'gpt-5'),
            'base_url' => env('GEOVIS_GPT_BASE_URL', 'https://api.openai.com/v1'),
            'responses_path' => env('GEOVIS_GPT_RESPONSES_PATH', '/responses'),
            'api_key' => env('OPENAI_API_KEY'),
            'timeout' => (int) env('GEOVIS_GPT_TIMEOUT', 120),
            'fixture' => (bool) env('GEOVIS_GPT_FIXTURE', false),
        ],
        'deepseek' => [
            // deepseek-flash with the deepseek_web_search tool.
            // $0.75 per 1,000 searches on top of tokens; no budget enforced in v0.1.
            'model' => env('GEOVIS_DEEPSEEK_MODEL', 'deepseek-flash'),
            'base_url' => env('GEOVIS_DEEPSEEK_BASE_URL', 'https://api.deepseek.com'),
            'responses_path' => env('GEOVIS_DEEPSEEK_RESPONSES_PATH', '/responses'),
            'api_key' => env('DEEPSEEK_API_KEY'),
            'timeout' => (int) env('GEOVIS_DEEPSEEK_TIMEOUT', 120),
            'fixture' => (bool) env('GEOVIS_DEEPSEEK_FIXTURE', false),
        ],
        'doubao' => [
            // No hardcoded model default: the model is deployment-specific
            // and must be set via GEOVIS_DOUBAO_MODEL (e.g. an Ark
            // inference-endpoint model id). P2 wires the client.
            'model' => env('GEOVIS_DOUBAO_MODEL', ''),
            'base_url' => env('GEOVIS_DOUBAO_BASE_URL', 'https://ark.cn-beijing.volces.com/api/v3'),
            'responses_path' => env('GEOVIS_DOUBAO_RESPONSES_PATH', '/responses'),
            'api_key' => env('DOUBAO_ARK_API_KEY'),
            'timeout' => (int) env('GEOVIS_DOUBAO_TIMEOUT', 120),
            'fixture' => (bool) env('GEOVIS_DOUBAO_FIXTURE', false),
        ],
        'http' => [
            'retries' => (int) env('GEOVIS_HTTP_RETRIES', 2),
            'retry_delay_ms' => (int) env('GEOVIS_HTTP_RETRY_DELAY_MS', 300),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Probing
    |--------------------------------------------------------------------------
    */
    'probing' => [
        'repeats' => (int) env('GEOVIS_PROBE_REPEATS', 3),
        'core_tier' => 'core',
        'full_tier' => 'full',
    ],

    /*
    |--------------------------------------------------------------------------
    | Competitors (P6)
    |--------------------------------------------------------------------------
    |
    | `detection_limit` is the default batch size for a detection pass
    | (an LLM-cost knob: one completion call per run). The suggestion
    * window/ranking follow GEOly: the top `suggestion_top_n` names by
    * mentions in the last `suggestion_window_days` days become
    * `suggested` competitors awaiting user acceptance.
    |
    */
    'competitors' => [
        'detection_limit' => max(1, (int) env('GEOVIS_DETECTION_LIMIT', 8)),
        'suggestion_window_days' => max(1, (int) env('GEOVIS_SUGGESTION_WINDOW_DAYS', 30)),
        'suggestion_top_n' => max(1, (int) env('GEOVIS_SUGGESTION_TOP_N', 20)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Brand understanding (P4)
    |--------------------------------------------------------------------------
    |
    | Website fetching for onboarding. These guards live in UrlGuard /
    | WebsiteFetcher, NOT in SafeHttp: SafeHttp's host allowlist is for
    | the three provider APIs, and a brand website can be any public
    | host. The fetcher therefore enforces its own SSRF guards instead
    | (public-IP-only resolution, scheme + redirect + size limits) —
    | see App\Services\GeoVis\BrandUnderstanding\UrlGuard.
    |
    */
    'brand_understanding' => [
        'max_pages' => max(1, (int) env('GEOVIS_FETCH_MAX_PAGES', 5)),
        'timeout_seconds' => max(1, (int) env('GEOVIS_FETCH_TIMEOUT', 10)),
        'max_redirects' => max(0, (int) env('GEOVIS_FETCH_MAX_REDIRECTS', 3)),
        'max_body_bytes' => max(1, (int) env('GEOVIS_FETCH_MAX_BODY_BYTES', 2 * 1024 * 1024)),
        'max_terms' => max(1, (int) env('GEOVIS_MAX_BRAND_TERMS', 20)),
        'max_topic_seeds' => max(1, (int) env('GEOVIS_MAX_TOPIC_SEEDS', 12)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Prompt bank (P4)
    |--------------------------------------------------------------------------
    |
    | Four-stage template generation (no LLM, no network by default).
    | `languages` is the default generation set: the product targets
    | Chinese users but probes domestic + overseas assistants, so the
    | starting bank is bilingual unless --languages= narrows it.
    | `core_size` is the daily-probing tier; the rest of the bank is
    | the weekly `full` tier. `max_prompts` caps a generated bank.
    |
    */
    'prompt_bank' => [
        'languages' => array_values(array_filter(array_map(
            static fn (string $language): string => trim($language),
            explode(',', (string) env('GEOVIS_PROMPT_BANK_LANGUAGES', 'en,zh-CN')),
        ))),
        'core_size' => max(1, (int) env('GEOVIS_PROMPT_BANK_CORE_SIZE', 50)),
        'max_prompts' => max(1, (int) env('GEOVIS_PROMPT_BANK_MAX_PROMPTS', 400)),
        'max_use_cases_per_template' => max(1, (int) env('GEOVIS_PROMPT_BANK_MAX_USE_CASES', 2)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Outbound HTTP safety (SafeHttp)
    |--------------------------------------------------------------------------
    |
    | `allowed_hosts` is the only set of hosts GEOVis will ever request
    | through SafeHttp: the three provider hosts by default. Brand
    | websites are NOT added here — they can be any public host, so
    | the P4 website fetcher enforces its own SSRF guards (public-IP
    | resolution, scheme + redirect + size limits) in UrlGuard instead
    | of extending this allowlist. `max_response_bytes` caps any
    | single response body (declared or actual). Redirects to a host
    | outside the allowlist are refused.
    |
    */
    'outbound' => [
        'allowed_hosts' => array_values(array_filter(array_map(
            static fn (string $host): string => mb_strtolower(trim($host)),
            explode(',', (string) env('GEOVIS_OUTBOUND_ALLOWED_HOSTS', 'api.openai.com,api.deepseek.com,ark.cn-beijing.volces.com')),
        ))),
        'max_response_bytes' => max(1, (int) env('GEOVIS_OUTBOUND_MAX_RESPONSE_BYTES', 5 * 1024 * 1024)),
        'timeout_seconds' => max(5, (int) env('GEOVIS_OUTBOUND_TIMEOUT', 60)),
        'connect_timeout_seconds' => max(1, (int) env('GEOVIS_OUTBOUND_CONNECT_TIMEOUT', 10)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Source taxonomy
    |--------------------------------------------------------------------------
    |
    | Domain tables for citation classification (SourceTaxonomy's only
    | source; matches the Python prototype code/geoflow/taxonomy.py item
    | for item — order is match priority, do not reorder casually).
    |
    */
    'taxonomy' => [
        // ByteDance 生态：域名后缀 => 短标签。
        'ecosystem_domains' => [
            'toutiao.com' => 'toutiao', // 今日头条
            'douyin.com' => 'douyin', // 抖音（国内视频源，不是 TikTok）
            'ixigua.com' => 'xigua', // 西瓜视频
            'baike.com' => 'baike', // 字节百科
            'doubao.com' => 'doubao', // 豆包自有页面（含豆包百科）
        ],
        // 精选 earned 媒体 / 点评域名：域名后缀 => 短标签。
        'earned_domains' => [
            'zhihu.com' => 'zhihu',
            'weibo.com' => 'weibo',
            'xinhuanet.com' => 'xinhua',
            'people.com.cn' => 'people-daily',
            'thepaper.cn' => 'the-paper',
            '36kr.com' => '36kr',
            'huxiu.com' => 'huxiu',
            'jiemian.com' => 'jiemian',
            'yicai.com' => 'yicai',
            'caixin.com' => 'caixin',
            'sina.com.cn' => 'sina',
            'sohu.com' => 'sohu',
            '163.com' => 'netease',
            'ifeng.com' => 'ifeng',
            'qq.com' => 'tencent-news',
            'reuters.com' => 'reuters',
            'bloomberg.com' => 'bloomberg',
            'nytimes.com' => 'nytimes',
            'bbc.com' => 'bbc',
            'wikipedia.org' => 'wikipedia',
            'baike.baidu.com' => 'baidu-baike',
        ],
        // 面板 "source" 标签 / 标题中的平台名 => 短标签（中文在前，子串匹配按此顺序）。
        'platform_hints' => [
            '今日头条' => 'toutiao',
            '头条' => 'toutiao',
            'toutiao' => 'toutiao',
            '抖音' => 'douyin',
            'douyin' => 'douyin',
            '西瓜视频' => 'xigua',
            '西瓜' => 'xigua',
            'xigua' => 'xigua',
            '百科' => 'baike',
            'baike' => 'baike',
            '豆包' => 'doubao',
            'doubao' => 'doubao',
            'tiktok' => 'tiktok',
        ],
        // TikTok 仅作记录，不属于生态 / 视频源：始终分类为 ("other", "tiktok")。
        'tiktok_domains' => ['tiktok.com'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Analysis feature flags
    |--------------------------------------------------------------------------
    |
    | A flagged-off metric is absent from API responses, never zero-filled.
    |
    */
    'analysis' => [
        'gaps' => (bool) env('GEOVIS_GAPS_ENABLED', true),
        'fanout' => (bool) env('GEOVIS_FANOUT_ENABLED', true),
        'persistence' => (bool) env('GEOVIS_PERSISTENCE_ENABLED', true),
        'panel_probing' => (bool) env('GEOVIS_PANEL_PROBING_ENABLED', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Brand defaults
    |--------------------------------------------------------------------------
    |
    | Fallback brand terms used when a run has no prompt-linked brand.
    |
    */
    'site_name' => env('GEOVIS_SITE_NAME', 'GEOVis'),
    'site_full_name' => env('GEOVIS_SITE_FULL_NAME'),
];
