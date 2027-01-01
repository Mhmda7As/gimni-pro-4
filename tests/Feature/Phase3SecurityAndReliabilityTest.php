<?php

namespace Tests\Feature;

use App\Enums\BookingSource;
use App\Models\Patient;
use App\Models\PatientConsent;
use App\Models\Provider;
use App\Models\Specialty;
use App\Models\TimeSlot;
use App\Models\User;
use App\Models\WhatsappProcessedMessage;
use App\Models\WhatsappSession;
use App\Services\BookingService;
use App\Services\WhatsAppCloudService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class Phase3SecurityAndReliabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.whatsapp.app_secret' => '']);
    }

    private function createUser(string $email, string $role = 'admin', string $password = 'Secret123!'): User
    {
        $user = new User();
        $user->name = 'Test ' . ucfirst($role);
        $user->email = $email;
        $user->password = Hash::make($password);
        $user->role = $role;
        $user->is_active = true;
        $user->save();

        return $user;
    }

    private function webhookPayload(string $wamid, string $from, string $text): array
    {
        return [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'messages' => [[
                            'id' => $wamid,
                            'from' => $from,
                            'type' => 'text',
                            'text' => ['body' => $text],
                        ]],
                    ],
                ]],
            ]],
        ];
    }

    public function test_task1_same_wamid_delivered_twice_is_processed_only_once(): void
    {
        $cloudSpy = Mockery::spy(WhatsAppCloudService::class);
        $this->app->instance(WhatsAppCloudService::class, $cloudSpy);

        $payload = $this->webhookPayload('wamid.dup.1001', '905551112233', 'مرحبا');

        $this->postJson('/api/whatsapp/webhook', $payload)->assertStatus(200);
        $this->postJson('/api/whatsapp/webhook', $payload)->assertStatus(200);

        $this->assertSame(1, WhatsappProcessedMessage::where('wamid', 'wamid.dup.1001')->count());
        $this->assertSame(1, WhatsappSession::where('phone_number', '905551112233')->count());
        $cloudSpy->shouldHaveReceived('sendButtons')->once();
    }

    public function test_task1_new_phone_without_session_creates_session_and_locks_safely(): void
    {
        $cloudSpy = Mockery::spy(WhatsAppCloudService::class);
        $this->app->instance(WhatsAppCloudService::class, $cloudSpy);

        $this->postJson('/api/whatsapp/webhook', $this->webhookPayload('wamid.new.2001', '905559998877', 'مرحبا'))
            ->assertStatus(200);

        $this->assertDatabaseHas('whatsapp_sessions', [
            'phone_number' => '905559998877',
            'current_step' => 'MAIN_MENU',
        ]);
        $this->assertDatabaseHas('whatsapp_processed_messages', [
            'wamid' => 'wamid.new.2001',
            'status' => 'processed',
        ]);
    }

    public function test_task1_failed_processing_keeps_committed_wamid_and_returns_200(): void
    {
        $cloudMock = Mockery::mock(WhatsAppCloudService::class);
        $cloudMock->shouldReceive('sendButtons')
            ->once()
            ->andThrow(new RuntimeException('Simulated transient Meta API failure'));
        $this->app->instance(WhatsAppCloudService::class, $cloudMock);

        $payload = $this->webhookPayload('wamid.retry.3001', '905554443322', 'مرحبا');

        // Post-commit Meta failure must not roll back or delete committed wamid, and must return 200 to Meta
        $this->postJson('/api/whatsapp/webhook', $payload)->assertStatus(200);
        $this->assertDatabaseHas('whatsapp_processed_messages', [
            'wamid' => 'wamid.retry.3001',
            'status' => 'processed',
        ]);
    }

    public function test_task2_cannot_make_booked_slot_available_or_close_it(): void
    {
        $admin = $this->createUser('admin.slot@clinic.test', 'admin');
        $specialty = Specialty::create(['name' => 'Cardiology', 'is_booking_enabled' => true]);
        $provider = Provider::create([
            'name' => 'Dr. Test',
            'type' => 'doctor',
            'specialty_id' => $specialty->id,
            'is_active' => true,
        ]);
        $slot = TimeSlot::create([
            'provider_id' => $provider->id,
            'date' => now()->addDay()->toDateString(),
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
            'status' => 'available',
        ]);
        $patient = Patient::create(['phone_number' => '905551234567', 'kvkk_accepted' => true]);
        $consent = PatientConsent::create([
            'patient_id' => $patient->id,
            'wa_id' => $patient->phone_number,
            'declared_name' => 'Test Patient',
            'consent_type' => 'kvkk',
            'policy_version' => 'v1.0',
            'policy_text_hash' => hash('sha256', 'test'),
            'policy_url' => 'http://localhost/kvkk/v1.0',
            'status' => 'accepted',
            'consented_at' => now('UTC'),
        ]);

        app(BookingService::class)->bookSlot($patient->id, $slot->id, null, null, BookingSource::Whatsapp, false, $consent->id);

        // Attempt to make booked slot available
        $this->actingAs($admin)
            ->patchJson("/schedules/slots/{$slot->id}", ['action' => 'make_available'])
            ->assertStatus(422);

        $this->assertSame('booked', $slot->fresh()->status);

        // Attempt to close/delete booked slot
        $this->actingAs($admin)
            ->patchJson("/schedules/slots/{$slot->id}", ['action' => 'close_slot'])
            ->assertStatus(422);

        $this->assertNull($slot->fresh()->deleted_at);
    }

    public function test_task2_available_slot_update_and_cooldown_preserved(): void
    {
        $admin = $this->createUser('admin.cool@clinic.test', 'admin');
        $specialty = Specialty::create(['name' => 'Dermatology', 'is_booking_enabled' => true]);
        $provider = Provider::create([
            'name' => 'Dr. Skin',
            'type' => 'doctor',
            'specialty_id' => $specialty->id,
            'is_active' => true,
        ]);
        $slot = TimeSlot::create([
            'provider_id' => $provider->id,
            'date' => now()->addDay()->toDateString(),
            'start_time' => '11:00:00',
            'end_time' => '11:30:00',
            'status' => 'cooldown',
            'available_at' => now()->addMinutes(10),
        ]);

        // Unbooked cooldown slot can be manually reopened by staff
        $this->actingAs($admin)
            ->patchJson("/schedules/slots/{$slot->id}", ['action' => 'make_available'])
            ->assertStatus(200);

        $this->assertSame('available', $slot->fresh()->status);

        // Normal booking + cancellation still enforces cooldown
        $patient = Patient::create(['phone_number' => '905557654321', 'kvkk_accepted' => true]);
        $consent = PatientConsent::create([
            'patient_id' => $patient->id,
            'wa_id' => $patient->phone_number,
            'declared_name' => 'Test Patient Two',
            'consent_type' => 'kvkk',
            'policy_version' => 'v1.0',
            'policy_text_hash' => hash('sha256', 'test'),
            'policy_url' => 'http://localhost/kvkk/v1.0',
            'status' => 'accepted',
            'consented_at' => now('UTC'),
        ]);
        $apt = app(BookingService::class)->bookSlot($patient->id, $slot->id, null, null, BookingSource::Whatsapp, false, $consent->id);
        app(BookingService::class)->cancelAppointment($apt->id);

        $this->assertSame('cooldown', $slot->fresh()->status);
        $this->assertNotNull($slot->fresh()->available_at);
    }

    public function test_task3_api_login_rate_limiting_blocks_excessive_and_case_varied_attempts(): void
    {
        $this->createUser('doctor@clinic.test', 'admin', 'Secret123!');

        $variants = [
            'doctor@clinic.test',
            'DOCTOR@clinic.test',
            ' Doctor@Clinic.Test ',
            'doctor@CLINIC.test',
            'DOCTOR@CLINIC.TEST',
        ];

        foreach ($variants as $emailVariant) {
            $this->postJson('/api/login', [
                'email' => $emailVariant,
                'password' => 'wrong-password',
            ])->assertStatus(401);
        }

        // 6th attempt with different casing must still hit 429 Too Many Requests
        $this->postJson('/api/login', [
            'email' => 'DoCtOr@cLiNiC.tEsT',
            'password' => 'Secret123!',
        ])->assertStatus(429);
    }

    public function test_task3_web_login_rate_limiting_blocks_excessive_and_case_varied_attempts(): void
    {
        $this->createUser('secretary@clinic.test', 'secretary', 'Secret123!');

        $variants = [
            'secretary@clinic.test',
            'SECRETARY@clinic.test',
            ' Secretary@Clinic.Test ',
            'secretary@CLINIC.test',
            'SECRETARY@CLINIC.TEST',
        ];

        foreach ($variants as $emailVariant) {
            $this->post('/login', [
                'email' => $emailVariant,
                'password' => 'wrong-password',
            ])->assertStatus(302);
        }

        // 6th attempt with different casing must hit 429 Too Many Requests
        $this->post('/login', [
            'email' => 'SeCrEtArY@cLiNiC.tEsT',
            'password' => 'Secret123!',
        ])->assertStatus(429);
    }

    public function test_task3_webhook_allows_normal_burst_and_retries_without_premature_429(): void
    {
        $cloudSpy = Mockery::spy(WhatsAppCloudService::class);
        $this->app->instance(WhatsAppCloudService::class, $cloudSpy);

        for ($i = 1; $i <= 25; $i++) {
            $this->postJson('/api/whatsapp/webhook', $this->webhookPayload("wamid.burst.{$i}", '905550001122', 'مرحبا'))
                ->assertStatus(200);
        }
    }
}