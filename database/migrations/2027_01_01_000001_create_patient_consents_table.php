<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->nullable()->constrained('patients')->nullOnDelete();
            $table->string('wa_id', 32);
            $table->string('declared_name', 120);
            $table->string('consent_type', 32)->default('kvkk');
            $table->string('policy_version', 20);
            $table->char('policy_text_hash', 64);
            $table->string('policy_url', 255);
            $table->string('status', 20);
            $table->string('inbound_reply_wamid', 191)->nullable()->unique();
            $table->string('outbound_prompt_wamid', 191)->nullable();
            $table->string('reply_action', 40)->nullable();
            $table->string('reply_title', 80)->nullable();
            $table->timestamp('meta_timestamp')->nullable();
            $table->timestamp('consented_at');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['patient_id', 'consent_type', 'policy_version', 'status'], 'idx_patient_consents_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_consents');
    }
};
