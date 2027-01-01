<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Patient;
use App\Models\PatientConsent;
use App\Models\Provider;
use App\Models\Specialty;
use App\Models\TimeSlot;
use App\Models\WhatsappSession;
use App\Services\KvkkPolicyService;
use App\Services\WhatsAppCloudService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Mockery;
use Tests\TestCase;

class KvkkConsentAndNameValidationTest extends TestCase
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
            'name' => 'Dermatology',
            'is_booking_enabled' => true,
        ]);

        $this->provider = Provider::create([
            'specialty_id' => $this->specialty->id,
            'name' => 'Dr. Deniz',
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

    public function test_public_kvkk_routes_render_versions_and_escape_html(): void
    {
        $service = app(KvkkPolicyService::class);
        $v1 = $service->getVersion('v1.0');
        $this->assertNotNull($v1);

        $this->get('/kvkk')
            ->assertOk()
            ->assertSee('v1.0')
            ->assertSee($v1['policy_text_hash']);

        $this->get('/kvkk/v1.0')
            ->assertOk()
            ->assertSee('v1.0')
            ->assertSee($v1['effective_date'])
            ->assertSee('[CLINIC_LEGAL_NAME]');

        $this->get('/kvkk/v99.9')->assertNotFound();

        config([
            'kvkk.versions.v1_xss' => [
                'title' => '<script>alert("xss")</script>',
                'effective_date' => '2027-02-01',
                'body_text' => 'Policy <b>text</b>',
            ],
        ]);

        $this->get('/kvkk/v1_xss')
            ->assertOk()
            ->assertSee('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert("xss")</script>', false);
    }

    public function test_name_validator_accepts_turkish_english_and_rejects_invalid_inputs(): void
    {
        $service = app(KvkkPolicyService::class);

        $accepted = [
            'Ahmet Yılmaz',
            'Ayşe Özdemir',
            'Çağla Şahin',
            'İbrahim Ünal',
            'Işık Öztürk',
            'Ali Koç',
            'Ahmet K Yılmaz',
            'Jean-Luc Picard',
            "O'Connor Smith",
        ];

        foreach ($accepted as $name) {
            $this->assertSame($name, $service->normalizeAndValidateName($name), "Expected valid: {$name}");
        }

        // Preserves Turkish casing verbatim while collapsing multiple spaces
        $this->assertSame('İbrahim   Öztürk' !== '' ? 'İbrahim Öztürk' : '', $service->normalizeAndValidateName('  İbrahim   Öztürk  '));
        $this->assertSame('Işık Çağla Şahin', $service->normalizeAndValidateName("  Işık   Çağla\tŞahin "));

        $rejected = [
            'أحمد محمد',
            'Ahmet 123',
            'Ahmet 😀 Yılmaz',
            'Ahmet',
            'Ahmet_Yilmaz',
            'Ali.Koc',
            'A B',
            'SPEC_1',
        ];

        foreach ($rejected as $invalid) {
            $this->assertNull($service->normalizeAndValidateName($invalid), "Expected rejected: {$invalid}");
        }
    }

    public function test_legacy_arabic_name_is_routed_to_enter_new_name_and_invalid_inputs_stay_in_step(): void
    {
        $mock = Mockery::mock(WhatsAppCloudService::class);
        $mock->shouldReceive('sendButtons')->andReturn(true);
        $this->app->instance(WhatsAppCloudService::class, $mock);

        $phone = '905551110001';
        Patient::create([
            'phone_number' => $phone,
            'last_registered_name' => 'أحمد محمد',
            'kvkk_accepted' => true,
        ]);

        $this->sendWebhookMessage($phone, ['type' => 'text', 'text' => ['body' => 'مرحبا']]);
        $this->sendWebhookMessage($phone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'ACT_BOOK', 'title' => 'حجز موعد جديد']],
        ]);

        $this->assertSame('ENTER_NEW_NAME', WhatsappSession::where('phone_number', $phone)->value('current_step'));

        // Reject Arabic, digits, and interactive IDs
        foreach (['أحمد علي', 'Ahmet 123', 'Ahmet', 'A B'] as $badInput) {
            $this->sendWebhookMessage($phone, ['type' => 'text', 'text' => ['body' => $badInput]]);
            $this->assertSame('ENTER_NEW_NAME', WhatsappSession::where('phone_number', $phone)->value('current_step'));
        }

        $this->sendWebhookMessage($phone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => 'SPEC_1', 'title' => 'Dermatology']],
        ]);
        $this->assertSame('ENTER_NEW_NAME', WhatsappSession::where('phone_number', $phone)->value('current_step'));
    }

    public function test_confirm_existing_name_reprompts_on_unexpected_input(): void
    {
        $mock = Mockery::mock(WhatsAppCloudService::class);
        $mock->shouldReceive('sendButtons')->andReturn(true);
        $this->app->instance(WhatsAppCloudService::class, $mock);

        $phone = '905551110002';
        Patient::create([
            'phone_number' => $phone,
            'last_registered_name' => 'Ahmet Yılmaz',
            'kvkk_accepted' => false,
        ]);

        $this->sendWebhookMessage($phone, ['type' => 'text', 'text' => ['body' => 'hi']]);
        $this->sendWebhookMessage($phone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'ACT_BOOK', 'title' => 'حجز موعد جديد']],
        ]);
        $this->assertSame('CONFIRM_EXISTING_NAME', WhatsappSession::where('phone_number', $phone)->value('current_step'));

        $this->sendWebhookMessage($phone, ['type' => 'text', 'text' => ['body' => 'random text']]);
        $this->assertSame('CONFIRM_EXISTING_NAME', WhatsappSession::where('phone_number', $phone)->value('current_step'));
    }

    public function test_kvkk_button_only_acceptance_proof_persistence_and_append_only_protection(): void
    {
        $service = app(KvkkPolicyService::class);
        $expectedHash = $service->getPolicyHash('v1.0');
        $expectedUrl = $service->getPolicyUrl('v1.0');

        $mock = Mockery::mock(WhatsAppCloudService::class);
        $mock->shouldReceive('sendButtons')->andReturn(true);
        $mock->shouldReceive('sendList')->andReturn(true);
        $mock->shouldReceive('sendText')->andReturn(true);
        $this->app->instance(WhatsAppCloudService::class, $mock);

        $phone = '905551110003';
        $this->sendWebhookMessage($phone, ['type' => 'text', 'text' => ['body' => 'مرحبا']], 'wamid.kvkk.1', '1735689600');
        $this->sendWebhookMessage($phone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'ACT_BOOK', 'title' => 'حجز موعد جديد']],
        ], 'wamid.kvkk.2', '1735689601');
        $this->sendWebhookMessage($phone, ['type' => 'text', 'text' => ['body' => 'İbrahim Ünal']], 'wamid.kvkk.3', '1735689602');

        $this->assertSame('KVKK_CONSENT', WhatsappSession::where('phone_number', $phone)->value('current_step'));

        // Plain text cannot accept KVKK consent
        foreach (['تمام', 'ok', 'موافق'] as $textReply) {
            $this->sendWebhookMessage($phone, ['type' => 'text', 'text' => ['body' => $textReply]]);
            $this->assertSame('KVKK_CONSENT', WhatsappSession::where('phone_number', $phone)->value('current_step'));
        }
        $this->assertSame(0, PatientConsent::count());

        // Accept via KVKK_YES button with wamid + Meta timestamp
        $this->sendWebhookMessage($phone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'KVKK_YES', 'title' => 'أوافق وأتابع']],
        ], 'wamid.kvkk.yes.100', '1735689610');

        $this->assertSame('SELECT_SPECIALTY', WhatsappSession::where('phone_number', $phone)->value('current_step'));

        $patient = Patient::where('phone_number', $phone)->firstOrFail();
        $this->assertTrue($patient->kvkk_accepted);
        $this->assertSame('İbrahim Ünal', $patient->last_registered_name);

        $consent = PatientConsent::firstOrFail();
        $this->assertSame($patient->id, $consent->patient_id);
        $this->assertSame($phone, $consent->wa_id);
        $this->assertSame('İbrahim Ünal', $consent->declared_name);
        $this->assertSame('kvkk', $consent->consent_type);
        $this->assertSame('v1.0', $consent->policy_version);
        $this->assertSame($expectedHash, $consent->policy_text_hash);
        $this->assertSame(64, strlen($consent->policy_text_hash));
        $this->assertSame($expectedUrl, $consent->policy_url);
        $this->assertSame('accepted', $consent->status);
        $this->assertSame('wamid.kvkk.yes.100', $consent->inbound_reply_wamid);
        $this->assertSame('KVKK_YES', $consent->reply_action);
        $this->assertSame('أوافق وأتابع', $consent->reply_title);
        $this->assertSame(1735689610, $consent->meta_timestamp?->timestamp);
        $this->assertNotNull($consent->consented_at);

        // Replaying same wamid must not create duplicate consent rows
        $this->sendWebhookMessage($phone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'KVKK_YES', 'title' => 'أوافق وأتابع']],
        ], 'wamid.kvkk.yes.100', '1735689610');
        $this->assertSame(1, PatientConsent::count());

        // Append-only model guard blocks update and delete
        try {
            $consent->update(['status' => 'withdrawn']);
            $this->fail('Expected LogicException on update');
        } catch (LogicException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        try {
            $consent->delete();
            $this->fail('Expected LogicException on delete');
        } catch (LogicException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
    }

    public function test_kvkk_no_records_declined_consent_without_overwriting_saved_name(): void
    {
        $mock = Mockery::mock(WhatsAppCloudService::class);
        $mock->shouldReceive('sendButtons')->andReturn(true);
        $mock->shouldReceive('sendText')->andReturn(true);
        $this->app->instance(WhatsAppCloudService::class, $mock);

        $phone = '905551110004';
        $patient = Patient::create([
            'phone_number' => $phone,
            'last_registered_name' => 'Ayşe Özdemir',
            'kvkk_accepted' => false,
        ]);

        $this->sendWebhookMessage($phone, ['type' => 'text', 'text' => ['body' => 'hi']]);
        $this->sendWebhookMessage($phone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'ACT_BOOK', 'title' => 'حجز موعد جديد']],
        ]);
        $this->sendWebhookMessage($phone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'NAME_NEW', 'title' => 'تعديل / اسم آخر']],
        ]);
        $this->sendWebhookMessage($phone, ['type' => 'text', 'text' => ['body' => 'Çağla Şahin']]);
        $this->assertSame('KVKK_CONSENT', WhatsappSession::where('phone_number', $phone)->value('current_step'));

        $this->sendWebhookMessage($phone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'KVKK_NO', 'title' => 'لا أوافق']],
        ], 'wamid.kvkk.no.1', '1735689700');

        $this->assertSame('MAIN_MENU', WhatsappSession::where('phone_number', $phone)->value('current_step'));
        $patient->refresh();
        $this->assertFalse($patient->kvkk_accepted);
        $this->assertSame('Ayşe Özdemir', $patient->last_registered_name);

        $consent = PatientConsent::firstOrFail();
        $this->assertSame('declined', $consent->status);
        $this->assertSame('Çağla Şahin', $consent->declared_name);
        $this->assertSame('KVKK_NO', $consent->reply_action);
    }

    public function test_reconsent_triggers_for_name_change_version_bump_legacy_flag_and_withdrawn(): void
    {
        $mock = Mockery::mock(WhatsAppCloudService::class);
        $mock->shouldReceive('sendButtons')->andReturn(true);
        $mock->shouldReceive('sendList')->andReturn(true);
        $this->app->instance(WhatsAppCloudService::class, $mock);

        // 1. Legacy patient with kvkk_accepted=true but zero patient_consents rows -> must prompt KVKK_CONSENT
        $legacyPhone = '905551110005';
        $legacyPatient = Patient::create([
            'phone_number' => $legacyPhone,
            'last_registered_name' => 'Ali Koç',
            'kvkk_accepted' => true,
        ]);

        $this->sendWebhookMessage($legacyPhone, ['type' => 'text', 'text' => ['body' => 'hi']]);
        $this->sendWebhookMessage($legacyPhone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'ACT_BOOK', 'title' => 'حجز موعد جديد']],
        ]);
        $this->sendWebhookMessage($legacyPhone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'NAME_KEEP', 'title' => 'نعم، نفس الاسم']],
        ]);
        $this->assertSame('KVKK_CONSENT', WhatsappSession::where('phone_number', $legacyPhone)->value('current_step'));

        // Accept v1.0 for Ali Koç
        $this->sendWebhookMessage($legacyPhone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'KVKK_YES', 'title' => 'أوافق وأتابع']],
        ], 'wamid.reconsent.1');
        $this->assertSame('SELECT_SPECIALTY', WhatsappSession::where('phone_number', $legacyPhone)->value('current_step'));

        // 2. Returning patient choosing NAME_KEEP with active accepted consent -> skips KVKK_CONSENT
        $this->sendWebhookMessage($legacyPhone, ['type' => 'text', 'text' => ['body' => '0']]);
        $this->sendWebhookMessage($legacyPhone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'ACT_BOOK', 'title' => 'حجز موعد جديد']],
        ]);
        $this->sendWebhookMessage($legacyPhone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'NAME_KEEP', 'title' => 'نعم، نفس الاسم']],
        ]);
        $this->assertSame('SELECT_SPECIALTY', WhatsappSession::where('phone_number', $legacyPhone)->value('current_step'));

        // 3. Returning patient choosing NAME_NEW (different name) -> must re-consent and create a new row
        $this->sendWebhookMessage($legacyPhone, ['type' => 'text', 'text' => ['body' => '0']]);
        $this->sendWebhookMessage($legacyPhone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'ACT_BOOK', 'title' => 'حجز موعد جديد']],
        ]);
        $this->sendWebhookMessage($legacyPhone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'NAME_NEW', 'title' => 'تعديل / اسم آخر']],
        ]);
        $this->sendWebhookMessage($legacyPhone, ['type' => 'text', 'text' => ['body' => 'Işık Öztürk']]);
        $this->assertSame('KVKK_CONSENT', WhatsappSession::where('phone_number', $legacyPhone)->value('current_step'));

        $this->sendWebhookMessage($legacyPhone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'KVKK_YES', 'title' => 'أوافق وأتابع']],
        ], 'wamid.reconsent.2');
        $this->assertSame('SELECT_SPECIALTY', WhatsappSession::where('phone_number', $legacyPhone)->value('current_step'));
        $this->assertSame(2, PatientConsent::where('patient_id', $legacyPatient->id)->count());

        // 4. Policy version bump -> forces re-consent even with NAME_KEEP
        config([
            'kvkk.current_version' => 'v1.1',
            'kvkk.versions.v1.1' => [
                'title' => 'KVKK v1.1',
                'effective_date' => '2027-06-01',
                'body_text' => 'Updated KVKK policy v1.1 text.',
            ],
        ]);

        $this->sendWebhookMessage($legacyPhone, ['type' => 'text', 'text' => ['body' => '0']]);
        $this->sendWebhookMessage($legacyPhone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'ACT_BOOK', 'title' => 'حجز موعد جديد']],
        ]);
        $this->sendWebhookMessage($legacyPhone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'NAME_KEEP', 'title' => 'نعم، نفس الاسم']],
        ]);
        $this->assertSame('KVKK_CONSENT', WhatsappSession::where('phone_number', $legacyPhone)->value('current_step'));

        // 5. Latest row is withdrawn -> forces re-consent
        config(['kvkk.current_version' => 'v1.0']);
        PatientConsent::create([
            'patient_id' => $legacyPatient->id,
            'wa_id' => $legacyPhone,
            'declared_name' => 'Işık Öztürk',
            'consent_type' => 'kvkk',
            'policy_version' => 'v1.0',
            'policy_text_hash' => app(KvkkPolicyService::class)->getPolicyHash('v1.0'),
            'policy_url' => app(KvkkPolicyService::class)->getPolicyUrl('v1.0'),
            'status' => 'withdrawn',
            'consented_at' => now('UTC')->addSecond(),
        ]);

        $this->sendWebhookMessage($legacyPhone, ['type' => 'text', 'text' => ['body' => '0']]);
        $this->sendWebhookMessage($legacyPhone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'ACT_BOOK', 'title' => 'حجز موعد جديد']],
        ]);
        $this->sendWebhookMessage($legacyPhone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'NAME_KEEP', 'title' => 'نعم، نفس الاسم']],
        ]);
        $this->assertSame('KVKK_CONSENT', WhatsappSession::where('phone_number', $legacyPhone)->value('current_step'));
    }

    public function test_full_end_to_end_sequence_preserves_declared_name_to_booking(): void
    {
        $mock = Mockery::mock(WhatsAppCloudService::class);
        $mock->shouldReceive('sendButtons')->andReturn(true);
        $mock->shouldReceive('sendList')->andReturn(true);
        $this->app->instance(WhatsAppCloudService::class, $mock);

        $phone = '905551110006';
        $this->sendWebhookMessage($phone, ['type' => 'text', 'text' => ['body' => 'hi']]);
        $this->sendWebhookMessage($phone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'ACT_BOOK', 'title' => 'حجز موعد جديد']],
        ]);
        $this->sendWebhookMessage($phone, ['type' => 'text', 'text' => ['body' => 'Ahmet K Yılmaz']]);
        $this->sendWebhookMessage($phone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'KVKK_YES', 'title' => 'أوافق وأتابع']],
        ], 'wamid.e2e.kvkk');
        $this->sendWebhookMessage($phone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => 'SPEC_' . $this->specialty->id, 'title' => 'Dermatology']],
        ]);
        $this->sendWebhookMessage($phone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => 'PROV_' . $this->provider->id, 'title' => 'Dr. Deniz']],
        ]);
        $this->sendWebhookMessage($phone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => 'DATE_' . Carbon::tomorrow()->toDateString(), 'title' => Carbon::tomorrow()->toDateString()]],
        ]);
        $this->sendWebhookMessage($phone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => 'SLOT_' . $this->slot->id, 'title' => '10:00']],
        ]);

        $session = WhatsappSession::where('phone_number', $phone)->firstOrFail();
        $this->assertSame('CONFIRM_BOOKING', $session->current_step);
        $this->assertSame('Ahmet K Yılmaz', $session->payload['patient_name'] ?? null);

        $this->sendWebhookMessage($phone, [
            'type' => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'CONFIRM_YES', 'title' => 'تأكيد الحجز']],
        ]);

        $appointment = Appointment::where('time_slot_id', $this->slot->id)->firstOrFail();
        $this->assertSame('scheduled', $appointment->status);
        $this->assertSame('Ahmet K Yılmaz', $appointment->patient->last_registered_name);
    }

    private function sendWebhookMessage(string $from, array $message, ?string $wamid = null, ?string $timestamp = null): void
    {
        if ($wamid !== null) {
            $message['id'] = $wamid;
        }
        if ($timestamp !== null) {
            $message['timestamp'] = $timestamp;
        }

        $body = json_encode([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'messages' => [array_merge(['from' => $from], $message)],
                    ],
                ]],
            ]],
        ]);

        $sig = 'sha256=' . hash_hmac('sha256', $body, 'test_app_secret');

        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X-Hub-Signature-256' => $sig,
        ], $body)->assertOk();
    }
}
