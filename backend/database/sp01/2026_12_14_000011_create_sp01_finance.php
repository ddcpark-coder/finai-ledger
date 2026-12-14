<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!app()->environment('local','testing')) {
            throw new LogicException('Synthetic finance only.');
        }
        Schema::create('sp01_invoices', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('actor_id');
            $t->string('document',64);
            $t->char('period',7);
            $t->longText('snapshot');
            $t->char('digest',64);
            $t->timestamp('created_at');
            $t->unique(['company_id','document']);
        });
        Schema::create('sp01_finance_entries', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('document',64);
            $t->char('period',7);
            $t->string('debit',32);
            $t->string('credit',32);
            $t->unsignedBigInteger('amount_cents');
            $t->index(['company_id','document']);
        });
        Schema::create('sp01_closed_periods', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('actor_id');
            $t->char('period',7);
            $t->char('digest',64);
            $t->timestamp('created_at');
            $t->unique(['company_id','period']);
        });
    }

    public function down(): void
    {
        if (!app()->environment('local','testing')) {
            throw new LogicException('Synthetic finance only.');
        }
        Schema::dropIfExists('sp01_closed_periods');
        Schema::dropIfExists('sp01_finance_entries');
        Schema::dropIfExists('sp01_invoices');
    }
};
