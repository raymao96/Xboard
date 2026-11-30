<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('v2_mail_templates', 'theme')) {
            Schema::table('v2_mail_templates', function (Blueprint $table) {
                $table->string('theme', 32)->default('default')->after('name');
                $table->dropUnique(['name']);
                $table->unique(['name', 'theme']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('v2_mail_templates', 'theme')) {
            DB::table('v2_mail_templates')->where('theme', '!=', 'default')->delete();

            Schema::table('v2_mail_templates', function (Blueprint $table) {
                $table->dropUnique(['name', 'theme']);
                $table->dropColumn('theme');
                $table->unique(['name']);
            });
        }
    }
};
