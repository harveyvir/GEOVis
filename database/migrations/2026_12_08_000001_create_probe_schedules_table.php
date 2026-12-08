<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('probe_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('brand_id')->constrained()->cascadeOnDelete();
            $table->string('bank_version');
            $table->string('assistant', 20);
            $table->string('scope', 20);
            $table->unsignedTinyInteger('repeats');
            $table->string('frequency', 20);
            $table->unsignedTinyInteger('weekday')->nullable();
            $table->string('time', 5);
            $table->string('timezone', 64);
            $table->boolean('enabled')->default(true);
            $table->timestamp('next_run_at')->index();
            $table->timestamp('last_run_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('probe_schedules');
    }
};
