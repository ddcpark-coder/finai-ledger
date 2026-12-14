<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!app()->environment('local','testing')) {
            throw new LogicException('Synthetic document notes only.');
        }
        Schema::table('sp01_archives', function (Blueprint $t) {
            $t->unsignedInteger('note_version')->default(0);
            $t->char('note_head',64)->nullable();
        });
        Schema::create('sp01_document_notes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->foreignId('archive_id')->constrained('sp01_archives');
            $t->unsignedBigInteger('actor_id');
            $t->unsignedInteger('version');
            $t->string('note_key',64);
            $t->text('note');
            $t->char('digest',64);
            $t->string('created_at',40);
            $t->unique(['archive_id','version']);
            $t->unique(['archive_id','note_key']);
        });
    }

    public function down(): void
    {
        if (!app()->environment('local','testing')) {
            throw new LogicException('Synthetic document notes only.');
        }
        Schema::dropIfExists('sp01_document_notes');
        Schema::table('sp01_archives',fn (Blueprint $t) => $t->dropColumn(['note_version','note_head']));
    }
};
