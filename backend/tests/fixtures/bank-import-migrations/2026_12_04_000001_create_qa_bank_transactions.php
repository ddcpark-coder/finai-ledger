<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private function requireIsolatedTest(): void
    {
        if (! app()->environment('testing') || config('database.default') !== 'sqlite'
            || config('finai.synthetic_bank_statement_import_enabled') !== true
            || DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new DomainException('Synthetic bank import fixture is unavailable.');
        }
    }

    public function up(): void
    {
        $this->requireIsolatedTest();
        Schema::create('qa_bank_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('account_ref', 32);
            $table->string('transaction_ref', 32);
            $table->date('booked_on');
            $table->integer('amount_cents');
            $table->string('item_reference', 32)->nullable();
            $table->unique(['company_id', 'account_ref', 'transaction_ref'], 'qa_bank_transactions_identity');
        });
    }

    public function down(): void
    {
        $this->requireIsolatedTest();
        Schema::dropIfExists('qa_bank_transactions');
    }
};
