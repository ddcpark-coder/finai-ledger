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
        Schema::create('qa_open_item_reversals',function(Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('allocation_id')->constrained('qa_open_item_allocations')->unique();
            $t->string('reference',40);
            $t->date('effective_date');
            $t->string('snapshot',64);
            $t->text('plan');
            $t->foreignId('actor_id')->constrained('users');
            $t->timestamps();
            $t->unique(['company_id','reference']);
        });
    }

    public function down(): void
    {
        if (!app()->environment('local','testing') || config('database.default')!=='sqlite' ||
            !config('finai.synthetic_open_item_settlement_enabled',false))
            throw new \DomainException('Synthetic settlement fixture unavailable.');
        Schema::dropIfExists('qa_open_item_reversals');
    }
};
