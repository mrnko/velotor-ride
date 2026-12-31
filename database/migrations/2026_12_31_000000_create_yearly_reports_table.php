<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Independent of ISO weeks and their manual rollback in the admin panel.
        Schema::create('yearly_reports', function (Blueprint $table) {
            $table->unsignedSmallInteger('year')->primary();
            $table->string('chat_id');
            $table->text('content');
            $table->string('status', 16);
            $table->unsignedBigInteger('telegram_message_id')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('yearly_reports');
    }
};
