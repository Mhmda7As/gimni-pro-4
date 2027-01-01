<?php

namespace App\Services;

use App\Enums\BookingSource;
use App\Enums\ConsentChannel;
use App\Enums\WaNotifyStatus;
use App\Enums\WhatsAppDeliveryClass;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\PatientConsent;
use App\Models\Provider;
use App\Models\Setting;
use App\Models\Specialty;
use App\Models\TimeSlot;
use App\Models\WhatsappProcessedMessage;
use App\Models\WhatsappSession;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WhatsAppBotEngine
{
    /** @var array<int, array<string, mixed>> */
    private array $outbox = [];

    public function __construct(
        private readonly WhatsAppCloudService $whatsapp,
        private readonly BookingService $bookingService,
        private readonly KvkkPolicyService $kvkkPolicy
    ) {}

    /**
     * Entry point for every incoming WhatsApp message or interactive reply.
     */
    public function handleIncoming(
        string $phoneNumber,
        string $inputId,
        string $inputText,
        ?string $wamid = null,
        ?string $metaTimestamp = null
    ): void
    {
        $cleanPhone = preg_replace('/\D+/', '', $phoneNumber);
        $clinicName = Setting::getValue('clinic_name', 'العيادة الطبية');

        // 1. Check Global Booking Switch
        if (Setting::getValue('global_booking_enabled', '1') !== '1') {
            $this->whatsapp->sendText(
                $cleanPhone,
                "مرحباً بك في {$clinicName}.\nنظام الحجز التلقائي متوقف مؤقتاً في الوقت الحالي. يرجى التواصل مع الاستقبال."
            );
            return;
        }

        // 2. Find or initialize Patient & Check Ban Status
        $patient = $this->firstOrCreatePatient($cleanPhone);

        if ($patient->isCurrentlyBanned()) {
            $untilMsg = $patient->banned_until
                ? 'حتى تاريخ ' . $patient->banned_until->format('Y-m-d H:i')
                : 'بشكل دائم';
            $this->whatsapp->sendText(
                $cleanPhone,
                "عذراً، تم إيقاف إمكانية الحجز لهذا الرقم ({$untilMsg}) بسبب تكرار عدم الحضور للمواعيد المحجوزة. يرجى مراجعة إدارة العيادة."
            );
            return;
        }

        // Ensure session row exists before acquiring row-level lock
        $this->ensureSessionExists($cleanPhone);

        // 3. Short transaction with atomic wamid idempotency & pessimistic row lock on the session row.
        // External Meta API calls are queued in $this->outbox and dispatched AFTER commit.
        $messagesToSend = DB::transaction(function () use ($cleanPhone, $inputId, $inputText, $clinicName, $wamid, $metaTimestamp) {
            $this->outbox = [];

            if ($wamid !== null && $wamid !== '') {
                try {
                    WhatsappProcessedMessage::create([
                        'wamid' => $wamid,
                        'phone_number' => $cleanPhone,
                        'status' => 'processed',
                        'processed_at' => now(),
                    ]);
                } catch (UniqueConstraintViolationException $e) {
                    Log::info('Duplicate WhatsApp wamid skipped.', ['wamid' => $wamid]);
                    return [];
                } catch (QueryException $e) {
                    $sqlState = $e->errorInfo[0] ?? $e->getCode();
                    $driverCode = $e->errorInfo[1] ?? null;
                    if (in_array((string) $sqlState, ['23000', '23505'], true) || in_array((int) $driverCode, [1062, 19], true)) {
                        Log::info('Duplicate WhatsApp wamid skipped.', ['wamid' => $wamid]);
                        return [];
                    }
                    throw $e;
                }
            }

            $patient = Patient::where('phone_number', $cleanPhone)->lockForUpdate()->firstOrFail();
            $session = WhatsappSession::where('phone_number', $cleanPhone)->lockForUpdate()->firstOrFail();

            // Idle session auto-reset
            $idleMinutes = max(10, (int) config('services.whatsapp.session_idle_minutes', 45));
            if (
                $session->current_step !== 'MAIN_MENU'
                && $session->updated_at !== null
                && $session->updated_at->lt(now()->subMinutes($idleMinutes))
            ) {
                $this->clearNoiseGuard($cleanPhone);
                $this->sendMainMenu($cleanPhone, $clinicName, $session);
                return $this->outbox;
            }

            // Global reset keywords or button (always bypass & clear noise silence)
            $normalizedText = mb_strtolower(trim($inputText));
            if (in_array($normalizedText, ['0', 'menu', 'القائمة', 'الغاء', 'إلغاء', 'بداية'], true) || $inputId === 'GO_MAIN_MENU') {
                $this->clearNoiseGuard($cleanPhone);
                $this->sendMainMenu($cleanPhone, $clinicName, $session);
                return $this->outbox;
            }

            // Silence window check for repeated unrecognized noise (interactive taps bypass)
            if ($this->isSilenced($cleanPhone) && !$this->isInteractiveInput($inputId)) {
                return [];
            }

            // 4. Route based on current state machine step
            match ($session->current_step) {
                'MAIN_MENU' => $this->handleMainMenu($cleanPhone, $inputId, $inputText, $patient, $session, $clinicName),
                'KVKK_CONSENT' => $this->handleKvkkConsent($cleanPhone, $inputId, $inputText, $patient, $session, $wamid, $metaTimestamp),
                'SELECT_SPECIALTY' => $this->handleSpecialtySelection($cleanPhone, $inputId, $patient, $session, $clinicName),
                'SELECT_PROVIDER' => $this->handleProviderSelection($cleanPhone, $inputId, $session),
                'SELECT_DATE' => $this->handleDateSelection($cleanPhone, $inputId, $session),
                'SELECT_PERIOD' => $this->handlePeriodSelection($cleanPhone, $inputId, $session),
                'SELECT_SLOT' => $this->handleSlotSelection($cleanPhone, $inputId, $patient, $session),
                'CONFIRM_EXISTING_NAME' => $this->handleExistingNameChoice($cleanPhone, $inputId, $inputText, $patient, $session),
                'ENTER_NEW_NAME' => $this->handleNewNameInput($cleanPhone, $inputId, $inputText, $patient, $session),
                'CONFIRM_BOOKING' => $this->handleBookingConfirmation($cleanPhone, $inputId, $patient, $session, $clinicName),
                'MY_APPOINTMENTS' => $this->handleCancelAppointmentSelection($cleanPhone, $inputId, $patient, $session, $clinicName),
                'CONFIRM_CANCEL' => $this->handleCancelConfirmation($cleanPhone, $inputId, $patient, $session, $clinicName),
                default => $this->sendMainMenu($cleanPhone, $clinicName, $session),
            };

            return $this->outbox;
        });

        // Dispatch queued Meta Cloud API calls strictly outside the DB transaction (never roll back or delete wamid)
        $this->flushOutbox($messagesToSend, $wamid);
    }

    private function firstOrCreatePatient(string $cleanPhone): Patient
    {
        $existing = Patient::withTrashed()->where('phone_number', $cleanPhone)->first();
        if ($existing) {
            if ($existing->trashed()) {
                $existing->restore();
            }
            return $existing;
        }

        try {
            return Patient::create([
                'phone_number' => $cleanPhone,
                'kvkk_accepted' => false,
            ]);
        } catch (QueryException $e) {
            $existing = Patient::withTrashed()->where('phone_number', $cleanPhone)->firstOrFail();
            if ($existing->trashed()) {
                $existing->restore();
            }
            return $existing;
        }
    }

    private function ensureSessionExists(string $cleanPhone): void
    {
        try {
            WhatsappSession::firstOrCreate(
                ['phone_number' => $cleanPhone],
                ['current_step' => 'MAIN_MENU', 'payload' => []]
            );
        } catch (QueryException $e) {
            // Concurrent first-time message already created the session row
        }
    }

    private function queueText(string $to, string $body): void
    {
        $this->outbox[] = [
            'type' => 'text',
            'to' => $to,
            'body' => $body,
        ];
    }

    private function queueButtons(string $to, string $body, array $buttons, ?string $header = null, ?int $appointmentId = null, ?string $notifyType = null): void
    {
        $this->outbox[] = [
            'type' => 'buttons',
            'to' => $to,
            'body' => $body,
            'buttons' => $buttons,
            'header' => $header,
            'appointment_id' => $appointmentId,
            'notify_type' => $notifyType,
        ];
    }

    private function queueList(string $to, string $body, string $buttonText, string $sectionTitle, array $rows): void
    {
        $this->outbox[] = [
            'type' => 'list',
            'to' => $to,
            'body' => $body,
            'buttonText' => $buttonText,
            'sectionTitle' => $sectionTitle,
            'rows' => $rows,
        ];
    }

    private function flushOutbox(array $messages, ?string $wamid = null): void
    {
        foreach ($messages as $idx => $msg) {
            $sent = false;
            try {
                $sent = match ($msg['type']) {
                    'text' => $this->whatsapp->sendText($msg['to'], $msg['body']),
                    'buttons' => $this->whatsapp->sendButtons($msg['to'], $msg['body'], $msg['buttons'], $msg['header']),
                    'list' => $this->whatsapp->sendList($msg['to'], $msg['body'], $msg['buttonText'], $msg['sectionTitle'], $msg['rows']),
                    default => false,
                };
            } catch (\Throwable $e) {
                $sent = false;
                Log::warning('WhatsApp outbox message failed after commit.', [
                    'index' => $idx,
                    'type' => $msg['type'] ?? 'unknown',
                    'error' => $e->getMessage(),
                ]);
            }

            if (!empty($msg['appointment_id']) && !empty($msg['notify_type'])) {
                Appointment::where('id', (int) $msg['appointment_id'])->update([
                    'wa_notify_status' => $sent ? WaNotifyStatus::Sent->value : WaNotifyStatus::Failed->value,
                    'wa_notify_type' => $msg['notify_type'],
                ]);
            }
        }
    }

    private function sendMainMenu(string $phone, string $clinicName, WhatsappSession $session): void
    {
        $session->update([
            'current_step' => 'MAIN_MENU',
            'payload' => [],
        ]);

        Cache::put('wa_welcomed:' . hash('sha256', $phone), true, now()->addMinutes(45));

        $this->queueButtons(
            $phone,
            "أهلاً بك في *{$clinicName}*.\nيرجى اختيار الخدمة المطلوبة:\n(يمكنك إرسال 0 في أي وقت للعودة للقائمة الرئيسية)",
            [
                ['id' => 'ACT_BOOK', 'title' => 'حجز موعد جديد'],
                ['id' => 'ACT_MY_APTS', 'title' => 'مواعيدي / إلغاء'],
            ],
            $clinicName
        );
    }

    private function handleMainMenu(string $phone, string $inputId, string $inputText, Patient $patient, WhatsappSession $session, string $clinicName): void
    {
        if ($inputId === 'ACT_BOOK') {
            $this->clearNoiseGuard($phone);
            $this->promptNameStep($phone, $patient, $session);
            return;
        }

        if ($inputId === 'ACT_MY_APTS') {
            $this->clearNoiseGuard($phone);
            $this->promptMyAppointments($phone, $patient, $session);
            return;
        }

        // First greeting sends main menu; repeated unrecognized noise is shielded
        if (!Cache::has('wa_welcomed:' . hash('sha256', $phone))) {
            $this->sendMainMenu($phone, $clinicName, $session);
            return;
        }

        $this->handleNoiseShield($phone, $inputText, false, function () use ($phone, $clinicName, $session) {
            $this->sendMainMenu($phone, $clinicName, $session);
        });
    }

    private function promptNameStep(string $phone, Patient $patient, WhatsappSession $session): void
    {
        $payload = $session->payload ?? [];
        $validExistingName = !empty($patient->last_registered_name)
            ? $this->kvkkPolicy->normalizeAndValidateName((string) $patient->last_registered_name)
            : null;

        if ($validExistingName !== null) {
            $this->sendExistingNamePrompt($phone, $validExistingName, $session, $payload);
            return;
        }

        $this->sendNewNamePrompt(
            $phone,
            $session,
            $payload,
            "يرجى كتابة الاسم الكامل للمريض كما هو مكتوب في الهوية أو جواز السفر (بالأحرف الإنجليزية أو التركية فقط، مثال: Ahmet Yılmaz):"
        );
    }

    private function sendExistingNamePrompt(string $phone, string $existingName, WhatsappSession $session, array $payload): void
    {
        $session->update([
            'current_step' => 'CONFIRM_EXISTING_NAME',
            'payload' => $payload,
        ]);

        $this->queueButtons(
            $phone,
            "هل الحجز باسم المريض المسجل لدينا:\n*{$existingName}*؟",
            [
                ['id' => 'NAME_KEEP', 'title' => 'نعم، نفس الاسم'],
                ['id' => 'NAME_NEW', 'title' => 'تعديل / اسم آخر'],
                ['id' => 'GO_MAIN_MENU', 'title' => 'إلغاء / الرئيسية'],
            ]
        );
    }

    private function sendNewNamePrompt(string $phone, WhatsappSession $session, array $payload, string $message): void
    {
        $session->update([
            'current_step' => 'ENTER_NEW_NAME',
            'payload' => $payload,
        ]);

        $this->queueButtons(
            $phone,
            $message,
            [
                ['id' => 'GO_MAIN_MENU', 'title' => 'إلغاء / الرئيسية'],
            ]
        );
    }

    private function promptKvkkOrSpecialties(string $phone, Patient $patient, WhatsappSession $session, array $payload): void
    {
        $declaredName = (string) ($payload['patient_name'] ?? '');
        $currentVersion = $this->kvkkPolicy->currentVersion();

        $activeConsent = $declaredName !== '' ? $this->getActiveConsentRecord($patient, $declaredName, $currentVersion) : null;
        if ($activeConsent !== null) {
            if ($patient->last_registered_name !== $declaredName) {
                $patient->update(['last_registered_name' => $declaredName]);
            }

            $payload['patient_consent_id'] = $activeConsent->id;
            $session->update(['payload' => $payload]);
            $this->promptSpecialties($phone, $session);
            return;
        }

        $session->update([
            'current_step' => 'KVKK_CONSENT',
            'payload' => $payload,
        ]);

        $this->sendKvkkPrompt($phone, $declaredName, $currentVersion);
    }

    private function sendKvkkPrompt(string $phone, string $declaredName, string $version): void
    {
        $policyUrl = $this->kvkkPolicy->getPolicyUrl($version);

        $this->queueButtons(
            $phone,
            "قبل المتابعة، يرجى مراجعة والموافقة على سياسة حماية البيانات الشخصية (KVKK):\n"
            . "• الاسم المصرح به: *{$declaredName}*\n"
            . "• إصدار السياسة: {$version}\n"
            . "• رابط السياسة: {$policyUrl}\n\n"
            . "يرجى تأكيد قرارك عبر الأزرار أدناه:",
            [
                ['id' => 'KVKK_YES', 'title' => 'أوافق وأتابع'],
                ['id' => 'KVKK_NO', 'title' => 'لا أوافق'],
            ],
            'موافقة KVKK'
        );
    }

    private function handleKvkkConsent(
        string $phone,
        string $inputId,
        string $inputText,
        Patient $patient,
        WhatsappSession $session,
        ?string $wamid = null,
        ?string $metaTimestamp = null
    ): void {
        $payload = $session->payload ?? [];
        $declaredName = (string) ($payload['patient_name'] ?? '');

        if ($declaredName === '') {
            $this->promptNameStep($phone, $patient, $session);
            return;
        }

        $currentVersion = $this->kvkkPolicy->currentVersion();

        if ($inputId === 'KVKK_YES') {
            $this->clearNoiseGuard($phone);
            $consent = $this->recordPatientConsent(
                $patient,
                $phone,
                $declaredName,
                $currentVersion,
                'accepted',
                $wamid,
                'KVKK_YES',
                $inputText,
                $metaTimestamp
            );

            $patient->update([
                'kvkk_accepted' => true,
                'last_registered_name' => $declaredName,
            ]);

            $payload['patient_consent_id'] = $consent->id;
            $session->update(['payload' => $payload]);

            $this->promptSpecialties($phone, $session);
            return;
        }

        if ($inputId === 'KVKK_NO') {
            $this->clearNoiseGuard($phone);
            $this->recordPatientConsent(
                $patient,
                $phone,
                $declaredName,
                $currentVersion,
                'declined',
                $wamid,
                'KVKK_NO',
                $inputText,
                $metaTimestamp
            );

            $this->queueText($phone, "عذراً، لا يمكن إتمام الحجز الإلكتروني دون الموافقة على سياسة حماية البيانات (KVKK).");
            $session->update([
                'current_step' => 'MAIN_MENU',
                'payload' => [],
            ]);
            return;
        }

        $this->handleNoiseShield($phone, $inputText, false, function () use ($phone, $declaredName, $currentVersion) {
            $this->sendKvkkPrompt($phone, $declaredName, $currentVersion);
        });
    }

    private function getActiveConsentRecord(Patient $patient, string $declaredName, string $version): ?PatientConsent
    {
        $latestConsent = PatientConsent::query()
            ->where('patient_id', $patient->id)
            ->where('consent_type', 'kvkk')
            ->where('policy_version', $version)
            ->where('declared_name', $declaredName)
            ->orderByDesc('consented_at')
            ->orderByDesc('id')
            ->first();

        return ($latestConsent !== null && $latestConsent->status === 'accepted') ? $latestConsent : null;
    }

    private function recordPatientConsent(
        Patient $patient,
        string $waId,
        string $declaredName,
        string $version,
        string $status,
        ?string $inboundReplyWamid,
        string $replyAction,
        string $replyTitle,
        ?string $metaTimestamp
    ): PatientConsent {
        $cleanWamid = $inboundReplyWamid !== null && trim($inboundReplyWamid) !== ''
            ? mb_substr(trim($inboundReplyWamid), 0, 191)
            : null;
        $cleanTitle = trim($replyTitle) !== ''
            ? mb_substr(trim($replyTitle), 0, 80)
            : null;

        return PatientConsent::create([
            'patient_id' => $patient->id,
            'wa_id' => mb_substr($waId, 0, 32),
            'declared_name' => mb_substr($declaredName, 0, 120),
            'consent_type' => 'kvkk',
            'consent_channel' => ConsentChannel::WhatsappDigital->value,
            'recorded_by_user_id' => null,
            'paper_ref' => null,
            'policy_version' => mb_substr($version, 0, 20),
            'policy_text_hash' => $this->kvkkPolicy->getPolicyHash($version),
            'policy_url' => mb_substr($this->kvkkPolicy->getPolicyUrl($version), 0, 255),
            'status' => $status,
            'inbound_reply_wamid' => $cleanWamid,
            'outbound_prompt_wamid' => null,
            'reply_action' => $replyAction,
            'reply_title' => $cleanTitle,
            'meta_timestamp' => $this->parseMetaTimestamp($metaTimestamp),
            'consented_at' => now('UTC'),
        ]);
    }

    private function parseMetaTimestamp(?string $metaTimestamp): ?Carbon
    {
        if ($metaTimestamp === null || trim($metaTimestamp) === '') {
            return null;
        }

        $trimmed = trim($metaTimestamp);
        try {
            if (ctype_digit($trimmed)) {
                return Carbon::createFromTimestampUTC((int) $trimmed);
            }

            return Carbon::parse($trimmed, 'UTC')->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    private function promptSpecialties(string $phone, WhatsappSession $session): void
    {
        $specialties = Specialty::where('is_booking_enabled', true)->limit(9)->get();

        if ($specialties->isEmpty()) {
            $this->queueText($phone, "عذراً، لا توجد تخصصات متاحة للحجز حالياً.");
            $session->update(['current_step' => 'MAIN_MENU']);
            return;
        }

        $rows = $specialties->map(fn ($s) => [
            'id' => 'SPEC_' . $s->id,
            'title' => $s->name,
        ])->toArray();

        $rows[] = [
            'id' => 'GO_MAIN_MENU',
            'title' => '❌ إلغاء والعودة للرئيسية',
            'description' => 'الرجوع إلى القائمة الرئيسية',
        ];

        $session->update(['current_step' => 'SELECT_SPECIALTY']);

        $this->queueList(
            $phone,
            "يرجى اختيار القسم أو التخصص المطلوب:",
            "عرض التخصصات",
            "التخصصات المتاحة",
            $rows
        );
    }

    private function handleSpecialtySelection(string $phone, string $inputId, Patient $patient, WhatsappSession $session, string $clinicName): void
    {
        if (!str_starts_with($inputId, 'SPEC_')) {
            $this->promptSpecialties($phone, $session);
            return;
        }

        $specialtyId = (int) str_replace('SPEC_', '', $inputId);
        $specialty = Specialty::where('id', $specialtyId)
            ->where('is_booking_enabled', true)
            ->first();

        if (!$specialty) {
            $this->queueText($phone, "عذراً، الحجز لهذا التخصص غير متاح حالياً.");
            $this->promptSpecialties($phone, $session);
            return;
        }

        // Prevent booking a second active appointment in the same department/specialty
        $existingAppointment = $this->bookingService->getActiveSpecialtyAppointment($patient->id, $specialtyId);
        if ($existingAppointment) {
            $docName = trim(($existingAppointment->provider?->title ? $existingAppointment->provider->title . ' ' : '') . ($existingAppointment->provider?->name ?? ''));
            $dateStr = $existingAppointment->appointment_date->toDateString();
            $timeStr = substr($existingAppointment->start_time, 0, 5);

            $session->update([
                'current_step' => 'MAIN_MENU',
                'payload' => [],
            ]);

            $this->queueButtons(
                $phone,
                "⚠️ لديك موعد نشط مسبقاً في قسم *{$specialty->name}*:\n"
                . "• الطبيب: {$docName}\n"
                . "• التاريخ: {$dateStr}\n"
                . "• الساعة: {$timeStr}\n\n"
                . "لا يمكن حجز أكثر من موعد واحد في نفس القسم قبل انتهاء الموعد الحالي أو إلغائه.",
                [
                    ['id' => 'ACT_MY_APTS', 'title' => 'إلغاء موعدي الحالي'],
                    ['id' => 'GO_MAIN_MENU', 'title' => 'القائمة الرئيسية'],
                ],
                'تنبيه حجز مكرر'
            );
            return;
        }

        $providers = Provider::where('specialty_id', $specialtyId)
            ->where('is_active', true)
            ->limit(9)
            ->get();

        if ($providers->isEmpty()) {
            $this->queueText($phone, "عذراً، لا يوجد أطباء متاحون في هذا التخصص حالياً.");
            $this->promptSpecialties($phone, $session);
            return;
        }

        $rows = $providers->map(fn ($p) => [
            'id' => 'PROV_' . $p->id,
            'title' => trim(($p->title ? $p->title . ' ' : '') . $p->name),
            'description' => match ($p->type) {
                'radiology' => 'قسم الأشعة',
                'lab' => 'المخبر والتحاليل',
                default => 'عيادة طبية',
            },
        ])->toArray();

        $rows[] = [
            'id' => 'GO_MAIN_MENU',
            'title' => '❌ إلغاء والعودة للرئيسية',
            'description' => 'الرجوع إلى القائمة الرئيسية',
        ];

        $payload = $session->payload ?? [];
        $payload['specialty_id'] = $specialtyId;

        $session->update([
            'current_step' => 'SELECT_PROVIDER',
            'payload' => $payload,
        ]);

        $this->queueList(
            $phone,
            "يرجى اختيار الطبيب أو الوحدة:",
            "عرض القائمة",
            "الأطباء والوحدات",
            $rows
        );
    }

    private function handleProviderSelection(string $phone, string $inputId, WhatsappSession $session): void
    {
        if (!str_starts_with($inputId, 'PROV_')) {
            $this->promptSpecialties($phone, $session);
            return;
        }

        $providerId = (int) str_replace('PROV_', '', $inputId);
        $this->promptAvailableDates($phone, $providerId, $session);
    }

    private function promptAvailableDates(string $phone, int $providerId, WhatsappSession $session): void
    {
        $today = now()->toDateString();
        $endDate = now()->addDays(6)->toDateString();

        $availableDates = TimeSlot::where('provider_id', $providerId)
            ->where('date', '>=', $today)
            ->where('date', '<=', $endDate . ' 23:59:59')
            ->bookable()
            ->where(function ($q) use ($today) {
                $q->where('date', '>', $today . ' 23:59:59')
                  ->orWhere(function ($sub) use ($today) {
                      $sub->whereBetween('date', [$today, $today . ' 23:59:59'])
                          ->where('start_time', '>', now()->format('H:i:s'));
                  });
            })
            ->select('date')
            ->distinct()
            ->orderBy('date')
            ->limit(7)
            ->pluck('date');

        if ($availableDates->isEmpty()) {
            $this->queueText($phone, "عذراً، لا توجد مواعيد شاغرة لهذا الطبيب في الأيام القادمة.");
            $this->promptSpecialties($phone, $session);
            return;
        }

        $rows = $availableDates->map(function ($date) {
            $carbonDate = Carbon::parse($date);
            $dayName = $carbonDate->locale('ar')->translatedFormat('l');
            return [
                'id' => 'DATE_' . $carbonDate->toDateString(),
                'title' => $carbonDate->toDateString(),
                'description' => "يوم {$dayName}",
            ];
        })->toArray();

        $rows[] = [
            'id' => 'GO_MAIN_MENU',
            'title' => '❌ إلغاء والعودة للرئيسية',
            'description' => 'الرجوع إلى القائمة الرئيسية',
        ];

        $payload = $session->payload ?? [];
        $payload['provider_id'] = $providerId;
        unset($payload['selected_date'], $payload['selected_period'], $payload['slot_page']);

        $session->update([
            'current_step' => 'SELECT_DATE',
            'payload' => $payload,
        ]);

        $this->queueList(
            $phone,
            "يرجى اختيار التاريخ المناسب:",
            "عرض التواريخ",
            "الأيام المتاحة",
            $rows
        );
    }

    private function handleDateSelection(string $phone, string $inputId, WhatsappSession $session): void
    {
        $payload = $session->payload ?? [];
        $providerId = (int) ($payload['provider_id'] ?? 0);

        if (!str_starts_with($inputId, 'DATE_') || !$providerId) {
            $this->promptSpecialties($phone, $session);
            return;
        }

        $selectedDate = str_replace('DATE_', '', $inputId);
        $slots = $this->fetchDateSlots($providerId, $selectedDate);

        if ($slots->isEmpty()) {
            $this->queueText($phone, "عذراً، نفدت المواعيد في هذا التاريخ. يرجى اختيار تاريخ آخر.");
            $this->promptAvailableDates($phone, $providerId, $session);
            return;
        }

        $payload['selected_date'] = $selectedDate;

        if ($slots->count() > 8) {
            $morningCount = $slots->filter(fn ($s) => $s->start_time < '13:00:00')->count();
            $afternoonCount = $slots->filter(fn ($s) => $s->start_time >= '13:00:00')->count();

            if ($morningCount > 0 && $afternoonCount > 0) {
                $session->update([
                    'current_step' => 'SELECT_PERIOD',
                    'payload' => $payload,
                ]);

                $this->queueButtons(
                    $phone,
                    "تتوفر مواعيد في يوم *{$selectedDate}* على فترتين.\nيرجى اختيار الفترة المناسبة:",
                    [
                        ['id' => 'PERIOD_AM', 'title' => "صباحاً ({$morningCount} موعد)"],
                        ['id' => 'PERIOD_PM', 'title' => "بعد الظهر ({$afternoonCount} موعد)"],
                        ['id' => 'BACK_TO_DATES', 'title' => 'العودة للأيام'],
                    ],
                    'اختيار الفترة'
                );
                return;
            }
        }

        $payload['selected_period'] = 'ALL';
        $payload['slot_page'] = 0;
        $this->sendSlotsList($phone, $session, $payload, $slots);
    }

    private function handlePeriodSelection(string $phone, string $inputId, WhatsappSession $session): void
    {
        $payload = $session->payload ?? [];
        $providerId = (int) ($payload['provider_id'] ?? 0);
        $selectedDate = $payload['selected_date'] ?? null;

        if ($inputId === 'BACK_TO_DATES' && $providerId) {
            $this->promptAvailableDates($phone, $providerId, $session);
            return;
        }

        if (!$providerId || !$selectedDate || !in_array($inputId, ['PERIOD_AM', 'PERIOD_PM'], true)) {
            if ($providerId) {
                $this->promptAvailableDates($phone, $providerId, $session);
            } else {
                $this->promptSpecialties($phone, $session);
            }
            return;
        }

        $period = $inputId === 'PERIOD_AM' ? 'AM' : 'PM';
        $slots = $this->fetchDateSlots($providerId, $selectedDate, $period);

        if ($slots->isEmpty()) {
            $this->queueText($phone, "عذراً، نفدت المواعيد في هذه الفترة.");
            $this->handleDateSelection($phone, 'DATE_' . $selectedDate, $session);
            return;
        }

        $payload['selected_period'] = $period;
        $payload['slot_page'] = 0;
        $this->sendSlotsList($phone, $session, $payload, $slots);
    }

    private function sendSlotsList(string $phone, WhatsappSession $session, array $payload, $slots): void
    {
        $selectedDate = $payload['selected_date'];
        $period = $payload['selected_period'] ?? 'ALL';
        $page = max(0, (int) ($payload['slot_page'] ?? 0));

        $total = $slots->count();
        $hasMultiplePages = $total > 8;
        $perPage = $hasMultiplePages ? 7 : 8;
        $offset = $page * $perPage;

        if ($offset >= $total) {
            $page = 0;
            $offset = 0;
        }

        $pageSlots = $slots->slice($offset, $perPage);

        $rows = $pageSlots->map(fn ($slot) => [
            'id' => 'SLOT_' . $slot->id,
            'title' => 'الساعة ' . substr($slot->start_time, 0, 5),
            'description' => 'حتى ' . substr($slot->end_time, 0, 5),
        ])->values()->toArray();

        if ($hasMultiplePages) {
            $nextPage = ($offset + $perPage < $total) ? $page + 1 : 0;
            $rows[] = [
                'id' => 'SLOT_PAGE_' . $nextPage,
                'title' => $nextPage > 0 ? '➡️ عرض أوقات إضافية' : '⬅️ العودة للأوقات السابقة',
                'description' => 'تصفح باقي ساعات اليوم',
            ];
        }

        $rows[] = [
            'id' => 'BACK_TO_DATES',
            'title' => '📅 العودة للأيام',
            'description' => 'اختيار يوم آخر',
        ];

        $rows[] = [
            'id' => 'GO_MAIN_MENU',
            'title' => '❌ إلغاء والعودة للرئيسية',
            'description' => 'الرجوع إلى القائمة الرئيسية',
        ];

        $payload['slot_page'] = $page;
        $session->update([
            'current_step' => 'SELECT_SLOT',
            'payload' => $payload,
        ]);

        $periodLabel = match ($period) {
            'AM' => ' (الفترة الصباحية)',
            'PM' => ' (فترة بعد الظهر)',
            default => '',
        };

        $this->queueList(
            $phone,
            "اختر الساعة المناسبة ليوم {$selectedDate}{$periodLabel}:",
            "عرض الأوقات",
            "الساعات المتاحة",
            $rows
        );
    }

    private function fetchDateSlots(int $providerId, string $selectedDate, string $period = 'ALL')
    {
        $slotsQuery = TimeSlot::where('provider_id', $providerId)
            ->whereBetween('date', [$selectedDate, $selectedDate . ' 23:59:59'])
            ->bookable()
            ->orderBy('start_time');

        if ($selectedDate === now()->toDateString()) {
            $slotsQuery->where('start_time', '>', now()->format('H:i:s'));
        }

        if ($period === 'AM') {
            $slotsQuery->where('start_time', '<', '13:00:00');
        } elseif ($period === 'PM') {
            $slotsQuery->where('start_time', '>=', '13:00:00');
        }

        return $slotsQuery->get();
    }

    private function handleSlotSelection(string $phone, string $inputId, Patient $patient, WhatsappSession $session): void
    {
        $payload = $session->payload ?? [];
        $providerId = (int) ($payload['provider_id'] ?? 0);
        $selectedDate = $payload['selected_date'] ?? null;

        if ($inputId === 'BACK_TO_DATES') {
            if ($providerId) {
                $this->promptAvailableDates($phone, $providerId, $session);
            } else {
                $this->promptSpecialties($phone, $session);
            }
            return;
        }

        if (str_starts_with($inputId, 'SLOT_PAGE_') && $providerId && $selectedDate) {
            $targetPage = (int) str_replace('SLOT_PAGE_', '', $inputId);
            $period = $payload['selected_period'] ?? 'ALL';
            $slots = $this->fetchDateSlots($providerId, $selectedDate, $period);

            if ($slots->isEmpty()) {
                $this->promptAvailableDates($phone, $providerId, $session);
                return;
            }

            $payload['slot_page'] = $targetPage;
            $this->sendSlotsList($phone, $session, $payload, $slots);
            return;
        }

        if (!str_starts_with($inputId, 'SLOT_')) {
            if ($providerId && $selectedDate) {
                $this->handleDateSelection($phone, 'DATE_' . $selectedDate, $session);
            } else {
                $this->promptSpecialties($phone, $session);
            }
            return;
        }

        $slotId = (int) str_replace('SLOT_', '', $inputId);
        $payload['time_slot_id'] = $slotId;

        $this->promptBookingSummary($phone, $payload, $session);
    }

    private function handleExistingNameChoice(string $phone, string $inputId, string $inputText, Patient $patient, WhatsappSession $session): void
    {
        $payload = $session->payload ?? [];
        $validExistingName = !empty($patient->last_registered_name)
            ? $this->kvkkPolicy->normalizeAndValidateName((string) $patient->last_registered_name)
            : null;

        if ($inputId === 'NAME_KEEP') {
            $this->clearNoiseGuard($phone);
            if ($validExistingName === null) {
                $this->sendNewNamePrompt(
                    $phone,
                    $session,
                    $payload,
                    "يرجى كتابة الاسم الكامل للمريض كما هو مكتوب في الهوية أو جواز السفر (بالأحرف الإنجليزية أو التركية فقط، مثال: Ahmet Yılmaz):"
                );
                return;
            }

            $payload['patient_name'] = $validExistingName;
            $this->promptKvkkOrSpecialties($phone, $patient, $session, $payload);
            return;
        }

        if ($inputId === 'NAME_NEW') {
            $this->clearNoiseGuard($phone);
            $this->sendNewNamePrompt(
                $phone,
                $session,
                $payload,
                "يرجى كتابة الاسم الكامل للمريض كما هو مكتوب في الهوية أو جواز السفر (بالأحرف الإنجليزية أو التركية فقط، مثال: Ahmet Yılmaz):"
            );
            return;
        }

        $this->handleNoiseShield($phone, $inputText, false, function () use ($phone, $validExistingName, $session, $payload) {
            if ($validExistingName !== null) {
                $this->sendExistingNamePrompt($phone, $validExistingName, $session, $payload);
                return;
            }

            $this->sendNewNamePrompt(
                $phone,
                $session,
                $payload,
                "يرجى كتابة الاسم الكامل للمريض كما هو مكتوب في الهوية أو جواز السفر (بالأحرف الإنجليزية أو التركية فقط، مثال: Ahmet Yılmaz):"
            );
        });
    }

    private function handleNewNameInput(string $phone, string $inputId, string $inputText, Patient $patient, WhatsappSession $session): void
    {
        $payload = $session->payload ?? [];

        if ($this->isInteractiveInput($inputId)) {
            $this->sendNewNamePrompt(
                $phone,
                $session,
                $payload,
                "يرجى كتابة الاسم الكامل للمريض كما هو مكتوب في الهوية أو جواز السفر (بالأحرف الإنجليزية أو التركية فقط، مثال: Ahmet Yılmaz):"
            );
            return;
        }

        $validName = $this->kvkkPolicy->normalizeAndValidateName($inputText);
        if ($validName === null) {
            $this->handleNoiseShield($phone, $inputText, true, function () use ($phone, $session, $payload) {
                $this->sendNewNamePrompt(
                    $phone,
                    $session,
                    $payload,
                    "يرجى إدخال الاسم الكامل (الاسم والكنية) بالأحرف الإنجليزية أو التركية فقط كما هو في الهوية أو جواز السفر، بدون أحرف عربية أو أرقام أو رموز (مثال: Ahmet Yılmaz):"
                );
            });
            return;
        }

        $this->clearNoiseGuard($phone);
        $payload['patient_name'] = $validName;

        $this->promptKvkkOrSpecialties($phone, $patient, $session, $payload);
    }

    private function promptBookingSummary(string $phone, array $payload, WhatsappSession $session): void
    {
        $slot = TimeSlot::with('provider.specialty')->find($payload['time_slot_id'] ?? 0);

        if (!$slot) {
            $this->queueText($phone, "حدث خطأ في استرجاع بيانات الموعد. يرجى المحاولة من جديد.");
            $this->promptSpecialties($phone, $session);
            return;
        }

        $providerName = trim(($slot->provider->title ? $slot->provider->title . ' ' : '') . $slot->provider->name);
        $specialtyName = $slot->provider->specialty->name ?? '';
        $dateStr = $slot->date->toDateString();
        $timeStr = substr($slot->start_time, 0, 5);
        $patientName = $payload['patient_name'] ?? '';

        $session->update([
            'current_step' => 'CONFIRM_BOOKING',
            'payload' => $payload,
        ]);

        $summary = "*ملخص تفاصيل الحجز:*\n"
            . "• المريض: {$patientName}\n"
            . "• التخصص: {$specialtyName}\n"
            . "• الطبيب: {$providerName}\n"
            . "• التاريخ: {$dateStr}\n"
            . "• الساعة: {$timeStr}\n\n"
            . "هل تؤكد حجز هذا الموعد؟";

        $this->queueButtons(
            $phone,
            $summary,
            [
                ['id' => 'CONFIRM_YES', 'title' => 'تأكيد الحجز'],
                ['id' => 'GO_MAIN_MENU', 'title' => 'إلغاء / الرئيسية'],
            ],
            'تأكيد الموعد'
        );
    }

    private function handleBookingConfirmation(string $phone, string $inputId, Patient $patient, WhatsappSession $session, string $clinicName): void
    {
        if ($inputId !== 'CONFIRM_YES') {
            $this->sendMainMenu($phone, $clinicName, $session);
            return;
        }

        $payload = $session->payload ?? [];
        $slotId = (int) ($payload['time_slot_id'] ?? 0);
        $consentId = isset($payload['patient_consent_id']) ? (int) $payload['patient_consent_id'] : null;

        try {
            $appointment = $this->bookingService->bookSlot(
                $patient->id,
                $slotId,
                'Booked via WhatsApp Bot',
                null,
                BookingSource::Whatsapp,
                false,
                $consentId
            );

            $session->update([
                'current_step' => 'MAIN_MENU',
                'payload' => [],
            ]);

            $this->queueButtons(
                $phone,
                "✅ *تم تأكيد حجزك بنجاح!*\n"
                . "رقم الموعد: #{$appointment->id}\n"
                . "التاريخ: {$appointment->appointment_date->toDateString()}\n"
                . "الساعة: " . substr($appointment->start_time, 0, 5) . "\n\n"
                . "يرجى الحضور قبل الموعد بـ 10 دقائق.",
                [
                    ['id' => 'GO_MAIN_MENU', 'title' => 'القائمة الرئيسية'],
                ],
                null,
                $appointment->id,
                'booking_confirm'
            );
        } catch (DomainException $e) {
            $session->update([
                'current_step' => 'MAIN_MENU',
                'payload' => [],
            ]);

            $this->queueButtons(
                $phone,
                "⚠️ تعذر إتمام الحجز: {$e->getMessage()}",
                [
                    ['id' => 'GO_MAIN_MENU', 'title' => 'القائمة الرئيسية'],
                ]
            );
        }
    }

    private function promptMyAppointments(string $phone, Patient $patient, WhatsappSession $session): void
    {
        $appointments = Appointment::with('provider')
            ->where('patient_id', $patient->id)
            ->where('status', 'scheduled')
            ->where('appointment_date', '>=', now()->toDateString())
            ->orderBy('appointment_date')
            ->orderBy('start_time')
            ->limit(9)
            ->get();

        if ($appointments->isEmpty()) {
            $session->update(['current_step' => 'MAIN_MENU']);
            $this->queueButtons(
                $phone,
                "لا توجد لديك مواعيد قادمة مسجلة حالياً.",
                [
                    ['id' => 'GO_MAIN_MENU', 'title' => 'القائمة الرئيسية'],
                ]
            );
            return;
        }

        $rows = $appointments->map(function ($apt) {
            $docName = $apt->provider?->name ?? 'طبيب';
            return [
                'id' => 'CANCEL_APT_' . $apt->id,
                'title' => $apt->appointment_date->toDateString() . ' | ' . substr($apt->start_time, 0, 5),
                'description' => "إلغاء موعد د. {$docName}",
            ];
        })->toArray();

        $rows[] = [
            'id' => 'GO_MAIN_MENU',
            'title' => '❌ إلغاء والعودة للرئيسية',
            'description' => 'الرجوع إلى القائمة الرئيسية',
        ];

        $session->update(['current_step' => 'MY_APPOINTMENTS']);

        $this->queueList(
            $phone,
            "مواعيدك القادمة:\nاختر الموعد من القائمة أدناه إذا كنت ترغب في *إلغائه*:",
            "مواعيدي القادمة",
            "اضغط لإلغاء الموعد",
            $rows
        );
    }

    private function handleCancelAppointmentSelection(string $phone, string $inputId, Patient $patient, WhatsappSession $session, string $clinicName): void
    {
        if (!str_starts_with($inputId, 'CANCEL_APT_')) {
            $this->sendMainMenu($phone, $clinicName, $session);
            return;
        }

        $appointmentId = (int) str_replace('CANCEL_APT_', '', $inputId);
        $appointment = Appointment::with('provider')
            ->where('id', $appointmentId)
            ->where('patient_id', $patient->id)
            ->where('status', 'scheduled')
            ->first();

        if (!$appointment) {
            $this->queueText($phone, "لم يتم العثور على الموعد المطلوب.");
            $this->sendMainMenu($phone, $clinicName, $session);
            return;
        }

        $session->update([
            'current_step' => 'CONFIRM_CANCEL',
            'payload' => ['cancel_appointment_id' => $appointment->id],
        ]);

        $providerName = $appointment->provider?->name ?? 'الطبيب';
        $dateStr = $appointment->appointment_date->toDateString();
        $timeStr = substr($appointment->start_time, 0, 5);

        $this->queueButtons(
            $phone,
            "هل أنت متأكد من رغبتك في إلغاء الموعد رقم #{$appointment->id}؟\n• الطبيب: {$providerName}\n• التاريخ: {$dateStr}\n• الساعة: {$timeStr}",
            [
                ['id' => 'CANCEL_YES', 'title' => 'نعم، تأكيد الإلغاء'],
                ['id' => 'GO_MAIN_MENU', 'title' => 'إلغاء / الرئيسية'],
            ],
            'تأكيد إلغاء الموعد'
        );
    }

    private function handleCancelConfirmation(string $phone, string $inputId, Patient $patient, WhatsappSession $session, string $clinicName): void
    {
        if ($inputId !== 'CANCEL_YES') {
            $this->sendMainMenu($phone, $clinicName, $session);
            return;
        }

        $payload = $session->payload ?? [];
        $appointmentId = (int) ($payload['cancel_appointment_id'] ?? 0);

        $appointment = Appointment::where('id', $appointmentId)
            ->where('patient_id', $patient->id)
            ->first();

        if (!$appointment) {
            $this->queueText($phone, "لم يتم العثور على الموعد المطلوب.");
            $this->sendMainMenu($phone, $clinicName, $session);
            return;
        }

        $session->update([
            'current_step' => 'MAIN_MENU',
            'payload' => [],
        ]);

        try {
            $this->bookingService->cancelAppointment($appointment->id, 'Cancelled by patient via WhatsApp');
            $this->queueButtons(
                $phone,
                "🗑️ تم إلغاء الموعد رقم #{$appointment->id} بنجاح.",
                [
                    ['id' => 'GO_MAIN_MENU', 'title' => 'القائمة الرئيسية'],
                ]
            );
        } catch (DomainException $e) {
            $this->queueButtons(
                $phone,
                "تعذر إلغاء الموعد: {$e->getMessage()}",
                [
                    ['id' => 'GO_MAIN_MENU', 'title' => 'القائمة الرئيسية'],
                ]
            );
        }
    }

    private function isInteractiveInput(string $inputId): bool
    {
        return preg_match('/^(ACT_|KVKK_|SPEC_|PROV_|DATE_|PERIOD_|SLOT_|NAME_|CONFIRM_|CANCEL_|BACK_|GO_)/', $inputId) === 1;
    }

    private function isSilenced(string $phone): bool
    {
        return Cache::has('wa_noise_silent:' . hash('sha256', $phone));
    }

    private function clearNoiseGuard(string $phone): void
    {
        $phoneHash = hash('sha256', $phone);
        Cache::forget('wa_noise_silent:' . $phoneHash);
        Cache::forget('wa_noise_count:' . $phoneHash);
        Cache::forget('wa_name_hint_count:' . $phoneHash);
    }

    private function handleNoiseShield(string $phone, string $inputText, bool $isEnterNewName, callable $normalPrompt): void
    {
        $phoneHash = hash('sha256', $phone);

        if ($isEnterNewName) {
            $hintKey = 'wa_name_hint_count:' . $phoneHash;
            $hits = (int) Cache::get($hintKey, 0) + 1;
            Cache::put($hintKey, $hits, now()->addSeconds(60));

            if ($hits <= 3) {
                $normalPrompt();
                return;
            }

            Cache::put('wa_noise_silent:' . $phoneHash, true, now()->addMinutes(3));
            return;
        }

        $countKey = 'wa_noise_count:' . $phoneHash;
        $hits = (int) Cache::get($countKey, 0) + 1;
        Cache::put($countKey, $hits, now()->addSeconds(60));

        if ($hits === 1) {
            $normalPrompt();
            return;
        }

        if ($hits <= 3) {
            $this->queueText($phone, 'يرجى استخدام الأزرار أعلاه أو إرسال 0 للعودة إلى القائمة الرئيسية.');
            return;
        }

        Cache::put('wa_noise_silent:' . $phoneHash, true, now()->addMinutes(3));
    }
}