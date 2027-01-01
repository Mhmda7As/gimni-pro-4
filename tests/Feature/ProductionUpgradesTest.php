<?php

namespace Tests\Feature;

use App\Enums\BookingSource;
use App\Enums\ConsentChannel;
use App\Enums\ConsentState;
use App\Enums\WaNotifyStatus;
use App\Enums\WhatsAppDeliveryClass;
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
use App\Models\WhatsappSession;
use App\Services\BookingService;
use App\Services\KvkkPolicyService;
use App\Services\WhatsAppCloudService;
use Carbon\Carbon;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ProductionUpgradesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $secretary;
    private User $accountant;
    private Specialty $specialty;
    private Provider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Cache::flush();

        config([
            'services.whatsapp.verify_token' => 'test_verify_token',
            'services.whatsapp.app_secret' => 'test_app_secret',
            'services.whatsapp.sandbox' => false,
            'services.whatsapp.access_token' => 'secret_token_never_log_me',
            'services.whatsapp.phone_number_id' => '123456789',
            'services.whatsapp.interactive_send_mode' => 'direct',
            'services.whatsapp.reminder_timezone' => 'Asia/Istanbul',
        ]);

        $this->admin = User::create([
            'name' => 'Admin',
            'email' => 'admin@clinic.test',
            'password' => Hash::make('Secret123!'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->secretary = User::create([
            'name' => 'Secretary',
            'email' => 'sec@clinic.test',
            'password' => Hash::make('Secret123!'),
            'role' => 'secretary',
            'is_active' => true,
        ]);

        $this->accountant = User::create([
            'name' => 'Accountant',
            'email' => 'acc@clinic.test',
            'password' => Hash::make('Secret123!'),
            'role' => 'accountant',
            'is_active' => true,
        ]);

        $this->specialty = Specialty::create([
            'name' => 'Cardiology',
            'is_booking_enabled' => true,
        ]);

        $this->provider = Provider::create([
            'specialty_id' => $this->specialty->id,
            'name' => 'Dr. Kemal',
            'title' => 'Dr.',
            'type' => 'doctor',
            'is_recurring' => true,
            'is_active' => true,
        ]);
    }

    public function test_direct_dispatch_option_a_retries_and_redacted_logging(): void
    {
        Queue::fake();

        Http::fake([
            'graph.facebook.com/*' => Http::sequence()
                ->push(['error' => ['code' => 503]], 503)
                ->push(['messages' => [['id' => 'wamid.retry.ok']]], 200)
                ->push(['error' => ['code' => 500]], 500)
                ->push(['error' => ['code' => 190, 'fbtrace_id' => 'fb_123']], 401),
        ]);

        $service = app(WhatsAppCloudService::class);

        // 503 -> 1 inline retry -> 200
        $res1 = $service->sendNow(
            ['messaging_product' => 'whatsapp', 'to' => '905551112233', 'type' => 'text', 'text' => ['body' => 'TopSecretBody']],
            'key-503-ok',
            WhatsAppDeliveryClass::DirectInteractive,
            allowInlineRetry: true
        );
        $this->assertTrue($res1->sent);
        $this->assertSame('wamid.retry.ok', $res1->outboundWamid);
        Queue::assertNothingPushed();

        // 500 -> delivery_unknown, 0 blind retries
        $res2 = $service->sendNow(
            ['messaging_product' => 'whatsapp', 'to' => '905551112233', 'type' => 'text', 'text' => ['body' => 'SecretPatientText']],
            'key-500-unknown',
            WhatsAppDeliveryClass::DirectInteractive,
            allowInlineRetry: true
        );
        $this->assertFalse($res2->sent);
        $this->assertSame('delivery_unknown', $res2->failureClassification);

        // 401 -> permanent_4xx + critical log, 0 retries, redacted log
        Log::shouldReceive('critical')
            ->once()
            ->withArgs(function ($message, $context) {
                $serialized = json_encode($context);
                return !str_contains($serialized, 'secret_token_never_log_me')
                    && !str_contains($serialized, '905551112233')
                    && !str_contains($serialized, 'SecretPatientText')
                    && ($context['recipient_last4'] ?? null) === '2233'
                    && ($context['http_status'] ?? null) === 401;
            });

        $res3 = $service->sendNow(
            ['messaging_product' => 'whatsapp', 'to' => '905551112233', 'type' => 'text', 'text' => ['body' => 'SecretPatientText']],
            'key-401-crit',
            WhatsAppDeliveryClass::DirectInteractive,
            allowInlineRetry: true
        );
        $this->assertFalse($res3->sent);
        $this->assertSame('permanent_4xx', $res3->failureClassification);

        Http::assertSentCount(4); // 2 for 503->200, 1 for 500, 1 for 401
    }

    public function test_auto_guard_burst_media_noise_idle_and_statuses(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out.1']]], 200),
        ]);

        $phone = '905559990011';

        // 1. Media cooldown: 2 media messages in 2 minutes -> only 1 reply
        $this->sendSignedWebhook($phone, ['id' => 'wamid.m1', 'type' => 'image', 'image' => ['id' => 'img1']]);
        $this->sendSignedWebhook($phone, ['id' => 'wamid.m2', 'type' => 'audio', 'audio' => ['id' => 'aud1']]);
        Http::assertSentCount(1);

        // 2. Noise shield on MAIN_MENU: hit 1 normal, hits 2-3 nudge, hit 4 silent, '0' bypasses
        $this->sendSignedWebhook($phone, ['id' => 'wamid.n0', 'type' => 'text', 'text' => ['body' => 'مرحبا']]); // creates session & sends menu (count 2)
        $this->sendSignedWebhook($phone, ['id' => 'wamid.n1', 'type' => 'text', 'text' => ['body' => 'blah1']]); // hit 1 (count 3)
        $this->sendSignedWebhook($phone, ['id' => 'wamid.n2', 'type' => 'text', 'text' => ['body' => 'blah2']]); // hit 2 nudge (count 4)
        $this->sendSignedWebhook($phone, ['id' => 'wamid.n3', 'type' => 'text', 'text' => ['body' => 'blah3']]); // hit 3 nudge (count 5)
        $this->sendSignedWebhook($phone, ['id' => 'wamid.n4', 'type' => 'text', 'text' => ['body' => 'blah4']]); // hit 4 silent (count still 5)
        $this->sendSignedWebhook($phone, ['id' => 'wamid.n5', 'type' => 'text', 'text' => ['body' => 'blah5']]); // silenced (count still 5)
        Http::assertSentCount(5);

        // '0' bypasses silence and resets menu
        $this->sendSignedWebhook($phone, ['id' => 'wamid.reset', 'type' => 'text', 'text' => ['body' => '0']]);
        Http::assertSentCount(6);

        // 3. Idle session auto-reset
        WhatsappSession::where('phone_number', $phone)->update([
            'current_step' => 'SELECT_SPECIALTY',
            'updated_at' => now()->subMinutes(60),
        ]);
        $this->sendSignedWebhook($phone, ['id' => 'wamid.idle', 'type' => 'text', 'text' => ['body' => 'SPEC_1']]);
        $this->assertSame('MAIN_MENU', WhatsappSession::where('phone_number', $phone)->value('current_step'));

        // 4. statuses[] failed webhook flips wa_notify_status without triggering bot reply
        $patient = Patient::create(['phone_number' => '905559990022', 'last_registered_name' => 'Ali Koç', 'kvkk_accepted' => true]);
        $consent = $this->createConsent($patient, ConsentChannel::WhatsappDigital);
        $slot = TimeSlot::create([
            'provider_id' => $this->provider->id,
            'date' => Carbon::tomorrow()->toDateString(),
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
            'status' => 'available',
        ]);
        $apt = app(BookingService::class)->bookSlot($patient->id, $slot->id, null, null, BookingSource::Whatsapp, false, $consent->id);
        $apt->update(['wa_notify_status' => WaNotifyStatus::Sent->value, 'wa_notify_wamid' => 'wamid.track.999']);

        $sentBeforeStatus = count(Http::recorded());
        $statusPayload = json_encode([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'statuses' => [[
                            'id' => 'wamid.track.999',
                            'status' => 'failed',
                        ]],
                    ],
                ]],
            ]],
        ]);
        $sig = 'sha256=' . hash_hmac('sha256', $statusPayload, 'test_app_secret');
        $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X-Hub-Signature-256' => $sig,
        ], $statusPayload)->assertOk();

        $this->assertSame(WaNotifyStatus::Failed->value, $apt->fresh()->wa_notify_status);
        $this->assertCount($sentBeforeStatus, Http::recorded());
    }

    public function test_three_channels_booking_guard_print_and_manual_desk_actions(): void
    {
        $today = Carbon::today()->toDateString();
        $slot1 = TimeSlot::create(['provider_id' => $this->provider->id, 'date' => $today, 'start_time' => '23:30:00', 'end_time' => '23:45:00', 'status' => 'available']);
        $slot2 = TimeSlot::create(['provider_id' => $this->provider->id, 'date' => $today, 'start_time' => '23:45:00', 'end_time' => '23:55:00', 'status' => 'available']);

        // 1. BookingService hard guard: Whatsapp rejects without patientConsentId
        $p1 = Patient::create(['phone_number' => '905552220001', 'last_registered_name' => 'Ahmet Yılmaz', 'kvkk_accepted' => true]);
        try {
            app(BookingService::class)->bookSlot($p1->id, $slot1->id);
            $this->fail('Expected DomainException when patientConsentId is missing.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('KVKK consent', $e->getMessage());
        }

        // 2. Desk in-person with desk_paper + walk-in without phone
        $this->actingAs($this->secretary)
            ->post('/daily-desk/quick-book', [
                'booking_source' => 'desk_in_person',
                'name' => 'İbrahim Ünal',
                'phone' => '',
                'time_slot_id' => $slot1->id,
                'consent_mode' => 'desk_paper',
                'staff_comment' => 'Walk-in patient',
            ])
            ->assertRedirect(route('desk.index'));

        $deskApt = Appointment::where('time_slot_id', $slot1->id)->firstOrFail();
        $this->assertSame(BookingSource::DeskInPerson->value, $deskApt->booking_source);
        $this->assertSame(ConsentState::VerifiedPaper->value, $deskApt->consent_state);
        $this->assertNotNull($deskApt->patientConsent->paper_ref);
        $this->assertNull($deskApt->patientConsent->inbound_reply_wamid);
        $this->assertSame($this->secretary->id, $deskApt->patientConsent->recorded_by_user_id);

        // Printable form requires auth and renders paper_ref in <title>
        $this->get("/daily-desk/appointments/{$deskApt->id}/kvkk-print")
            ->assertOk()
            ->assertSee("<title>{$deskApt->patientConsent->paper_ref}</title>", false)
            ->assertSee('v1.0')
            ->assertSee('İbrahim Ünal');

        // 3. Phone hold booking -> pending_checkin, kvkk_accepted stays false, sends one-time notice; failed Meta sets wa_notify_status=failed
        Http::fake([
            'graph.facebook.com/*' => Http::sequence()
                ->push(['error' => ['code' => 500]], 500)
                ->push(['messages' => [['id' => 'wamid.manual.ok']]], 200),
        ]);

        $this->actingAs($this->secretary)
            ->post('/daily-desk/quick-book', [
                'booking_source' => 'phone',
                'name' => 'Provisional Caller',
                'phone' => '905552220002',
                'time_slot_id' => $slot2->id,
                'send_whatsapp' => '1',
            ])
            ->assertRedirect(route('desk.index'));

        $phoneApt = Appointment::where('time_slot_id', $slot2->id)->firstOrFail();
        $this->assertSame(BookingSource::Phone->value, $phoneApt->booking_source);
        $this->assertSame(ConsentState::PendingCheckin->value, $phoneApt->consent_state);
        $this->assertNull($phoneApt->patient_consent_id);
        $this->assertFalse($phoneApt->patient->kvkk_accepted);
        $this->assertSame(WaNotifyStatus::Failed->value, $phoneApt->wa_notify_status);

        // Manual resend succeeds with fresh key
        $this->actingAs($this->secretary)
            ->postJson("/daily-desk/appointments/{$phoneApt->id}/resend-wa")
            ->assertOk()
            ->assertJson(['wa_notify_status' => 'sent']);

        // Mark phone notified
        $this->actingAs($this->secretary)
            ->postJson("/daily-desk/appointments/{$phoneApt->id}/mark-phone-notified")
            ->assertOk()
            ->assertJson(['wa_notify_status' => 'notified_by_phone']);

        // Accountant blocked (403)
        $this->actingAs($this->accountant)
            ->postJson("/daily-desk/appointments/{$phoneApt->id}/resend-wa")
            ->assertForbidden();
    }

    public function test_desk_paper_rebooking_same_slot_uses_unique_appointment_references(): void
    {
        $today = Carbon::today()->toDateString();
        $slot = TimeSlot::create([
            'provider_id' => $this->provider->id,
            'date' => $today,
            'start_time' => '23:30:00',
            'end_time' => '23:45:00',
            'status' => 'available',
        ]);

        $this->actingAs($this->secretary)
            ->post('/daily-desk/quick-book', [
                'booking_source' => 'desk_in_person',
                'name' => 'İbrahim Ünal',
                'phone' => '',
                'time_slot_id' => $slot->id,
                'consent_mode' => 'desk_paper',
            ])
            ->assertRedirect(route('desk.index'));

        $firstAppointment = Appointment::where('time_slot_id', $slot->id)->firstOrFail();
        $firstConsent = $firstAppointment->patientConsent;

        Setting::setValue('cancellation_cooldown_minutes', '0');
        app(BookingService::class)->cancelAppointment($firstAppointment->id, 'Rebook test', $this->secretary->id);

        $this->actingAs($this->secretary)
            ->post('/daily-desk/quick-book', [
                'booking_source' => 'desk_in_person',
                'name' => 'Ayşe Özdemir',
                'phone' => '905552220003',
                'time_slot_id' => $slot->id,
                'consent_mode' => 'desk_paper',
            ])
            ->assertRedirect(route('desk.index'));

        $secondAppointment = Appointment::where('time_slot_id', $slot->id)
            ->where('id', '!=', $firstAppointment->id)
            ->firstOrFail();
        $secondConsent = $secondAppointment->patientConsent;

        $this->assertMatchesRegularExpression('/^KVKK-' . preg_quote($today, '/') . '-A\d{5,}$/', $firstConsent->paper_ref);
        $this->assertMatchesRegularExpression('/^KVKK-' . preg_quote($today, '/') . '-A\d{5,}$/', $secondConsent->paper_ref);
        $this->assertNotSame($firstConsent->paper_ref, $secondConsent->paper_ref);

        foreach ([$firstConsent, $secondConsent] as $consent) {
            try {
                $consent->update(['status' => 'withdrawn']);
                $this->fail('Expected LogicException when updating a paper consent.');
            } catch (\LogicException $exception) {
                $this->assertStringContainsString('append-only', $exception->getMessage());
            }

            try {
                $consent->delete();
                $this->fail('Expected LogicException when deleting a paper consent.');
            } catch (\LogicException $exception) {
                $this->assertStringContainsString('append-only', $exception->getMessage());
            }
        }
    }

    public function test_desk_notifications_send_synchronously_in_queue_mode(): void
    {
        config(['services.whatsapp.interactive_send_mode' => 'queue']);
        Queue::fake();
        Http::fake([
            'graph.facebook.com/*' => Http::sequence()
                ->push(['error' => ['code' => 500]], 500)
                ->push(['error' => ['code' => 500]], 500)
                ->push(['error' => ['code' => 500]], 500)
                ->push(['error' => ['code' => 500]], 500),
        ]);

        $tomorrow = Carbon::tomorrow()->toDateString();
        $deskSlot = TimeSlot::create([
            'provider_id' => $this->provider->id,
            'date' => $tomorrow,
            'start_time' => '10:00:00',
            'end_time' => '10:15:00',
            'status' => 'available',
        ]);
        $phoneSlot = TimeSlot::create([
            'provider_id' => $this->provider->id,
            'date' => $tomorrow,
            'start_time' => '10:30:00',
            'end_time' => '10:45:00',
            'status' => 'available',
        ]);

        $this->actingAs($this->secretary)
            ->post('/daily-desk/quick-book', [
                'booking_source' => 'desk_in_person',
                'name' => 'İbrahim Ünal',
                'phone' => '905552220004',
                'time_slot_id' => $deskSlot->id,
                'consent_mode' => 'desk_paper',
                'send_whatsapp' => '1',
            ])
            ->assertRedirect(route('desk.index'));
        $deskAppointment = Appointment::where('time_slot_id', $deskSlot->id)->firstOrFail();
        $this->assertSame(WaNotifyStatus::Failed->value, $deskAppointment->wa_notify_status);

        $this->actingAs($this->secretary)
            ->post('/daily-desk/quick-book', [
                'booking_source' => 'phone',
                'name' => 'Phone Patient',
                'phone' => '905552220005',
                'time_slot_id' => $phoneSlot->id,
                'send_whatsapp' => '1',
            ])
            ->assertRedirect(route('desk.index'));
        $phoneAppointment = Appointment::where('time_slot_id', $phoneSlot->id)->firstOrFail();
        $this->assertSame(WaNotifyStatus::Failed->value, $phoneAppointment->wa_notify_status);

        $this->actingAs($this->secretary)
            ->postJson("/daily-desk/appointments/{$phoneAppointment->id}/resend-wa")
            ->assertStatus(502)
            ->assertJson(['wa_notify_status' => WaNotifyStatus::Failed->value]);

        $this->actingAs($this->secretary)
            ->patchJson("/daily-desk/appointments/{$deskAppointment->id}/status", [
                'status' => 'cancelled',
                'cancel_reason' => 'Provider unavailable',
            ])
            ->assertOk()
            ->assertJson([
                'status' => 'cancelled',
                'wa_notify_status' => WaNotifyStatus::Failed->value,
            ]);

        $this->assertSame(WaNotifyStatus::Failed->value, $deskAppointment->fresh()->wa_notify_status);
        $this->assertSame(WaNotifyStatus::Failed->value, $phoneAppointment->fresh()->wa_notify_status);
        Http::assertSentCount(4);
        Queue::assertNothingPushed();
    }

    public function test_decline_kvkk_at_checkin_and_eod_cleanup_preserve_future_and_returning(): void
    {
        $tz = 'Asia/Istanbul';
        $today = now($tz)->toDateString();
        $tomorrow = now($tz)->addDay()->toDateString();

        $todaySlot = TimeSlot::create(['provider_id' => $this->provider->id, 'date' => $today, 'start_time' => '23:10:00', 'end_time' => '23:20:00', 'status' => 'available']);
        $futureSlot = TimeSlot::create(['provider_id' => $this->provider->id, 'date' => $tomorrow, 'start_time' => '11:00:00', 'end_time' => '11:30:00', 'status' => 'available']);
        $declineSlot = TimeSlot::create(['provider_id' => $this->provider->id, 'date' => $tomorrow, 'start_time' => '12:00:00', 'end_time' => '12:30:00', 'status' => 'available']);

        $newCaller = Patient::create(['phone_number' => '905553330001', 'last_registered_name' => 'Temp Caller', 'kvkk_accepted' => false]);
        $futureCaller = Patient::create(['phone_number' => '905553330002', 'last_registered_name' => 'Future Caller', 'kvkk_accepted' => false]);
        $declineCaller = Patient::create(['phone_number' => '905553330003', 'last_registered_name' => 'Decline Caller', 'kvkk_accepted' => false]);

        $todayPhoneApt = app(BookingService::class)->bookSlot($newCaller->id, $todaySlot->id, null, $this->secretary->id, BookingSource::Phone, true);
        $futurePhoneApt = app(BookingService::class)->bookSlot($futureCaller->id, $futureSlot->id, null, $this->secretary->id, BookingSource::Phone, true);
        $declineApt = app(BookingService::class)->bookSlot($declineCaller->id, $declineSlot->id, null, $this->secretary->id, BookingSource::Phone, true, null, 'Temp note');

        // 1. Decline KVKK at check-in -> releases slot, cancels appointment, logs non-PII audit
        $this->actingAs($this->secretary)
            ->postJson("/daily-desk/appointments/{$declineApt->id}/check-in", ['action' => 'decline_kvkk'])
            ->assertOk();

        $this->assertSame('available', $declineSlot->fresh()->status);
        $this->assertSame('cancelled', $declineApt->fresh()->status);
        $this->assertSame(ConsentState::Declined->value, $declineApt->fresh()->consent_state);
        $this->assertNull($declineApt->fresh()->staff_comment);
        $this->assertDatabaseHas('audit_logs', ['action' => 'kvkk_declined_by_patient_no_data_retained']);

        // 2. EOD cleanup expires today's pending phone hold, cleans orphaned provisional patient, leaves future hold intact, sends 0 WhatsApp
        $this->artisan('appointments:expire-pending-phone')->assertExitCode(0);

        $this->assertNull(Appointment::withTrashed()->find($todayPhoneApt->id));
        $this->assertSame('available', $todaySlot->fresh()->status);
        $this->assertNull(Patient::withTrashed()->find($newCaller->id));

        $this->assertNotNull(Appointment::find($futurePhoneApt->id));
        $this->assertSame('booked', $futureSlot->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_dynamic_reminder_waves_and_cancellation_reason_apology(): void
    {
        Queue::fake();

        // 1. Settings validation: < 15 min gap rejected
        $this->actingAs($this->admin)
            ->put('/admin/settings', [
                'clinic_name' => 'Test Clinic',
                'auto_ban_no_show_limit' => 3,
                'auto_ban_days' => 30,
                'cancellation_cooldown_minutes' => 10,
                'reminders_enabled' => '1',
                'reminder_wave_times' => ['09:00', '09:10'],
            ])
            ->assertSessionHasErrors('reminder_wave_times');

        // Valid waves
        $this->actingAs($this->admin)
            ->put('/admin/settings', [
                'clinic_name' => 'Test Clinic',
                'global_booking_enabled' => '1',
                'auto_ban_no_show_limit' => 3,
                'auto_ban_days' => 30,
                'cancellation_cooldown_minutes' => 10,
                'reminders_enabled' => '1',
                'reminder_wave_times' => ['14:00', '09:00'],
            ])
            ->assertSessionDoesntHaveErrors();

        $tz = 'Asia/Istanbul';
        $today = now($tz)->toDateString();
        Carbon::setTestNow(Carbon::createFromFormat('Y-m-d H:i', "{$today} 14:02", $tz));

        $slot1400 = TimeSlot::create(['provider_id' => $this->provider->id, 'date' => $today, 'start_time' => '14:30:00', 'end_time' => '15:00:00', 'status' => 'available']);
        $slotPhone = TimeSlot::create(['provider_id' => $this->provider->id, 'date' => $today, 'start_time' => '15:30:00', 'end_time' => '16:00:00', 'status' => 'available']);

        $verifiedPatient = Patient::create(['phone_number' => '905554440001', 'last_registered_name' => 'Ayşe Özdemir', 'kvkk_accepted' => true]);
        $consent = $this->createConsent($verifiedPatient, ConsentChannel::WhatsappDigital);
        $verifiedApt = app(BookingService::class)->bookSlot($verifiedPatient->id, $slot1400->id, null, null, BookingSource::Whatsapp, false, $consent->id);

        $pendingPatient = Patient::create(['phone_number' => '905554440002', 'last_registered_name' => 'Phone Hold', 'kvkk_accepted' => false]);
        app(BookingService::class)->bookSlot($pendingPatient->id, $slotPhone->id, null, $this->secretary->id, BookingSource::Phone, true);

        $this->artisan('appointments:send-reminder-waves')->assertExitCode(0);

        // Only the verified appointment is queued; pending_checkin phone hold is excluded; no raw PII in payload
        Queue::assertPushedOn('deferred', SendWhatsAppMessageJob::class);
        Queue::assertPushed(SendWhatsAppMessageJob::class, 1);
        Queue::assertPushed(SendWhatsAppMessageJob::class, function (SendWhatsAppMessageJob $job) use ($verifiedApt) {
            $serialized = json_encode($job->payload);
            return ($job->payload['kind'] ?? null) === 'reminder_wave'
                && ($job->payload['appointment_id'] ?? null) === $verifiedApt->id
                && !str_contains($serialized, 'Ayşe Özdemir')
                && !str_contains($serialized, '905554440001');
        });

        // 2. Cancellation reason + instant WhatsApp apology
        Carbon::setTestNow();
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.cancel.1']]], 200),
        ]);

        $this->actingAs($this->secretary)
            ->patchJson("/daily-desk/appointments/{$verifiedApt->id}/status", [
                'status' => 'cancelled',
                'cancel_reason' => 'اعتذار الطبيب لظرف طارئ',
            ])
            ->assertOk()
            ->assertJson(['status' => 'cancelled', 'wa_notify_status' => 'sent']);

        $this->assertDatabaseHas('audit_logs', ['action' => 'appointment_cancelled']);
        $latestAudit = AuditLog::where('action', 'appointment_cancelled')->latest('id')->firstOrFail();
        $this->assertSame('اعتذار الطبيب لظرف طارئ', $latestAudit->new_values['cancel_reason'] ?? null);
    }

    private function createConsent(Patient $patient, ConsentChannel $channel): PatientConsent
    {
        return PatientConsent::create([
            'patient_id' => $patient->id,
            'wa_id' => $patient->phone_number,
            'declared_name' => $patient->last_registered_name ?? 'Test Patient',
            'consent_type' => 'kvkk',
            'consent_channel' => $channel->value,
            'policy_version' => 'v1.0',
            'policy_text_hash' => app(KvkkPolicyService::class)->getPolicyHash('v1.0'),
            'policy_url' => app(KvkkPolicyService::class)->getPolicyUrl('v1.0'),
            'status' => 'accepted',
            'consented_at' => now('UTC'),
        ]);
    }

    private function sendSignedWebhook(string $from, array $message): void
    {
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
