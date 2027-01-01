<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->string('booking_source', 20)->default('whatsapp')->after('status');
            $table->string('consent_state', 24)->default('verified_digital')->after('booking_source');
            $table->foreignId('patient_consent_id')->nullable()->after('consent_state')->constrained('patient_consents')->nullOnDelete();
            $table->timestamp('id_verified_at')->nullable()->after('patient_consent_id');
            $table->timestamp('checked_in_at')->nullable()->after('id_verified_at');
            $table->foreignId('checked_in_by_user_id')->nullable()->after('checked_in_at')->constrained('users')->nullOnDelete();
            $table->string('wa_notify_status', 24)->default('none')->after('checked_in_by_user_id');
            $table->string('wa_notify_type', 32)->nullable()->after('wa_notify_status');
            $table->string('wa_notify_wamid', 191)->nullable()->after('wa_notify_type');
            $table->string('staff_comment', 255)->nullable()->after('notes');

            $table->index('booking_source', 'idx_appointments_booking_source');
            $table->index('consent_state', 'idx_appointments_consent_state');
            $table->index('wa_notify_status', 'idx_appointments_wa_notify_status');
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropIndex('idx_appointments_booking_source');
            $table->dropIndex('idx_appointments_consent_state');
            $table->dropIndex('idx_appointments_wa_notify_status');
            $table->dropForeign(['patient_consent_id']);
            $table->dropForeign(['checked_in_by_user_id']);
            $table->dropColumn([
                'booking_source',
                'consent_state',
                'patient_consent_id',
                'id_verified_at',
                'checked_in_at',
                'checked_in_by_user_id',
                'wa_notify_status',
                'wa_notify_type',
                'wa_notify_wamid',
                'staff_comment',
            ]);
        });
    }
};
