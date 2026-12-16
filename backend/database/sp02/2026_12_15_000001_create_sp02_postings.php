<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!app()->environment('local','testing')) throw new LogicException('Synthetic only.');
        Schema::create('sp02_postings',function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('actor_id')->constrained('users');
            $t->foreignId('journal_id')->unique()->constrained('journals');
            $t->string('event_key',80);
            $t->string('period',7);
            $t->string('stock_source',96)->nullable();
            $t->string('invoice',64)->nullable();
            $t->char('digest',64);
            $t->longText('snapshot');
            $t->timestamp('created_at');
            $t->unique(['company_id','event_key']);
            $t->unique(['company_id','stock_source']);
            $t->unique(['company_id','invoice']);
        });
    }

    public function down(): void
    {
        if (!app()->environment('local','testing')) throw new LogicException('Synthetic only.');
        Schema::dropIfExists('sp02_postings');
    }
};
