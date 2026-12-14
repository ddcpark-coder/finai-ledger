<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!app()->environment('local','testing')) {
            throw new LogicException('Synthetic serial sales only.');
        }
        Schema::table('sp01_events', function (Blueprint $t) {
            $t->string('serial', 64)->nullable();
            $t->bigInteger('serial_cost')->nullable();
            $t->unsignedBigInteger('movement_id')->nullable();
            $t->index(['company_id','serial','movement_id'], 'sp01_serial_history');
        });
    }

    public function down(): void
    {
        if (!app()->environment('local','testing')) {
            throw new LogicException('Synthetic serial sales only.');
        }
        Schema::table('sp01_events', function (Blueprint $t) {
            $t->dropIndex('sp01_serial_history');
            $t->dropColumn(['serial','serial_cost','movement_id']);
        });
    }
};
