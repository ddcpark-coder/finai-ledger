<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sp01_lots', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('sku', 96);
            $t->string('lot', 96);
            $t->integer('on_hand');
            $t->integer('reserved')->default(0);
            $t->bigInteger('unit_cost');
            $t->unique(['company_id', 'sku', 'lot']);
        });
        Schema::create('sp01_movements', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('actor_id');
            $t->string('source', 96);
            $t->string('original', 96)->nullable();
            $t->string('sku', 96);
            $t->string('lot', 96);
            $t->string('kind', 16);
            $t->string('status', 16);
            $t->integer('quantity');
            $t->bigInteger('cost_cents');
            $t->bigInteger('total_cents');
            $t->timestamp('created_at');
            $t->unique(['company_id', 'source']);
            $t->unique(['company_id', 'original']);
        });
        Schema::create('sp01_journal', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('actor_id');
            $t->string('source', 96);
            $t->string('debit', 24);
            $t->string('credit', 24);
            $t->bigInteger('amount_cents');
            $t->timestamp('posted_at');
            $t->unique(['company_id', 'source', 'debit']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sp01_journal');
        Schema::dropIfExists('sp01_movements');
        Schema::dropIfExists('sp01_lots');
    }
};
