<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!app()->environment('local', 'testing')) {
            throw new LogicException('Synthetic production orders only.');
        }
        Schema::create('sp01_production_orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('document', 64);
            $t->longText('snapshot');
            $t->char('digest', 64);
            $t->timestamps();
            $t->unique(['company_id','document']);
        });
        Schema::create('sp01_serials', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->string('document', 64);
            $t->string('serial_key', 64);
            $t->string('lot', 96);
            $t->unique(['company_id','serial_key']);
            $t->index(['company_id','document']);
        });
    }

    public function down(): void
    {
        if (!app()->environment('local', 'testing')) {
            throw new LogicException('Synthetic production orders only.');
        }
        Schema::dropIfExists('sp01_serials');
        Schema::dropIfExists('sp01_production_orders');
    }
};
