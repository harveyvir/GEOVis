<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P4 — brand understanding + bank activation (additive, no P1 edits):
 *
 * - `brand_understanding_json`: the raw website-extraction record
 *   (pages fetched, terms with sources, topic seeds) kept alongside the
 *   curated `domains` / `aliases` / `description` columns.
 * - `active_bank_version`: the bank version probing defaults to. The
 *   latest *activated* version per brand, not the latest generated one —
 *   a generated-but-unreviewed version must never be probed by default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brands', function (Blueprint $table): void {
            $table->json('brand_understanding_json')->nullable();
            $table->string('active_bank_version', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('brands', function (Blueprint $table): void {
            $table->dropColumn(['brand_understanding_json', 'active_bank_version']);
        });
    }
};
