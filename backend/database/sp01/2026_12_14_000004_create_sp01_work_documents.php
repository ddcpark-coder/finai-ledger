<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!app()->environment('local', 'testing')) {
            throw new LogicException('Synthetic work documents only.');
        }
        Schema::create('sp01_work_documents', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('actor_id');
            $t->string('document', 64);
            $t->longText('snapshot');
            $t->char('digest', 64);
            $t->timestamp('created_at');
            $t->unique(['company_id','document']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sp01_work_documents');
    }
};
