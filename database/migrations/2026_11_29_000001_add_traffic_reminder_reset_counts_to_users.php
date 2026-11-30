<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_user', function (Blueprint $table) {
            $table->integer('traffic_remind_80_reset_count')->nullable();
            $table->integer('traffic_remind_100_reset_count')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('v2_user', function (Blueprint $table) {
            $table->dropColumn(['traffic_remind_80_reset_count', 'traffic_remind_100_reset_count']);
        });
    }
};
