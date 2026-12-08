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
            throw new \DomainException('Synthetic travel fixture unavailable.');
    }

    public function up(): void
    {
        $this->gate();
        Schema::create('qa_travel_claims',function(Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('claimant_id')->constrained('users');
            $t->foreignId('approver_id')->nullable()->constrained('users');
            $t->foreignId('advance_journal_id')->nullable()->unique()->constrained('journals');
            $t->string('reference',40);
            $t->string('status',20);
            $t->string('snapshot',64);
            $t->text('plan');
            $t->timestamps();
            $t->unique(['company_id','reference']);
        });
        Schema::create('qa_travel_receipts',function(Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('claim_id')->constrained('qa_travel_claims');
            $t->string('reference',40);
            $t->unique(['company_id','reference']);
        });
    }

    public function down(): void
    {
        $this->gate();
        Schema::dropIfExists('qa_travel_receipts');
        Schema::dropIfExists('qa_travel_claims');
    }
};
