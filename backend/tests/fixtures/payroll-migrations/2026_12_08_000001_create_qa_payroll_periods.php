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
            throw new \DomainException('Synthetic payroll fixture unavailable.');
    }

    public function up(): void
    {
        $this->gate();
        Schema::create('qa_payroll_sources',function(Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('employee_id')->constrained('users');
            $t->foreignId('source_actor_id')->constrained('users');
            $t->foreignId('fiscal_year_id')->constrained();
            $t->string('month',7);
            $t->string('snapshot',64);
            $t->text('plan');
            $t->unique(['company_id','employee_id','month']);
        });
        Schema::create('qa_payroll_periods',function(Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('employee_id')->constrained('users');
            $t->foreignId('approver_id')->nullable()->constrained('users');
            $t->foreignId('fiscal_year_id')->constrained();
            $t->string('month',7);
            $t->string('status',20);
            $t->string('snapshot',64);
            $t->text('plan');
            $t->timestamps();
            $t->unique(['company_id','employee_id','month']);
        });
    }

    public function down(): void
    {
        $this->gate();
        Schema::dropIfExists('qa_payroll_periods');
        Schema::dropIfExists('qa_payroll_sources');
    }
};
