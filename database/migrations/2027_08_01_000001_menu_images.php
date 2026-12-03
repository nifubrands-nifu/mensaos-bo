<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Pictures for categories and items. Stored once by content hash; config rows refer to them by that hash. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasTable('menu_images') || Schema::create('menu_images', function (Blueprint $t) {
            $t->string('sha1', 40)->primary();
            $t->string('mime', 30);
            $t->longText('data');                       // base64 of the resized picture
            $t->unsignedSmallInteger('width');
            $t->unsignedSmallInteger('height');
            $t->unsignedInteger('bytes');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_images');
    }
};
