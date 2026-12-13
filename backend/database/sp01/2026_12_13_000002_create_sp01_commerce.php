<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!app()->environment('local', 'testing')) {
            throw new LogicException('Synthetic commerce schema only.');
        }

        Schema::create('sp01_events', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('event_key', 64);
            // Binary identity even on case-insensitive database collations.
            $t->char('key_hash', 64);
            $t->unique(['company_id', 'key_hash']);
            $t->index(['company_id', 'id']);
            $t->string('channel', 10);
            $t->string('source_key', 64)->nullable();
            $t->char('source_hash', 64)->nullable();
            $t->index(['company_id', 'source_hash']);
            $t->string('sku', 64);
            $t->string('lot', 64)->nullable();
            $t->unsignedInteger('quantity');
            $t->unsignedInteger('unit_cents');
            $t->string('status', 12);
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->string('error_code', 32)->nullable();
            $t->timestamps();
        });

        Schema::create('sp01_attempts', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('actor_id');
            $t->foreignId('event_id')->constrained('sp01_events');
            $t->unsignedTinyInteger('attempt');
            $t->unique(['event_id', 'attempt']);
            $t->string('error_code', 32)->nullable();
            $t->timestamp('created_at');
        });
    }

    public function down(): void
    {
        if (!app()->environment('local', 'testing')) {
            throw new LogicException('Synthetic commerce schema only.');
        }
        Schema::dropIfExists('sp01_attempts');
        Schema::dropIfExists('sp01_events');
    }
};
