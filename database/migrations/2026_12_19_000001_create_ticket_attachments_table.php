<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('v2_ticket_attachment')) {
            Schema::create('v2_ticket_attachment', function (Blueprint $table) {
                $table->integer('id', true);
                $table->integer('ticket_id')->index();
                $table->integer('ticket_message_id')->index();
                $table->integer('user_id')->index();
                $table->string('original_name', 120);
                $table->string('storage_path', 255);
                $table->string('mime_type', 64);
                $table->unsignedBigInteger('size');
                $table->integer('pruned_at')->nullable();
                $table->integer('created_at');
                $table->integer('updated_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_ticket_attachment');
    }
};
