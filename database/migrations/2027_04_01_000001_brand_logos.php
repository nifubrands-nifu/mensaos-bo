<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brand_logos', function (Blueprint $t) {
            $t->string('kind', 10)->primary();             // bo (back office screens) or pos (POS sign-in screen)
            $t->string('mime', 20);
            $t->longText('data');                          // base64
            $t->char('sha1', 40);
            $t->unsignedInteger('width');
            $t->unsignedInteger('height');
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('brand_logos');
    }
};
