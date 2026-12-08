<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // How a site's tickets look: layout, colour, words and pictures. One may be the site's default; each event can pick its own and add its own picture.
        Schema::hasTable('ticket_templates') || Schema::create('ticket_templates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->nullable()->constrained()->nullOnDelete();   // null = every site
            $t->string('name', 80);
            $t->string('layout', 12)->default('classic');   // classic | banner | poster
            $t->string('accent', 7)->default('#21594D');
            $t->boolean('show_logo')->default(true);
            $t->string('tagline', 160)->nullable();
            $t->string('footer', 200)->nullable();
            $t->boolean('is_default')->default(false);
            $t->timestamps();
        });
        // Pictures, kept as JPEG (the PDF embeds them as they are). owner = template or event; role = logo | background | feature.
        Schema::hasTable('ticket_images') || Schema::create('ticket_images', function (Blueprint $t) {
            $t->id();
            $t->string('owner_type', 12);
            $t->unsignedBigInteger('owner_id');
            $t->string('role', 12);
            $t->longText('data');   // base64 JPEG
            $t->unsignedInteger('width');
            $t->unsignedInteger('height');
            $t->string('sha1', 40);
            $t->timestamps();
            $t->unique(['owner_type', 'owner_id', 'role']);
        });
        Schema::table('events', function (Blueprint $t) {
            Schema::hasColumn('events', 'ticket_template_id') || $t->unsignedBigInteger('ticket_template_id')->nullable();
            Schema::hasColumn('events', 'ticket_tagline') || $t->string('ticket_tagline', 160)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $t) {
            Schema::hasColumn('events', 'ticket_template_id') && $t->dropColumn('ticket_template_id');
            Schema::hasColumn('events', 'ticket_tagline') && $t->dropColumn('ticket_tagline');
        });
        Schema::dropIfExists('ticket_images');
        Schema::dropIfExists('ticket_templates');
    }
};
