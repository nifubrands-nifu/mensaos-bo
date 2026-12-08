<?php

use App\Models\Employee;
use App\Services\BaseDesignations;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_titles', function (Blueprint $t) {
            $t->foreignId('pos_role_template_id')->nullable()->constrained('pos_role_templates')->nullOnDelete();   // the till rights this designation gives by default
            $t->string('pos_home', 20)->default('menu');                                                              // the till screen it opens on after sign-in
            $t->json('pos_menu')->nullable();                                                                         // advanced-menu buttons shown; null = everything the rights allow
        });
        if (app()->environment('testing')) {
            return;   // tests start from an empty directory and call BaseDesignations::ensure() themselves
        }
        BaseDesignations::ensure();
        // People already holding one of the base titles but no till role follow the title from now on.
        foreach (Employee::whereNull('pos_role_template_id')->whereNotNull('job_title_id')->get() as $e) {
            if ($t = BaseDesignations::templateFor($e)) {
                $e->update(['pos_role_template_id' => $t->id]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('job_titles', function (Blueprint $t) {
            $t->dropConstrainedForeignId('pos_role_template_id');
            $t->dropColumn(['pos_home', 'pos_menu']);
        });
    }
};
