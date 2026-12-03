<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An area of the restaurant floor (a POS section) mirrored as a venue, so online booking uses the restaurant's own floor plan. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::hasColumn('venues', 'layout_source') || Schema::table('venues', function (Blueprint $t) {
            $t->string('layout_source', 8)->nullable();      // null = drawn here by hand | config = numbering from Floor & table numbering | pos = the till's real layout
            $t->string('pos_section_code', 40)->nullable();
            $t->index(['site_id', 'pos_section_code']);
        });
    }

    public function down(): void
    {
        Schema::table('venues', function (Blueprint $t) {
            $t->dropIndex(['site_id', 'pos_section_code']);
        });
        Schema::table('venues', fn (Blueprint $t) => $t->dropColumn(['layout_source', 'pos_section_code']));
    }
};
