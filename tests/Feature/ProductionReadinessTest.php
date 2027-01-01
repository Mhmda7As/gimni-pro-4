<?php

namespace Tests\Feature;

use App\Enums\BookingSource;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\PatientConsent;
use App\Models\Provider;
use App\Models\Setting;
use App\Models\Specialty;
use App\Models\TimeSlot;
use App\Models\User;
use App\Models\WhatsappProcessedMessage;
use App\Models\WhatsappSession;
use App\Services\BookingService;
use App\Services\WhatsAppBotEngine;
use App\Services\WhatsAppCloudService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class ProductionReadinessTest extends TestCase
{
    use RefreshDatabase;

    private Specialty $specialty;
    private Provider $provider;
    private TimeSlot $slot;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.verify_token' => 'test_verify_token',
            'services.whatsapp.app_secret' => 'test_app_secret',
            'services.whatsapp.sandbox' => true,
        ]);

        $this->specialty = Specialty::create([
            'name' => 'Cardiology',
            'is_booking_enabled' => true,
        ]);

        $this->provider = Provider::create([
            'specialty_id' => $this->specialty->id,
            'name' => 'Dr. Tariq',
            'title' => 'Dr.',
            'type' => 'doctor',
            'is_recurring' => true,
            'is_active' => true,
        ]);

        $this->slot = TimeSlot::create([
            'provider_id' => $this->provider->id,
            'date' => Carbon::tomorrow()->toDateString(),
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
            'status' => 'available',
        ]);
    }

    public function test_duplicate_wamid_delivery_is_ignored_and_rolls_back_on_failure(): void
    {
        $mock = Mockery::mock(WhatsAppCloudService::class);
        $mock->shouldReceive('sendButtons')->once()->andReturn(true);
        $this->app->instance(WhatsAppCloudService::class, $mock);

        $payload = json_encode([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'messages' => [[
                            'id' => 'wamid.HBgMOTA1NTUxMTIyMzMVAgARGBI=',
                            'from' => '905551112233',
                            'type' => 'text',
                            'text' => ['body' => 'مرحبا'],
                        ]],
                    ],
                ]],
            ]],
        ]);

        $sig = 'sha256=' . hash_hmac('sha256', $payload, 'test_app_secret');

        // First delivery: processed once
        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X-Hub-Signature-256' => $sig,
        ], $payload)->assertOk();

        // Duplicate delivery with same wamid: skipped without invoking sendButtons a second time
        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X-Hub-Signature-256' => $sig,
        ], $payload)->assertOk();

        $this->assertEquals(1, WhatsappProcessedMessage::where('wamid', 'wamid.HBgMOTA1NTUxMTIyMzMVAgARGBI=')->count());

        // Failure rollback check: if bot fails inside transaction, wamid is NOT marked processed
        $failMock = Mockery::mock(WhatsAppCloudService::class);
        $this->app->instance(WhatsAppCloudService::class, $failMock);

        $failingBooking = Mockery::mock(BookingService::class);
        $failingBooking->shouldReceive('bookSlot')->andThrow(new RuntimeException('Simulated DB error'));
        $this->app->instance(BookingService::class, $failingBooking);

        $patient = Patient::where('phone_number', '905551112233')->firstOrFail();
        $patient->update(['kvkk_accepted' => true, 'last_registered_name' => 'Test User']);
        WhatsappSession::where('phone_number', '905551112233')->update([
            'current_step' => 'CONFIRM_BOOKING',
            'payload' => ['time_slot_id' => $this->slot->id, 'patient_name' => 'Test User'],
        ]);

        $failWamid = 'wamid.FAIL_ROLLBACK_001';
        try {
            app(WhatsAppBotEngine::class)->handleIncoming('905551112233', 'CONFIRM_YES', 'CONFIRM_YES', $failWamid);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated DB error', $e->getMessage());
        }

        $this->assertDatabaseMissing('whatsapp_processed_messages', ['wamid' => $failWamid]);
    }

    public function test_whatsapp_session_updates_are_consistent_across_sequential_transitions(): void
    {
        $mock = Mockery::mock(WhatsAppCloudService::class);
        $mock->shouldReceive('sendButtons')->andReturn(true);
        $mock->shouldReceive('sendList')->andReturn(true);
        $this->app->instance(WhatsAppCloudService::class, $mock);

        $engine = app(WhatsAppBotEngine::class);
        $phone = '905559990001';

        $engine->handleIncoming($phone, 'hi', 'hi', 'wamid.SEQ_1');
        $engine->handleIncoming($phone, 'ACT_BOOK', 'حجز', 'wamid.SEQ_2');
        $engine->handleIncoming($phone, 'Ahmet Yilmaz', 'Ahmet Yilmaz', 'wamid.SEQ_3');
        $engine->handleIncoming($phone, 'KVKK_YES', 'أوافق', 'wamid.SEQ_4');

        $session = WhatsappSession::where('phone_number', $phone)->firstOrFail();
        $this->assertSame('SELECT_SPECIALTY', $session->current_step);
    }

    public function test_schedule_update_slot_cannot_reopen_or_close_booked_slot(): void
    {
        $admin = User::create([
            'name' => 'Admin',
            'email' => 'admin_slot@clinic.test',
            'password' => Hash::make('Admin@123456'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $patient = Patient::create([
            'phone_number' => '905558881122',
            'last_registered_name' => 'Booked Patient',
            'kvkk_accepted' => true,
        ]);
        $consent = PatientConsent::create([
            'patient_id' => $patient->id,
            'wa_id' => $patient->phone_number,
            'declared_name' => 'Booked Patient',
            'consent_type' => 'kvkk',
            'policy_version' => 'v1.0',
            'policy_text_hash' => hash('sha256', 'test'),
            'policy_url' => 'http://localhost/kvkk/v1.0',
            'status' => 'accepted',
            'consented_at' => now('UTC'),
        ]);

        app(BookingService::class)->bookSlot($patient->id, $this->slot->id, null, null, BookingSource::Whatsapp, false, $consent->id);

        $this->actingAs($admin)
            ->patchJson(route('schedules.slots.update', $this->slot->id), ['action' => 'make_available'])
            ->assertStatus(422);

        $this->actingAs($admin)
            ->patchJson(route('schedules.slots.update', $this->slot->id), ['action' => 'close_slot'])
            ->assertStatus(422);

        $this->assertSame('booked', $this->slot->fresh()->status);
    }

    public function test_whatsapp_outbound_queue_retry_idempotency_and_booking_recovery_on_api_failure(): void
    {
        Queue::fake();
        config([
            'services.whatsapp.sandbox' => false,
            'services.whatsapp.access_token' => 'real_looking_token_123',
            'services.whatsapp.phone_number_id' => '123456789',
            'services.whatsapp.interactive_send_mode' => 'queue',
        ]);

        $patient = Patient::create([
            'phone_number' => '905557776655',
            'last_registered_name' => 'Queue Patient',
            'kvkk_accepted' => true,
        ]);
        $consent = PatientConsent::create([
            'patient_id' => $patient->id,
            'wa_id' => $patient->phone_number,
            'declared_name' => 'Queue Patient',
            'consent_type' => 'kvkk',
            'policy_version' => 'v1.0',
            'policy_text_hash' => hash('sha256', 'test'),
            'policy_url' => 'http://localhost/kvkk/v1.0',
            'status' => 'accepted',
            'consented_at' => now('UTC'),
        ]);
        WhatsappSession::create([
            'phone_number' => '905557776655',
            'current_step' => 'CONFIRM_BOOKING',
            'payload' => [
                'time_slot_id' => $this->slot->id,
                'patient_name' => 'Queue Patient',
                'patient_consent_id' => $consent->id,
            ],
        ]);

        app(WhatsAppBotEngine::class)->handleIncoming('905557776655', 'CONFIRM_YES', 'CONFIRM_YES', 'wamid.QUEUE_1');

        // Booking committed in DB & outbound message queued
        $this->assertDatabaseHas('appointments', [
            'patient_id' => $patient->id,
            'time_slot_id' => $this->slot->id,
            'status' => 'scheduled',
        ]);
        Queue::assertPushed(SendWhatsAppMessageJob::class, 1);

        // Simulate Meta API 503 (transient) failure on first attempt, then 200 on retry
        Http::fake([
            'graph.facebook.com/*' => Http::sequence()
                ->push(['error' => 'Service Unavailable'], 503)
                ->push(['messages' => [['id' => 'wamid.out.1']]], 200),
        ]);

        $job = new SendWhatsAppMessageJob([
            'messaging_product' => 'whatsapp',
            'to' => '905557776655',
            'type' => 'text',
            'text' => ['body' => 'Confirmed'],
        ], 'idem-key-123');

        try {
            $job->handle(app(WhatsAppCloudService::class));
            $this->fail('Expected RuntimeException on Meta API 503');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('503', $e->getMessage());
        }

        // Simulate permanent failure logging
        Log::shouldReceive('warning')->zeroOrMoreTimes();
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('error')->once();
        $job->failed(new RuntimeException('Meta API Timeout'));

        // Simulate successful retry & duplicate suppression
        $job->handle(app(WhatsAppCloudService::class));
        $job->handle(app(WhatsAppCloudService::class)); // second run must be skipped via idempotency cache

        Http::assertSentCount(2); // 1 failed + 1 succeeded; 3rd skipped by idempotency cache
    }

    public function test_authentication_rate_limiting_blocks_after_five_attempts(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', [
                'email' => 'nobody@clinic.test',
                'password' => 'wrong-pass',
            ])->assertStatus(302);
        }

        $this->post('/login', [
            'email' => 'nobody@clinic.test',
            'password' => 'wrong-pass',
        ])->assertStatus(429);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', [
                'email' => 'api_nobody@clinic.test',
                'password' => 'wrong-pass',
            ])->assertStatus(401);
        }

        $this->postJson('/api/login', [
            'email' => 'api_nobody@clinic.test',
            'password' => 'wrong-pass',
        ])->assertStatus(429);
    }

    public function test_sanctum_token_expiration_and_role_abilities(): void
    {
        $this->assertSame(1440, config('sanctum.expiration'));

        $secretary = User::create([
            'name' => 'Sec API',
            'email' => 'sec_api@clinic.test',
            'password' => Hash::make('Secret@123456'),
            'role' => 'secretary',
            'is_active' => true,
        ]);

        $res = $this->postJson('/api/login', [
            'email' => 'sec_api@clinic.test',
            'password' => 'Secret@123456',
        ])->assertOk();

        $token = $res->json('token');
        $this->assertNotEmpty($token);

        $tokenModel = $secretary->tokens()->firstOrFail();
        $this->assertSame(['appointments:read', 'appointments:write'], $tokenModel->abilities);
        $this->assertFalse($tokenModel->can('admin:write'));

        // Simulate expired token (> 1440 minutes old)
        $tokenModel->forceFill(['created_at' => now()->subMinutes(1445)])->save();

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/excel/appointments/daily')
            ->assertStatus(401);
    }

    public function test_excel_admin_api_mutations_write_audit_logs(): void
    {
        $admin = User::create([
            'name' => 'API Admin',
            'email' => 'api_admin@clinic.test',
            'password' => Hash::make('Admin@123456'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->actingAs($admin, 'sanctum');

        $specRes = $this->postJson('/api/excel/specialties', ['name' => 'Neurology'])
            ->assertStatus(201);
        $specId = $specRes->json('data.id');

        $this->putJson("/api/excel/specialties/{$specId}", ['is_booking_enabled' => false])
            ->assertOk();

        $provRes = $this->postJson('/api/excel/providers', [
            'name' => 'Dr. Layla',
            'specialty_id' => $specId,
        ])->assertStatus(201);
        $provId = $provRes->json('data.id');

        $this->putJson("/api/excel/providers/{$provId}", ['is_active' => false])
            ->assertOk();

        $schedRes = $this->postJson('/api/excel/schedules', [
            'provider_id' => $provId,
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '12:00',
        ])->assertStatus(201);
        $schedId = $schedRes->json('data.id');

        $this->deleteJson("/api/excel/schedules/{$schedId}")
            ->assertOk();

        foreach ([
            'specialty_created',
            'specialty_updated',
            'provider_created',
            'provider_updated',
            'schedule_created',
            'schedule_deleted',
        ] as $action) {
            $this->assertDatabaseHas('audit_logs', [
                'user_id' => $admin->id,
                'action' => $action,
            ]);
        }
    }

    public function test_soft_deleted_patient_can_reregister_via_whatsapp_and_quick_book(): void
    {
        $mock = Mockery::mock(WhatsAppCloudService::class);
        $mock->shouldReceive('sendButtons')->andReturn(true);
        $this->app->instance(WhatsAppCloudService::class, $mock);

        $patient = Patient::create([
            'phone_number' => '905556667788',
            'last_registered_name' => 'Soft Deleted',
            'kvkk_accepted' => true,
        ]);
        $patient->delete();

        app(WhatsAppBotEngine::class)->handleIncoming('905556667788', 'hi', 'hi', 'wamid.RESTORE_1');
        $this->assertNotSoftDeleted('patients', ['phone_number' => '905556667788']);

        // Soft-delete again and restore via DailyDeskController::quickStore
        $patient->fresh()->delete();
        $admin = User::create([
            'name' => 'Desk Admin',
            'email' => 'desk_admin@clinic.test',
            'password' => Hash::make('Admin@123456'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->actingAs($admin)->post(route('desk.quick-book'), [
            'booking_source' => 'desk_in_person',
            'consent_mode' => 'desk_paper',
            'name' => 'Restored Patient',
            'phone' => '905556667788',
            'time_slot_id' => $this->slot->id,
        ])->assertRedirect(route('desk.index'));

        $this->assertNotSoftDeleted('patients', ['phone_number' => '905556667788']);
        $this->assertSame('booked', $this->slot->fresh()->status);
    }

    public function test_webhook_requires_signature_when_real_credentials_configured(): void
    {
        config([
            'services.whatsapp.sandbox' => false,
            'services.whatsapp.access_token' => 'live_token',
            'services.whatsapp.app_secret' => '',
        ]);

        $this->postJson('/api/whatsapp/webhook', ['entry' => []])
            ->assertStatus(500);
    }

    public function test_settings_cache_invalidates_on_update(): void
    {
        Setting::setValue('clinic_name', 'Initial Clinic');
        $this->assertSame('Initial Clinic', Setting::getValue('clinic_name'));

        Setting::setValue('clinic_name', 'Updated Clinic');
        $this->assertSame('Updated Clinic', Setting::getValue('clinic_name'));
    }
}
