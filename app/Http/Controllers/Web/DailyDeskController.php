<?php

namespace App\Http\Controllers\Web;

use App\Enums\BookingSource;
use App\Enums\ConsentChannel;
use App\Enums\ConsentState;
use App\Enums\WaNotifyStatus;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\PatientConsent;
use App\Models\Provider;
use App\Models\Specialty;
use App\Models\TimeSlot;
use App\Services\AuditLoggerService;
use App\Services\BookingService;
use App\Services\KvkkPolicyService;
use App\Services\WhatsAppCloudService;
use App\Services\WhatsAppSendResult;
use Carbon\Carbon;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DailyDeskController extends Controller
{
    public function __construct(
        protected BookingService $bookingService,
        protected KvkkPolicyService $kvkkPolicy,
        protected WhatsAppCloudService $whatsapp
    ) {}

    public function index()
    {
        $today = Carbon::today()->toDateString();

        // 1. مواعيد اليوم فقط (النشطة وغير المؤرشفة وغير الملغاة)
        $appointments = Appointment::with(['patient', 'provider.specialty', 'patientConsent'])
            ->whereBetween('appointment_date', [$today, $today . ' 23:59:59'])
            ->where('is_archived', false)
            ->where('status', '!=', 'cancelled')
            ->orderBy('start_time')
            ->get()
            ->map(function ($apt) {
                $phone = (string) ($apt->patient->phone_number ?? '');
                $displayPhone = str_starts_with($phone, 'WALKIN-') ? 'بدون هاتف' : $phone;

                return [
                    'id'               => $apt->id,
                    'time'             => Carbon::parse($apt->start_time)->format('H:i'),
                    'patient_id'       => $apt->patient_id,
                    'patient_name'     => $apt->patient->last_registered_name ?? 'غير محدد',
                    'patient_phone'    => $displayPhone,
                    'has_real_phone'   => $this->isRealPhone($phone),
                    'no_show_count'    => $apt->patient->no_show_count ?? 0,
                    'is_banned'        => (bool) ($apt->patient?->isCurrentlyBanned() ?? false),
                    'banned_until'     => $apt->patient?->banned_until ? Carbon::parse($apt->patient->banned_until)->format('Y-m-d') : null,
                    'provider_id'      => $apt->provider_id,
                    'provider_name'    => $apt->provider->name ?? 'غير محدد',
                    'specialty_name'   => $apt->provider->specialty->name ?? '',
                    'status'           => $apt->status,
                    'booking_source'   => $apt->booking_source ?? BookingSource::Whatsapp->value,
                    'consent_state'    => $apt->consent_state ?? ConsentState::VerifiedDigital->value,
                    'paper_ref'        => $apt->patientConsent?->paper_ref,
                    'id_verified_at'   => $apt->id_verified_at?->toIso8601String(),
                    'wa_notify_status' => $apt->wa_notify_status ?? WaNotifyStatus::None->value,
                    'wa_notify_type'   => $apt->wa_notify_type,
                    'staff_comment'    => $apt->staff_comment,
                    'payment_amount'   => (float) ($apt->payment_amount ?? 0),
                ];
            });

        $specialties = Specialty::where('is_booking_enabled', true)->orderBy('name')->get();
        $providers = Provider::with('specialty')->where('is_active', true)->orderBy('name')->get();

        // 2. الفترات المتاحة لليوم والأيام القادمة (14 يوماً) لتغذية القوائم المتدرجة
        $endDate = Carbon::today()->addDays(14)->toDateString();
        $availableSlots = TimeSlot::with('provider.specialty')
            ->where('date', '>=', $today)
            ->where('date', '<=', $endDate . ' 23:59:59')
            ->bookable()
            ->where(function ($query) use ($today) {
                $query->where('date', '>', $today . ' 23:59:59')
                    ->orWhere(function ($q) use ($today) {
                        $q->whereBetween('date', [$today, $today . ' 23:59:59'])
                            ->where('start_time', '>=', now()->format('H:i:s'));
                    });
            })
            ->orderBy('date')
            ->orderBy('start_time')
            ->get()
            ->map(fn ($slot) => [
                'id'            => $slot->id,
                'specialty_id'  => $slot->provider?->specialty_id,
                'provider_id'   => $slot->provider_id,
                'provider_name' => $slot->provider->name ?? '',
                'date'          => Carbon::parse($slot->date)->toDateString(),
                'time'          => Carbon::parse($slot->start_time)->format('H:i'),
            ]);

        return view('desk.index', compact('appointments', 'specialties', 'providers', 'availableSlots'));
    }

    public function updateStatus(Request $request, Appointment $appointment)
    {
        $this->ensureNotPast($appointment);

        $data = $request->validate([
            'status'        => ['required', 'in:attended,cancelled,no_show'],
            'cancel_reason' => ['required_if:status,cancelled', 'nullable', 'string', 'max:250'],
        ]);

        try {
            $actorId = auth()->id();

            if ($data['status'] === 'cancelled') {
                $cleanReason = preg_replace('/\s+/u', ' ', trim((string) ($data['cancel_reason'] ?? '')));
                if ($cleanReason === '') {
                    return response()->json(['message' => 'يرجى إدخال سبب الإلغاء.'], 422);
                }

                $cancelled = $this->bookingService->cancelAppointment(
                    $appointment->id,
                    $cleanReason,
                    $actorId
                );

                $cancelled->load('patient');
                $waStatus = WaNotifyStatus::None->value;
                $phone = (string) ($cancelled->patient?->phone_number ?? '');

                if ($this->isRealPhone($phone)) {
                    $result = $this->sendCancellationApology($cancelled, $phone, $cleanReason, 'cancel:' . $cancelled->id);
                    $waStatus = $result->sent ? WaNotifyStatus::Sent->value : WaNotifyStatus::Failed->value;
                    $cancelled->update([
                        'wa_notify_status' => $waStatus,
                        'wa_notify_type'   => 'cancellation',
                        'wa_notify_wamid'  => $result->outboundWamid,
                    ]);
                }

                return response()->json([
                    'message'          => $waStatus === WaNotifyStatus::Failed->value
                        ? 'تم إلغاء الموعد، لكن تعذر إرسال إشعار الاعتذار عبر واتساب.'
                        : 'تم إلغاء الموعد بنجاح.',
                    'status'           => 'cancelled',
                    'wa_notify_status' => $waStatus,
                ]);
            }

            if ($data['status'] === 'no_show') {
                $this->bookingService->markAsNoShow($appointment->id, $actorId);
            } elseif ($data['status'] === 'attended') {
                $oldValues = $appointment->toArray();
                $appointment->update(['status' => 'attended']);

                AuditLoggerService::log(
                    'appointment_attended',
                    $appointment,
                    $oldValues,
                    $appointment->fresh()->toArray(),
                    $actorId
                );
            }

            $freshAppointment = $appointment->fresh(['patient']);

            return response()->json([
                'message'       => 'تم تحديث حالة الموعد بنجاح.',
                'status'        => $freshAppointment->status,
                'no_show_count' => $freshAppointment->patient->no_show_count ?? 0,
                'is_banned'     => (bool) ($freshAppointment->patient?->isCurrentlyBanned() ?? false),
                'banned_until'  => $freshAppointment->patient?->banned_until?->format('Y-m-d'),
            ]);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function updatePayment(Request $request, Appointment $appointment)
    {
        $this->ensureNotPast($appointment);

        $data = $request->validate([
            'payment_amount' => ['required', 'numeric', 'min:0', 'max:999999'],
        ]);

        $oldValues = $appointment->toArray();
        $appointment->update(['payment_amount' => $data['payment_amount']]);

        AuditLoggerService::log(
            'appointment_payment_updated',
            $appointment,
            $oldValues,
            $appointment->fresh()->toArray(),
            auth()->id()
        );

        return response()->json([
            'message'        => 'تم حفظ مبلغ الدفعة.',
            'payment_amount' => (float) $appointment->payment_amount,
        ]);
    }

    public function toggleBan(Request $request, Patient $patient)
    {
        $data = $request->validate([
            'action'   => ['required', 'in:ban,unban'],
            'ban_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $oldValues = $patient->toArray();

        if ($data['action'] === 'ban') {
            $days = (int) ($data['ban_days'] ?? 30);
            $until = now()->addDays($days);

            $patient->update([
                'is_banned'    => true,
                'banned_until' => $until,
            ]);

            AuditLoggerService::log(
                'patient_banned_manually',
                $patient,
                $oldValues,
                $patient->fresh()->toArray(),
                auth()->id()
            );
        } else {
            $patient->update([
                'is_banned'     => false,
                'banned_until'  => null,
                'no_show_count' => 0,
            ]);

            AuditLoggerService::log(
                'patient_unbanned_manually',
                $patient,
                $oldValues,
                $patient->fresh()->toArray(),
                auth()->id()
            );
        }

        $freshPatient = $patient->fresh();

        return response()->json([
            'message'      => $data['action'] === 'ban' ? 'تم حظر المريض.' : 'تم فك الحظر عن المريض.',
            'is_banned'    => (bool) $freshPatient->isCurrentlyBanned(),
            'banned_until' => $freshPatient->banned_until ? Carbon::parse($freshPatient->banned_until)->format('Y-m-d') : null,
        ]);
    }

    public function quickStore(Request $request)
    {
        $data = $request->validate([
            'booking_source' => ['required', 'in:desk_in_person,phone'],
            'name'           => ['required', 'string', 'max:150'],
            'phone'          => ['nullable', 'string', 'max:30'],
            'time_slot_id'   => ['required', 'exists:time_slots,id'],
            'consent_mode'   => ['required_if:booking_source,desk_in_person', 'nullable', 'in:desk_paper,whatsapp_digital'],
            'staff_comment'  => ['nullable', 'string', 'max:255'],
            'send_whatsapp'  => ['nullable', 'boolean'],
        ]);

        $slot = TimeSlot::with('provider.specialty')->findOrFail($data['time_slot_id']);
        if (Carbon::parse($slot->date)->lt(Carbon::today())) {
            return back()->withErrors(['time_slot_id' => 'لا يمكن الحجز في تاريخ سابق.']);
        }

        $source = BookingSource::from($data['booking_source']);
        $cleanPhone = preg_replace('/\D+/', '', (string) ($data['phone'] ?? ''));
        $sendWhatsApp = $request->boolean('send_whatsapp', $source === BookingSource::Phone);

        if ($source === BookingSource::Phone && strlen($cleanPhone) < 8) {
            return back()->withErrors(['phone' => 'رقم الهاتف مطلوب للحجز الهاتفي.'])->withInput();
        }

        if ($source === BookingSource::DeskInPerson) {
            $validName = $this->kvkkPolicy->normalizeAndValidateName($data['name']);
            if ($validName === null) {
                return back()->withErrors(['name' => 'يرجى إدخال الاسم الكامل بالأحرف الإنجليزية أو التركية فقط كما في الهوية أو جواز السفر (مثال: Ahmet Yılmaz).'])->withInput();
            }

            return $this->storeDeskInPerson($validName, $cleanPhone, $slot, $data['consent_mode'], $data['staff_comment'] ?? null, $sendWhatsApp);
        }

        return $this->storePhoneHold(trim($data['name']), $cleanPhone, $slot, $data['staff_comment'] ?? null, $sendWhatsApp);
    }

    private function storeDeskInPerson(
        string $validName,
        string $cleanPhone,
        TimeSlot $slot,
        string $consentMode,
        ?string $staffComment,
        bool $sendWhatsApp
    ) {
        $hasRealPhone = strlen($cleanPhone) >= 8;
        $version = $this->kvkkPolicy->currentVersion();

        try {
            $bookingContext = DB::transaction(function () use ($validName, $cleanPhone, $hasRealPhone, $consentMode, $version) {
                $patient = $hasRealPhone
                    ? Patient::withTrashed()->where('phone_number', $cleanPhone)->first()
                    : null;

                if ($patient) {
                    if ($patient->trashed()) {
                        $patient->restore();
                    }
                } else {
                    $patient = Patient::create([
                        'phone_number'         => $hasRealPhone ? $cleanPhone : ('WALKIN-' . Str::upper(Str::random(12))),
                        'last_registered_name' => $validName,
                        'kvkk_accepted'        => false,
                    ]);
                }

                $consent = null;

                if ($consentMode === ConsentChannel::WhatsappDigital->value) {
                    $consent = PatientConsent::where('patient_id', $patient->id)
                        ->where('consent_type', 'kvkk')
                        ->where('policy_version', $version)
                        ->where('declared_name', $validName)
                        ->orderByDesc('consented_at')
                        ->orderByDesc('id')
                        ->first();

                    if (!$consent || $consent->status !== 'accepted') {
                        throw new DomainException('لا توجد موافقة رقمية فعالة لهذا الاسم والإصدار. يرجى اختيار التوقيع الورقي.');
                    }

                    $patient->update([
                        'last_registered_name' => $validName,
                        'kvkk_accepted'        => true,
                    ]);
                }

                return ['patient' => $patient, 'consent' => $consent];
            });

            $booked = $consentMode === ConsentChannel::DeskPaper->value
                ? $this->bookingService->bookDeskPaperSlot(
                    $bookingContext['patient']->id,
                    $slot->id,
                    $validName,
                    $hasRealPhone ? $cleanPhone : null,
                    $version,
                    $this->kvkkPolicy->getPolicyHash($version),
                    $this->kvkkPolicy->getPolicyUrl($version),
                    auth()->id(),
                    $staffComment
                )
                : $this->bookingService->bookSlot(
                    $bookingContext['patient']->id,
                    $slot->id,
                    'حجز حضوري من الاستقبال',
                    auth()->id(),
                    BookingSource::DeskInPerson,
                    false,
                    $bookingContext['consent']->id,
                    $staffComment ?? null
                );

            if ($sendWhatsApp && $hasRealPhone) {
                $result = $this->sendBookingConfirmation($booked, $cleanPhone, 'desk-confirm:' . $booked->id);
                $booked->update([
                    'wa_notify_status' => $result->sent ? WaNotifyStatus::Sent->value : WaNotifyStatus::Failed->value,
                    'wa_notify_type'   => 'booking_confirm',
                    'wa_notify_wamid'  => $result->outboundWamid,
                ]);
            }

            return redirect()->route('desk.index')->with('success', 'تم إضافة الحجز الحضوري بنجاح.');
        } catch (DomainException $e) {
            $msg = str_contains($e->getMessage(), 'no longer available')
                ? 'عذراً، تم حجز هذا الموعد للتو من مريض آخر. اختر وقتاً آخر.'
                : $e->getMessage();
            return back()->withErrors(['booking' => $msg])->withInput();
        }
    }

    private function storePhoneHold(
        string $provisionalName,
        string $cleanPhone,
        TimeSlot $slot,
        ?string $staffComment,
        bool $sendWhatsApp
    ) {
        $patient = Patient::withTrashed()->where('phone_number', $cleanPhone)->first();
        if ($patient) {
            if ($patient->trashed()) {
                $patient->restore();
            }
        } else {
            $patient = Patient::create([
                'phone_number'         => $cleanPhone,
                'last_registered_name' => $provisionalName,
                'kvkk_accepted'        => false,
            ]);
        }

        try {
            $booked = $this->bookingService->bookSlot(
                $patient->id,
                $slot->id,
                'حجز هاتفي بانتظار التحقق',
                auth()->id(),
                BookingSource::Phone,
                true,
                null,
                $staffComment
            );

            if ($sendWhatsApp) {
                $result = $this->sendPhoneNotice($booked, $cleanPhone, 'phone-notice:' . $booked->id);
                $booked->update([
                    'wa_notify_status' => $result->sent ? WaNotifyStatus::Sent->value : WaNotifyStatus::Failed->value,
                    'wa_notify_type'   => 'phone_notice',
                    'wa_notify_wamid'  => $result->outboundWamid,
                ]);
            }

            return redirect()->route('desk.index')->with('success', 'تم حجز الموعد الهاتفي (بانتظار استكمال الهوية وموافقة KVKK عند الحضور).');
        } catch (DomainException $e) {
            $msg = str_contains($e->getMessage(), 'no longer available')
                ? 'عذراً، تم حجز هذا الموعد للتو من مريض آخر. اختر وقتاً آخر.'
                : $e->getMessage();
            return back()->withErrors(['booking' => $msg])->withInput();
        }
    }

    public function kvkkPrint(Appointment $appointment)
    {
        $appointment->load(['patient', 'provider', 'patientConsent']);
        $version = $appointment->patientConsent?->policy_version ?: $this->kvkkPolicy->currentVersion();
        $policy = $this->kvkkPolicy->getVersion($version) ?? $this->kvkkPolicy->getVersion($this->kvkkPolicy->currentVersion());
        $paperRef = $appointment->patientConsent?->paper_ref
            ?: sprintf('KVKK-%s-A%05d', $appointment->appointment_date->toDateString(), $appointment->id);

        return view('desk.kvkk-print', [
            'appointment'     => $appointment,
            'paperRef'        => $paperRef,
            'policy'          => $policy,
            'patientName'     => $appointment->patient?->last_registered_name ?? '',
            'providerName'    => trim(($appointment->provider?->title ? $appointment->provider->title . ' ' : '') . ($appointment->provider?->name ?? '')),
            'appointmentDate' => $appointment->appointment_date->toDateString(),
            'appointmentTime' => substr((string) $appointment->start_time, 0, 5),
            'witnessName'     => auth()->user()?->name ?? '',
        ]);
    }

    public function checkIn(Request $request, Appointment $appointment)
    {
        $data = $request->validate([
            'action' => ['required', 'in:verify_digital,complete_paper,decline_kvkk'],
            'name'   => ['required_if:action,complete_paper', 'nullable', 'string', 'max:150'],
        ]);

        try {
            $actorId = auth()->id();

            DB::transaction(function () use ($data, $appointment, $actorId) {
                $locked = Appointment::with(['patient', 'timeSlot'])->lockForUpdate()->findOrFail($appointment->id);
                if ($locked->status !== 'scheduled') {
                    throw new DomainException('لا يمكن استكمال التحقق لموعد غير نشط.');
                }

                $patient = Patient::lockForUpdate()->findOrFail($locked->patient_id);

                if ($data['action'] === 'decline_kvkk') {
                    $locked->update([
                        'status'        => 'cancelled',
                        'consent_state' => ConsentState::Declined->value,
                        'staff_comment' => null,
                    ]);

                    if ($locked->time_slot_id) {
                        $slot = TimeSlot::lockForUpdate()->find($locked->time_slot_id);
                        if ($slot) {
                            $slot->update(['status' => 'available', 'available_at' => null]);
                        }
                    }

                    AuditLoggerService::log(
                        'kvkk_declined_by_patient_no_data_retained',
                        $locked,
                        null,
                        [
                            'appointment_id' => $locked->id,
                            'time_slot_id'   => $locked->time_slot_id,
                            'actor_user_id'  => $actorId,
                            'reason'         => 'kvkk_declined_by_patient_no_data_retained',
                        ],
                        $actorId
                    );

                    return;
                }

                if ($data['action'] === 'verify_digital') {
                    $version = $this->kvkkPolicy->currentVersion();
                    $consent = $locked->patientConsent;

                    if (!$consent && !empty($patient->last_registered_name)) {
                        $consent = PatientConsent::where('patient_id', $patient->id)
                            ->where('consent_type', 'kvkk')
                            ->where('policy_version', $version)
                            ->where('declared_name', $patient->last_registered_name)
                            ->orderByDesc('consented_at')
                            ->orderByDesc('id')
                            ->first();
                    }

                    if (!$consent || $consent->status !== 'accepted') {
                        throw new DomainException('لا توجد موافقة رقمية صالحة لهذا المريض.');
                    }

                    $locked->update([
                        'consent_state'         => ConsentState::VerifiedDigital->value,
                        'patient_consent_id'    => $consent->id,
                        'id_verified_at'        => now(),
                        'checked_in_at'         => now(),
                        'checked_in_by_user_id' => $actorId,
                    ]);

                    AuditLoggerService::log('appointment_checkin_verified_digital', $locked, null, $locked->fresh()->toArray(), $actorId);
                    return;
                }

                // complete_paper
                $validName = $this->kvkkPolicy->normalizeAndValidateName((string) ($data['name'] ?? ''));
                if ($validName === null) {
                    throw new DomainException('يرجى إدخال الاسم الكامل بالأحرف الإنجليزية أو التركية فقط كما في الهوية أو جواز السفر.');
                }

                $version = $this->kvkkPolicy->currentVersion();
                $paperRef = sprintf('KVKK-%s-A%05d', $locked->appointment_date->toDateString(), $locked->id);
                $hasRealPhone = $this->isRealPhone((string) $patient->phone_number);

                $consent = PatientConsent::create([
                    'patient_id'          => $patient->id,
                    'wa_id'               => $hasRealPhone ? $patient->phone_number : null,
                    'declared_name'       => $validName,
                    'consent_type'        => 'kvkk',
                    'consent_channel'     => ConsentChannel::DeskPaper->value,
                    'recorded_by_user_id' => $actorId,
                    'paper_ref'           => $paperRef,
                    'policy_version'      => $version,
                    'policy_text_hash'    => $this->kvkkPolicy->getPolicyHash($version),
                    'policy_url'          => $this->kvkkPolicy->getPolicyUrl($version),
                    'status'              => 'accepted',
                    'inbound_reply_wamid' => null,
                    'consented_at'        => now('UTC'),
                ]);

                $patient->update([
                    'last_registered_name' => $validName,
                    'kvkk_accepted'        => true,
                ]);

                $locked->update([
                    'consent_state'         => ConsentState::VerifiedPaper->value,
                    'patient_consent_id'    => $consent->id,
                    'id_verified_at'        => now(),
                    'checked_in_at'         => now(),
                    'checked_in_by_user_id' => $actorId,
                ]);

                AuditLoggerService::log('appointment_checkin_verified_paper', $locked, null, $locked->fresh()->toArray(), $actorId);
            });

            return response()->json([
                'message' => $data['action'] === 'decline_kvkk'
                    ? 'تم إلغاء الموعد وتحرير الخانة دون الاحتفاظ ببيانات المريض.'
                    : 'تم توثيق الهوية وموافقة KVKK بنجاح.',
            ]);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function resendWhatsApp(Appointment $appointment)
    {
        $lock = Cache::lock("desk_resend:{$appointment->id}", 15);
        if (!$lock->get()) {
            return response()->json(['message' => 'جاري إرسال الرسالة، يرجى الانتظار.'], 429);
        }

        try {
            $appointment->load(['patient', 'provider.specialty']);
            $phone = (string) ($appointment->patient?->phone_number ?? '');

            if (!$this->isRealPhone($phone)) {
                return response()->json(['message' => 'لا يوجد رقم واتساب صالح لهذا المريض.'], 422);
            }

            $freshKey = 'manual-resend:' . $appointment->id . ':' . Str::uuid();
            $type = $appointment->wa_notify_type ?: 'booking_confirm';

            $result = match ($type) {
                'phone_notice' => $this->sendPhoneNotice($appointment, $phone, $freshKey),
                'cancellation' => $this->sendCancellationApology($appointment, $phone, 'تم إلغاء الموعد من قبل الاستقبال', $freshKey),
                default        => $this->sendBookingConfirmation($appointment, $phone, $freshKey),
            };

            $newStatus = $result->sent ? WaNotifyStatus::Sent->value : WaNotifyStatus::Failed->value;
            $appointment->update([
                'wa_notify_status' => $newStatus,
                'wa_notify_type'   => $type,
                'wa_notify_wamid'  => $result->outboundWamid ?? $appointment->wa_notify_wamid,
            ]);

            return response()->json([
                'message'          => $result->sent ? 'تمت إعادة إرسال رسالة واتساب بنجاح.' : 'فشل الإرسال عبر واتساب. يرجى التنبيه هاتفياً.',
                'wa_notify_status' => $newStatus,
            ], $result->sent ? 200 : 502);
        } finally {
            $lock->release();
        }
    }

    public function markPhoneNotified(Appointment $appointment)
    {
        $oldValues = $appointment->toArray();
        $appointment->update([
            'wa_notify_status' => WaNotifyStatus::NotifiedByPhone->value,
        ]);

        AuditLoggerService::log(
            'appointment_notified_by_phone',
            $appointment,
            $oldValues,
            $appointment->fresh()->toArray(),
            auth()->id()
        );

        return response()->json([
            'message'          => 'تم توثيق التنبيه الهاتفي بنجاح.',
            'wa_notify_status' => WaNotifyStatus::NotifiedByPhone->value,
        ]);
    }

    private function sendBookingConfirmation(Appointment $appointment, string $phone, string $idempotencyKey): WhatsAppSendResult
    {
        $appointment->loadMissing('provider.specialty');
        $dateStr = $appointment->appointment_date->toDateString();
        $timeStr = substr((string) $appointment->start_time, 0, 5);
        $providerName = $appointment->provider?->name ?? 'الطبيب';

        $body = "✅ تم تأكيد موعدك رقم #{$appointment->id}\n• الطبيب: {$providerName}\n• التاريخ: {$dateStr}\n• الساعة: {$timeStr}\nيرجى الحضور قبل الموعد بـ 10 دقائق.";

        return $this->whatsapp->sendTextOrTemplateNow(
            $phone,
            $body,
            config('services.whatsapp.template_booking_confirm_name'),
            [(string) $appointment->id, $dateStr, $timeStr, $providerName],
            $idempotencyKey
        );
    }

    private function sendPhoneNotice(Appointment $appointment, string $phone, string $idempotencyKey): WhatsAppSendResult
    {
        $dateStr = $appointment->appointment_date->toDateString();
        $timeStr = substr((string) $appointment->start_time, 0, 5);
        $body = "مرحباً، تم تسجيل موعدكم الهاتفي بتاريخ {$dateStr} الساعة {$timeStr}.\nيرجى إحضار الهوية أو جواز السفر عند الحضور لاستكمال التسجيل وموافقة KVKK.\nملاحظة: في حال عدم الحضور والاستكمال قبل نهاية يوم الموعد (23:55) سيتم إلغاء الحجز تلقائياً.";

        return $this->whatsapp->sendTextOrTemplateNow(
            $phone,
            $body,
            config('services.whatsapp.template_phone_notice_name'),
            [$dateStr, $timeStr],
            $idempotencyKey
        );
    }

    private function sendCancellationApology(Appointment $appointment, string $phone, string $reason, string $idempotencyKey): WhatsAppSendResult
    {
        $body = "نعتذر منكم، تم إلغاء موعدكم للسبب التالي: {$reason}. يمكنكم حجز موعد جديد في وقت لاحق عبر المحادثة. نشكر تفهمكم.";

        return $this->whatsapp->sendTextOrTemplateNow(
            $phone,
            $body,
            config('services.whatsapp.template_cancellation_name'),
            [$reason],
            $idempotencyKey
        );
    }

    private function isRealPhone(string $phone): bool
    {
        return $phone !== '' && !str_starts_with($phone, 'WALKIN-') && preg_match('/^\d{8,20}$/', $phone) === 1;
    }

    private function ensureNotPast(Appointment $appointment): void
    {
        if (Carbon::parse($appointment->appointment_date)->lt(Carbon::today())) {
            abort(403, 'لا يمكن تعديل موعد بتاريخ سابق.');
        }
    }
}
