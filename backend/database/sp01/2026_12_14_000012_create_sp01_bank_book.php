<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!app()->environment('local','testing')) {
            throw new LogicException('Synthetic bank book only.');
        }
        Schema::create('sp01_statements',function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('actor_id');
            $t->string('statement',64);
            $t->string('period',7);
            $t->longText('snapshot');
            $t->char('digest',64);
            $t->timestamp('created_at');
            $t->unique(['company_id','statement']);
        });
        Schema::create('sp01_bank_entries',function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('statement',64);
            $t->string('period',7);
            $t->string('reference',64);
            $t->string('debit',24);
            $t->string('credit',24);
            $t->bigInteger('amount_cents');
            $t->index(['company_id','reference']);
        });
    }

    public function down(): void
    {
        if (!app()->environment('local','testing')) {
            throw new LogicException('Synthetic bank book only.');
        }
        Schema::dropIfExists('sp01_bank_entries');
        Schema::dropIfExists('sp01_statements');
    }
};
