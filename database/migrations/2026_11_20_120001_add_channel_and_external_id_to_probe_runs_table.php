<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Doubao web import (Track A): distinguish the collection channel of a
 * probe run. API runs (GPT/DeepSeek/Ark) are `api`; runs imported from
 * the Doubao consumer-web collector are `web`. Ark and doubao.com
 * results must never blend — the channel is the filter that keeps them
 * apart inside the shared `doubao` assistant sample.
 *
 * `external_id` is the collector's observation id (e.g.
 * `20261013T120000Z--account-0--prompt-01--a1b2c3d4`): the idempotency
 * key for re-imports. Existing API runs have no external id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('probe_runs', function (Blueprint $table): void {
            $table->string('channel', 40)->default('api');
            $table->string('external_id', 255)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('probe_runs', function (Blueprint $table): void {
            $table->dropUnique('probe_runs_external_id_unique');
            $table->dropColumn(['channel', 'external_id']);
        });
    }
};
