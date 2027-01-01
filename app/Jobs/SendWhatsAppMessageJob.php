<?php

namespace App\Jobs;

use App\Enums\ConsentState;
use App\Enums\WhatsAppDeliveryClass;
use App\Models\Appointment;
use App\Services\WhatsAppCloudService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class SendWhatsAppMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60];

    public int $timeout = 15;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public readonly array $payload,
        public readonly string $idempotencyKey
    ) {}

    public function handle(WhatsAppCloudService $whatsapp): void
    {
        $outboundPayload = $this->resolveOutboundPayload();
        if ($outboundPayload === null) {
            return;
        }

        $result = $whatsapp->sendNow(
            $outboundPayload,
            $this->idempotencyKey,
            WhatsAppDeliveryClass::DeferredFifo,
            allowInlineRetry: false,
            jobTimeout: $this->timeout
        );

        if ($result->sent) {
            return;
        }

        if ($result->failureClassification === 'lock_contention') {
            $this->release(10);
            return;
        }

        if (in_array($result->failureClassification, ['permanent_4xx', 'delivery_unknown'], true)) {
            $this->fail(new RuntimeException("WhatsApp deferred send halted ({$result->failureClassification}): {$result->reason}"));
            return;
        }

        throw new RuntimeException("WhatsApp deferred send transient failure ({$result->failureClassification}): {$result->reason}");
    }

    /**
     * Resolve minimal deferred reminder reference payloads and re-verify appointment state.
     *
     * @return array<string, mixed>|null
     */
    private function resolveOutboundPayload(): ?array
    {
        if (($this->payload['kind'] ?? null) !== 'reminder_wave') {
            return $this->payload;
        }

        $appointmentId = (int) ($this->payload['appointment_id'] ?? 0);
        $expectedDate = (string) ($this->payload['expected_date'] ?? '');
        $expectedTime = (string) ($this->payload['expected_time'] ?? '');

        $appointment = Appointment::with(['patient', 'provider.specialty'])
            ->find($appointmentId);

        if (!$appointment || $appointment->trashed()) {
            return null;
        }

        if ($appointment->status !== 'scheduled') {
            return null;
        }

        if (!in_array($appointment->consent_state, [
            ConsentState::VerifiedDigital->value,
            ConsentState::VerifiedPaper->value,
        ], true)) {
            return null;
        }

        if ($appointment->appointment_date->toDateString() !== $expectedDate || substr((string) $appointment->start_time, 0, 5) !== substr($expectedTime, 0, 5)) {
            return null;
        }

        $tz = (string) config('services.whatsapp.reminder_timezone', 'Asia/Istanbul');
        $slotDateTime = $appointment->appointment_date->copy()
            ->setTimezone($tz)
            ->setTimeFromTimeString((string) $appointment->start_time);

        if ($slotDateTime->lte(now($tz))) {
            return null;
        }

        $phone = preg_replace('/\D+/', '', (string) ($appointment->patient?->phone_number ?? ''));
        if ($phone === '') {
            return null;
        }

        $providerName = trim(($appointment->provider?->title ? $appointment->provider->title . ' ' : '') . ($appointment->provider?->name ?? 'الطبيب'));
        $specialtyName = $appointment->provider?->specialty?->name ?? '';
        $dateStr = $appointment->appointment_date->toDateString();
        $timeStr = substr((string) $appointment->start_time, 0, 5);

        $templateName = config('services.whatsapp.template_reminder_name');
        if (is_string($templateName) && $templateName !== '') {
            return app(WhatsAppCloudService::class)->buildTemplatePayload(
                $phone,
                $templateName,
                [$dateStr, $timeStr, $providerName, $specialtyName]
            );
        }

        $body = "تذكير بموعدكم الطبي اليوم:\n"
            . "• التاريخ: {$dateStr}\n"
            . "• الساعة: {$timeStr}\n"
            . "• الطبيب: {$providerName}"
            . ($specialtyName !== '' ? " ({$specialtyName})" : '')
            . "\n\nيرجى الحضور قبل الموعد بـ 10 دقائق.";

        return [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $phone,
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body' => $body,
            ],
        ];
    }

    public function failed(Throwable $exception): void
    {
        $recipientLast4 = isset($this->payload['to'])
            ? (substr(preg_replace('/\D+/', '', (string) $this->payload['to']), -4) ?: '0000')
            : null;

        Log::error('WhatsApp outbound message permanently failed.', [
            'idempotency_key' => hash('sha256', $this->idempotencyKey),
            'recipient_last4' => $recipientLast4,
            'type' => $this->payload['type'] ?? ($this->payload['kind'] ?? null),
            'error' => $exception->getMessage(),
        ]);
    }
}
