<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patient_consents', function (Blueprint $table) {
            $table->string('consent_channel', 24)->default('whatsapp_digital')->after('consent_type');
            $table->foreignId('recorded_by_user_id')->nullable()->after('consent_channel')->constrained('users')->nullOnDelete();
            $table->string('paper_ref', 60)->nullable()->after('recorded_by_user_id');
            $table->string('wa_id', 32)->nullable()->change();

            $table->index('consent_channel', 'idx_patient_consents_channel');
            $table->index('paper_ref', 'idx_patient_consents_paper_ref');
        });
    }

    public function down(): void
    {
        Schema::table('patient_consents', function (Blueprint $table) {
            $table->dropIndex('idx_patient_consents_channel');
            $table->dropIndex('idx_patient_consents_paper_ref');
            $table->dropForeign(['recorded_by_user_id']);
            $table->dropColumn(['consent_channel', 'recorded_by_user_id', 'paper_ref']);
            $table->string('wa_id', 32)->nullable(false)->change();
        });
    }
};
