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
        Schema::create('whatsapp_gateway_phones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')
                ->constrained('whatsapp_gateway_tenants')
                ->cascadeOnDelete();
            $table->foreignId('session_id')
                ->constrained('whatsapp_gateway_sessions')
                ->restrictOnDelete();
            $table->string('phone', 30)->index();
            $table->string('lid', 100)->nullable()->index();
            $table->string('label')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->boolean('is_active_context')->default(true)->index();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'phone'], 'wa_gw_phones_tenant_phone_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('whatsapp_gateway_phones');
    }
};
