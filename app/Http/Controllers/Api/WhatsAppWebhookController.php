<?php

namespace App\Http\Controllers\Api;

use App\Enums\WaNotifyStatus;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Services\WhatsAppBotEngine;
use App\Services\WhatsAppCloudService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class WhatsAppWebhookController extends Controller
{
    public function __construct(
        private readonly WhatsAppBotEngine $botEngine,
        private readonly WhatsAppCloudService $whatsapp
    ) {}

    /**
     * Meta Webhook Verification (GET).
     */
    public function verify(Request $request): Response
    {
        $mode = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');

        if ($mode === 'subscribe' && $token === config('services.whatsapp.verify_token')) {
            return response((string) $challenge, 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    /**
     * Incoming WhatsApp Messages & Interactive Replies (POST).
     */
    public function handle(Request $request): Response
    {
        // Verify Meta Payload Signature whenever in production or real credentials are configured
        $appSecret = (string) config('services.whatsapp.app_secret');
        $isPlaceholderSecret = $appSecret === '' || $appSecret === 'your_meta_app_secret';
        $hasRealCredentials = !config('services.whatsapp.sandbox', true)
            && !empty(config('services.whatsapp.access_token'));

        if ((app()->environment('production') || $hasRealCredentials) && $isPlaceholderSecret) {
            Log::error('WhatsApp Webhook App Secret is not configured.');
            return response('Webhook secret not configured', 500);
        }

        if (!$isPlaceholderSecret) {
            $signature = $request->header('X-Hub-Signature-256');
            $expected = 'sha256=' . hash_hmac('sha256', $request->getContent(), $appSecret);

            if (!$signature || !hash_equals($expected, $signature)) {
                Log::warning('Invalid WhatsApp Webhook Signature');
                return response('Invalid signature', 401);
            }
        }

        $payload = $request->all();
        $entries = $payload['entry'] ?? [];

        foreach ($entries as $entry) {
            $changes = $entry['changes'] ?? [];
            foreach ($changes as $change) {
                $value = $change['value'] ?? [];

                // Handle delivery status receipts without triggering bot replies/transitions
                $statuses = $value['statuses'] ?? [];
                if (is_array($statuses) && $statuses !== []) {
                    $this->handleStatuses($statuses);
                }

                $messages = $value['messages'] ?? [];
                if (!is_array($messages)) {
                    continue;
                }

                foreach ($messages as $message) {
                    $this->processInboundMessage($message);
                }
            }
        }

        // Meta requires an immediate 200 OK response
        return response('EVENT_RECEIVED', 200);
    }

    private function handleStatuses(array $statuses): void
    {
        foreach ($statuses as $statusItem) {
            if (!is_array($statusItem)) {
                continue;
            }

            $status = $statusItem['status'] ?? null;
            $wamid = trim((string) ($statusItem['id'] ?? ''));

            if ($status === 'failed' && $wamid !== '') {
                Appointment::where('wa_notify_wamid', $wamid)
                    ->where('wa_notify_status', WaNotifyStatus::Sent->value)
                    ->update(['wa_notify_status' => WaNotifyStatus::Failed->value]);
            }
        }
    }

    private function processInboundMessage(mixed $message): void
    {
        if (!is_array($message)) {
            return;
        }

        $from = trim((string) ($message['from'] ?? ''));
        $cleanPhone = preg_replace('/\D+/', '', $from);
        $wamid = trim((string) ($message['id'] ?? ''));

        // Skip malformed entries missing sender or wamid
        if ($cleanPhone === '' || $wamid === '') {
            return;
        }

        // Per-phone burst limiter (20 messages / 10s): drop excess quietly with HTTP 200
        $burstKey = 'wa_burst:' . hash('sha256', $cleanPhone);
        if (RateLimiter::tooManyAttempts($burstKey, 20)) {
            return;
        }
        RateLimiter::hit($burstKey, 10);

        $type = (string) ($message['type'] ?? '');
        if (!in_array($type, ['text', 'interactive'], true)) {
            $cooldownKey = 'wa_media_cooldown:' . hash('sha256', $cleanPhone);
            if (Cache::add($cooldownKey, true, now()->addMinutes(2))) {
                try {
                    $this->whatsapp->sendText(
                        $cleanPhone,
                        'يقبل البوت الرسائل النصية والأزرار فقط.',
                        'media-reject:' . $wamid
                    );
                } catch (\Throwable) {
                    // Never block webhook 200 on media notice failure
                }
            }
            return;
        }

        $metaTimestamp = isset($message['timestamp']) ? trim((string) $message['timestamp']) : null;
        $inputId = '';
        $inputText = '';

        if ($type === 'text') {
            $inputText = (string) ($message['text']['body'] ?? '');
            $inputId = trim($inputText);
        } elseif ($type === 'interactive') {
            $interactiveType = $message['interactive']['type'] ?? '';
            if ($interactiveType === 'button_reply') {
                $inputId = (string) ($message['interactive']['button_reply']['id'] ?? '');
                $inputText = (string) ($message['interactive']['button_reply']['title'] ?? '');
            } elseif ($interactiveType === 'list_reply') {
                $inputId = (string) ($message['interactive']['list_reply']['id'] ?? '');
                $inputText = (string) ($message['interactive']['list_reply']['title'] ?? '');
            }
        }

        if ($inputId === '' && $inputText === '') {
            return;
        }

        $this->botEngine->handleIncoming(
            $cleanPhone,
            $inputId,
            $inputText,
            $wamid,
            $metaTimestamp !== '' ? $metaTimestamp : null
        );
    }
}
