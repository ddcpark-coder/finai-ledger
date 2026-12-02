<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private function guard(): void
    {
        if (!app()->environment('local','testing') || DB::connection()->getDriverName()!=='sqlite' ||
            !config('finai.synthetic_persistent_valuation_enabled',false))
            throw new \DomainException('Only isolated SQLite synthetic valuation QA is allowed.');
    }
    public function up(): void
    {
        $this->guard();
        Schema::create('qa_valuation_positions',function(Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->restrictOnDelete();
            $t->foreignId('product_id')->constrained()->restrictOnDelete();
            $t->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $t->foreignId('warehouse_location_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('quantity');
            $t->unsignedBigInteger('value');
            $t->unsignedInteger('version');
            $t->unique(['company_id','product_id','warehouse_id','warehouse_location_id'],'qa_valuation_position_unique');
        });
        Schema::create('qa_valuation_operations',function(Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->restrictOnDelete();
            $t->string('reference',40);
            $t->char('snapshot',64);
            $t->text('plan');
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('applied_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('status',20);
            $t->timestamps();
            $t->unique(['company_id','reference'],'qa_valuation_operation_unique');
        });
    }
    public function down(): void
    {
        $this->guard();
        Schema::dropIfExists('qa_valuation_operations');
        Schema::dropIfExists('qa_valuation_positions');
    }
};
