<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!app()->environment('local','testing')) {
            throw new LogicException('Synthetic procurement only.');
        }
        Schema::create('sp01_procurement', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('actor_id');
            $t->string('category', 16);
            $t->string('reference', 64);
            $t->string('document', 64)->nullable();
            $t->text('snapshot');
            $t->char('digest', 64);
            $t->timestamp('created_at');
            $t->unique(['company_id','category','reference']);
            $t->index(['company_id','document']);
        });
    }

    public function down(): void
    {
        if (!app()->environment('local','testing')) {
            throw new LogicException('Synthetic procurement only.');
        }
        Schema::dropIfExists('sp01_procurement');
    }
};
