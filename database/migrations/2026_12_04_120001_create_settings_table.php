<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operator settings: key/value rows for values the accounts panel
 * manages — provider API keys and model ids (see
 * App\Services\GeoVis\ProviderSettings). Values are encrypted at rest
 * via the Setting model's `encrypted` cast and are never rendered back
 * to a page. Environment always wins over a stored value, so these
 * rows are a fallback, not the source of truth.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 120)->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
    }
};
