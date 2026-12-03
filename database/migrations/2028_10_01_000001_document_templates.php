<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Layout of every printable document. One type can have several templates; one of them is the default (per site, or for all sites).
        Schema::create('document_templates', function (Blueprint $t) {
            $t->id();
            $t->string('doc_type', 40)->index();
            $t->foreignId('site_id')->nullable()->constrained('sites')->nullOnDelete();
            $t->string('name', 80);
            $t->boolean('is_default')->default(false);
            $t->boolean('is_active')->default(true);
            $t->json('config');
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->index(['doc_type', 'is_default']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_templates');
    }
};
