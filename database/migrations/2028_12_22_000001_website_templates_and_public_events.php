<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A website can now be a real multi-page site: a template, the page content and which parts are on.
        Schema::table('websites', function (Blueprint $t) {
            $t->string('template', 20)->default('classic');
            $t->json('site_pages')->nullable();
            $t->json('features')->nullable();
        });
        // An event can be listed on the public events page (and the site's Events page); tickets are sold through the existing ticket page.
        Schema::table('events', function (Blueprint $t) {
            $t->boolean('is_public')->default(false);
            $t->text('public_summary')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('websites', fn (Blueprint $t) => $t->dropColumn(['template', 'site_pages', 'features']));
        Schema::table('events', fn (Blueprint $t) => $t->dropColumn(['is_public', 'public_summary']));
    }
};
