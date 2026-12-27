<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_processed_messages', function (Blueprint $table) {
            $table->id();$table->string('wamid', 191)->unique();
            $table->string('phone_number', 32)->nullable()->index();$table->string('status', 20)->default('processing');
            $table->timestamp('processed_at')->nullable();$table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_processed_messages');
    }
};