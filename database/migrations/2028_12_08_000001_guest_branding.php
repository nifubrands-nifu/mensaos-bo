<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Pictures for the guest pages of a site (online reservations) or of a website (QR menu / online ordering): a logo, a cover and a gallery.
        Schema::create('brand_images', function (Blueprint $t) {
            $t->id();
            $t->string('owner_type', 10);                       // site | website
            $t->unsignedBigInteger('owner_id');
            $t->string('role', 10);                             // logo | cover | gallery
            $t->string('caption', 120)->nullable();
            $t->unsignedSmallInteger('sort')->default(0);
            $t->string('mime', 20);
            $t->longText('data');                               // base64
            $t->string('sha1', 40);
            $t->unsignedSmallInteger('width')->default(0);
            $t->unsignedSmallInteger('height')->default(0);
            $t->foreignId('updated_by')->nullable();
            $t->timestamps();
            $t->index(['owner_type', 'owner_id', 'role']);
            $t->index('sha1');
        });
        // A reservation can hold one table or several pushed together; reservations.table_id stays the first of them.
        Schema::create('reservation_tables', function (Blueprint $t) {
            $t->id();
            $t->foreignId('reservation_id')->constrained('reservations')->cascadeOnDelete();
            $t->foreignId('venue_table_id')->constrained('venue_tables')->cascadeOnDelete();
            $t->unique(['reservation_id', 'venue_table_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_tables');
        Schema::dropIfExists('brand_images');
    }
};
