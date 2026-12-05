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
            throw new \DomainException('Synthetic bank review fixture unavailable.');
    }

    public function up(): void
    {
        $this->guard();
        Schema::create('qa_bank_item_reviews',function(Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('transaction_id')->constrained('qa_bank_transactions')->unique();
            $t->foreignId('open_item_id')->constrained();
            $t->foreignId('actor_id')->constrained('users');
            $t->string('snapshot',64);
            $t->text('plan');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        $this->guard();
        Schema::dropIfExists('qa_bank_item_reviews');
    }
};
