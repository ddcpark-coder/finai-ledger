<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    private function guard(): void
    {
        if (!app()->environment('local','testing') || config('database.default')!=='sqlite' ||
            DB::connection()->getDriverName()!=='sqlite' || DB::connection()->getDatabaseName()!==':memory:' ||
            !config('finai.synthetic_open_item_settlement_enabled',false) ||
            !config('finai.synthetic_bank_statement_enabled',false))
            throw new \DomainException('Synthetic bank statement fixture unavailable.');
    }

    public function up(): void
    {
        $this->guard();
        Schema::create('qa_bank_statements',function(Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('account_id')->constrained('accounts');
            $t->string('reference',40);
            $t->string('snapshot',64);
            $t->text('plan');
            $t->foreignId('actor_id')->constrained('users');
            $t->timestamps();
            $t->unique(['company_id','reference']);
        });
        Schema::create('qa_bank_transactions',function(Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('account_id')->constrained('accounts');
            $t->foreignId('statement_id')->constrained('qa_bank_statements');
            $t->string('reference',40);
            $t->string('snapshot',64);
            $t->text('plan');
            $t->unique(['company_id','account_id','reference']);
        });
        Schema::create('qa_bank_payment_links',function(Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('transaction_id')->constrained('qa_bank_transactions');
            $t->index(['company_id','transaction_id']);
            $t->foreignId('payment_entry_id')->constrained('journal_entries');
            $t->index(['company_id','payment_entry_id']);
            $t->string('snapshot',64);
            $t->text('plan');
            $t->foreignId('actor_id')->constrained('users');
            $t->timestamps();
            $t->unique(['company_id','snapshot']);
        });
    }

    public function down(): void
    {
        $this->guard();
        Schema::dropIfExists('qa_bank_payment_links');
        Schema::dropIfExists('qa_bank_transactions');
        Schema::dropIfExists('qa_bank_statements');
    }
};
