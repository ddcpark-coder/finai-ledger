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
            throw new \DomainException('Synthetic travel order fixture unavailable.');
    }

    public function up(): void
    {
        $this->gate();
        Schema::create('qa_travel_orders',function(Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('claimant_id')->constrained('users');
            $t->foreignId('decider_id')->nullable()->constrained('users');
            $t->foreignId('claim_id')->nullable()->unique()->constrained('qa_travel_claims');
            $t->string('reference',40);
            $t->string('status',20);
            $t->string('snapshot',64);
            $t->text('plan');
            $t->date('decision_date')->nullable();
            $t->timestamps();
            $t->unique(['company_id','reference']);
        });
    }

    public function down(): void
    {
        $this->gate();
        Schema::dropIfExists('qa_travel_orders');
    }
};
