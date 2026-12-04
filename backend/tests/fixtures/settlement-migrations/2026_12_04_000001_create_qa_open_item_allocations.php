<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!app()->environment('local','testing') || config('database.default')!=='sqlite' ||
            !config('finai.synthetic_open_item_settlement_enabled',false))
            throw new \DomainException('Synthetic settlement fixture unavailable.');
        Schema::create('qa_open_item_allocations',function(Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->string('reference',40);
            $t->foreignId('open_item_id')->constrained();
            $t->foreignId('payment_entry_id')->constrained('journal_entries');
            $t->unsignedBigInteger('cents');
            $t->string('snapshot',64);
            $t->text('plan');
            $t->foreignId('actor_id')->constrained('users');
            $t->timestamps();
            $t->unique(['company_id','reference']);
            $t->index(['company_id','open_item_id']);
            $t->index(['company_id','payment_entry_id']);
        });
    }

    public function down(): void
    {
        if (!app()->environment('local','testing') || config('database.default')!=='sqlite' ||
            !config('finai.synthetic_open_item_settlement_enabled',false))
            throw new \DomainException('Synthetic settlement fixture unavailable.');
        Schema::dropIfExists('qa_open_item_allocations');
    }
};
