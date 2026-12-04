<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $hasUniqueIndex = Schema::getConnection()->getDriverName() !== 'sqlite';

        Schema::create('v2_stat_user_server', function (Blueprint $table) use ($hasUniqueIndex) {
            $table->increments('id');
            $table->integer('user_id');
            $table->integer('server_id');
            $table->decimal('server_rate', 10, 2);
            $table->bigInteger('u');
            $table->bigInteger('d');
            $table->char('record_type', 2);
            $table->integer('record_at');
            $table->integer('created_at');
            $table->integer('updated_at');

            if ($hasUniqueIndex) {
                $table->unique(
                    ['user_id', 'server_id', 'server_rate', 'record_at', 'record_type'],
                    'stat_user_server_record_unique'
                );
            }
            $table->index(['user_id', 'record_at']);
            $table->index('record_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_stat_user_server');
    }
};
