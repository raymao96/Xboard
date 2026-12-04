<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_server', function (Blueprint $table) {
            $table->string('monthly_traffic_reset_month', 7)->nullable();
            $table->unsignedBigInteger('monthly_traffic_offset_u')->default(0);
            $table->unsignedBigInteger('monthly_traffic_offset_d')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('v2_server', function (Blueprint $table) {
            $table->dropColumn([
                'monthly_traffic_reset_month',
                'monthly_traffic_offset_u',
                'monthly_traffic_offset_d',
            ]);
        });
    }
};
