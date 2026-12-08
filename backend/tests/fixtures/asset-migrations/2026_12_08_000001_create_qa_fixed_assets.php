<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private function gate(): void
    {
        if (!app()->environment('local','testing') || config('database.default')!=='sqlite' ||
            DB::connection()->getDriverName()!=='sqlite' || DB::connection()->getDatabaseName()!==':memory:' ||
            !config('finai.synthetic_ledger_reports_enabled',false))
            throw new \DomainException('Synthetic asset fixture unavailable.');
    }

    public function up(): void
    {
        $this->gate();
        Schema::create('qa_fixed_assets',function(Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('source_entry_id')->constrained('journal_entries')->unique();
            $t->foreignId('asset_account_id')->constrained('accounts')->unique();
            $t->foreignId('contra_account_id')->constrained('accounts')->unique();
            $t->foreignId('actor_id')->constrained('users');
            $t->string('reference',40);
            $t->string('snapshot',64);
            $t->text('plan');
            $t->timestamps();
            $t->unique(['company_id','reference']);
        });
    }

    public function down(): void
    {
        $this->gate();
        Schema::dropIfExists('qa_fixed_assets');
    }
};
