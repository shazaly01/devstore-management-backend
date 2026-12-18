<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('whatsapp_gateway_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('driver', 30)->default('wppconnect')->index();
            $table->string('base_url');
            $table->text('auth_token');
            $table->text('webhook_token');
            $table->boolean('is_active')->default(true)->index();
            $table->string('last_status', 50)->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('whatsapp_gateway_sessions');
    }
};
