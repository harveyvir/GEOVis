<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class ProbeRun extends Model
{
    // The Python prototype calls this status `pending`; Laravel `queued`
    // is the canonical name and wins wherever the two meet.
    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const PROVIDER_GPT_RESPONSES = 'gpt_responses';

    public const PROVIDER_DEEPSEEK_RESPONSES = 'deepseek_responses';

    public const PROVIDER_DOUBAO_ARK_RESPONSES = 'doubao_ark_responses';

    /** Doubao consumer-web collector imports (Track A): doubao.com, not Ark. */
    public const PROVIDER_DOUBAO_WEB = 'doubao_web';

    /** Assistants the analysis module measures (v0.1: GPT + Doubao + DeepSeek). */
    public const ASSISTANTS = ['gpt', 'doubao', 'deepseek'];

    /** Collection channels: live API probing vs imported web captures. */
    public const CHANNEL_API = 'api';

    public const CHANNEL_WEB = 'web';

    public const CHANNELS = [self::CHANNEL_API, self::CHANNEL_WEB];

    protected $fillable = [
        'uuid',
        'keyword',
        'provider_type',
        'provider_key',
        'model_id',
        'assistant',
        'channel',
        'external_id',
        'prompt_id',
        'account_cohort',
        'device_profile',
        'raw_capture_path',
        'parser_version',
        'completion_state',
        'status',
        'answer_text',
        'locale',
        'latency_ms',
        'usage_json',
        'analysis_json',
        'raw_request_json',
        'raw_response_json',
        'error_message',
        'started_at',
        'completed_at',
        'competitor_detection_at',
    ];

    protected function casts(): array
    {
        return [
            'prompt_id' => 'integer',
            'latency_ms' => 'integer',
            'usage_json' => 'array',
            'analysis_json' => 'array',
            'raw_request_json' => 'array',
            'raw_response_json' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'competitor_detection_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (ProbeRun $run): void {
            if (trim((string) $run->uuid) === '') {
                $run->uuid = (string) Str::uuid();
            }
        });
    }

    public function prompt(): BelongsTo
    {
        return $this->belongsTo(Prompt::class, 'prompt_id');
    }

    public function citations(): HasMany
    {
        return $this->hasMany(Citation::class, 'probe_run_id');
    }

    public function mentions(): HasMany
    {
        return $this->hasMany(Mention::class, 'probe_run_id');
    }

    /**
     * P6: detections are one row per (run, name), so a run has many.
     * A run with no rows may still have been through detection — check
     * `competitor_detection_at` for "detected", not this relation.
     */
    public function competitorDetections(): HasMany
    {
        return $this->hasMany(CompetitorDetection::class, 'probe_run_id');
    }

    /**
     * Map a collection provider type to the analysis `assistant` dimension.
     * Returns null for providers that are not assistants — those runs are
     * excluded from analysis samples. This is the single home of the
     * mapping.
     */
    public static function assistantForProvider(string $provider): ?string
    {
        return match ($provider) {
            self::PROVIDER_GPT_RESPONSES => 'gpt',
            self::PROVIDER_DEEPSEEK_RESPONSES => 'deepseek',
            self::PROVIDER_DOUBAO_ARK_RESPONSES => 'doubao',
            self::PROVIDER_DOUBAO_WEB => 'doubao',
            default => null,
        };
    }

    /**
     * Inverse of assistantForProvider() for API assistants: the provider
     * type a collect/probe request for this assistant drives. Unlike the
     * GEOFlow analysis module (where Ark was not wired into the repeat
     * job), GEOVis wires Ark in, so Doubao maps to the Ark provider.
     */
    public static function providerForAssistant(string $assistant): ?string
    {
        return match (strtolower(trim($assistant))) {
            'gpt' => self::PROVIDER_GPT_RESPONSES,
            'deepseek' => self::PROVIDER_DEEPSEEK_RESPONSES,
            'doubao' => self::PROVIDER_DOUBAO_ARK_RESPONSES,
            default => null,
        };
    }
}
