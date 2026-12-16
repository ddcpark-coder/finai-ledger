<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!app()->environment('local','testing')) {
            throw new LogicException('Synthetic ledger only.');
        }
        Schema::create('sp01_gl_lines', function (Blueprint $t) {
            $t->id();
            foreach (['company_id','actor_id','journal_id'] as $field) {
                $t->unsignedBigInteger($field);
            }
            $t->string('source',96);
            $t->string('account',24);
            $t->string('side',6);
            $t->bigInteger('amount_cents');
            $t->char('digest',64);
            $t->timestamp('created_at');
            $t->unique(['company_id','journal_id','side']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sp01_gl_lines');
    }
};
