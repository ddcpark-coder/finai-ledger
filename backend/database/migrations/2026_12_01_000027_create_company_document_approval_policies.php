<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('company_document_approval_policies',function(Blueprint $table): void {
            $table->foreignId('company_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('default_mode',20);
            $table->json('overrides');
            $table->unsignedInteger('version');
            $table->timestamps();
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('company_document_approval_policies');
    }
};
