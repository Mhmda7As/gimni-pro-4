<?php

namespace App\Services;

use App\Enums\WhatsAppDeliveryClass;
use App\Jobs\SendWhatsAppMessageJob;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class WhatsAppCloudService
{
    private string $baseUrl;
    private string $token;

    public function __construct()
    {
        $version = config('services.whatsapp.version', 'v21.0');
        $phoneId = config('services.whatsapp.phone_number_id');
        $this->token = (string) config('services.whatsapp.access_token');
        $this->baseUrl = "https://graph.facebook.com/{$version}/{$phoneId}/messages";
    }

    /**
     * Send a plain text message.
     */
    public function sendText(
        string $to,
        string $body,
        ?string $idempotencyKey = null,
        WhatsAppDeliveryClass $deliveryClass = WhatsAppDeliveryClass::DirectInteractive
    ): bool {
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body' => $body,
            ],
        ];

        return $this->dispatchByClass($payload, $idempotencyKey, $deliveryClass)->sent;
    }

    /**
     * Send interactive reply buttons (max 3 buttons, title max 20 chars).
     *
     * @param array<int, array{id: string, title: string}> $buttons
     */
    public function sendButtons(
        string $to,
        string $bodyText,
        array $buttons,
        ?string $headerText = null,
        ?string $idempotencyKey = null,
        WhatsAppDeliveryClass $deliveryClass = WhatsAppDeliveryClass::DirectInteractive
    ): bool {
        $formattedButtons = array_map(fn ($btn) => [
            'type' => 'reply',
            'reply' => [
                'id' => $btn['id'],
                'title' => mb_substr($btn['title'], 0, 20),
            ],
        ], array_slice($buttons, 0, 3));

        $interactive = [
            'type' => 'button',
            'body' => ['text' => $bodyText],
            'action' => ['buttons' => $formattedButtons],
        ];

        if ($headerText) {
            $interactive['header'] = [
                'type' => 'text',
                'text' => mb_substr($headerText, 0, 60),
            ];
        }

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'interactive',
            'interactive' => $interactive,
        ];

        return $this->dispatchByClass($payload, $idempotencyKey, $deliveryClass)->sent;
    }

    /**
     * Send an interactive list menu (max 10 rows, row title max 24 chars).
     *
     * @param array<int, array{id: string, title: string, description?: string}> $rows
     */
    public function sendList(
        string $to,
        string $bodyText,
        string $buttonLabel,
        string $sectionTitle,
        array $rows,
        ?string $idempotencyKey = null,
        WhatsAppDeliveryClass $deliveryClass = WhatsAppDeliveryClass::DirectInteractive
    ): bool {
        $formattedRows = array_map(function ($row) {
            $item = [
                'id' => $row['id'],
                'title' => mb_substr($row['title'], 0, 24),
            ];
            if (!empty($row['description'])) {
                $item['description'] = mb_substr($row['description'], 0, 72);
            }
            return $item;
        }, array_slice($rows, 0, 10));

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'interactive',
            'interactive' => [
                'type' => 'list',
                'body' => ['text' => $bodyText],
                'action' => [
                    'button' => mb_substr($buttonLabel, 0, 20),
                    'sections' => [
                        [
                            'title' => mb_substr($sectionTitle, 0, 24),
                            'rows' => $formattedRows,
                        ],
                    ],
                ],
            ],
        ];

        return $this->dispatchByClass($payload, $idempotencyKey, $deliveryClass)->sent;
    }

    /**
     * Build a Meta template payload when a template name is configured.
     *
     * @param array<int, string> $bodyParameters
     */
    public function buildTemplatePayload(string $to, string $templateName, array $bodyParameters = [], ?string $lang = null): array
    {
        $languageCode = $lang ?: (string) config('services.whatsapp.template_lang', 'ar');
        $components = [];

        if ($bodyParameters !== []) {
            $components[] = [
                'type' => 'body',
                'parameters' => array_map(fn (string $val) => [
                    'type' => 'text',
                    'text' => $val,
                ], $bodyParameters),
            ];
        }

        return [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'template',
            'template' => [
                'name' => $templateName,
                'language' => ['code' => $languageCode],
                'components' => $components,
            ],
        ];
    }

    /**
     * Direct-send text or configured template immediately and return structured WhatsAppSendResult.
     *
     * @param array<int, string> $templateParams
     */
    public function sendTextOrTemplateNow(
        string $to,
        string $fallbackBody,
        ?string $templateName = null,
        array $templateParams = [],
        ?string $idempotencyKey = null
    ): WhatsAppSendResult {
        $payload = $templateName
            ? $this->buildTemplatePayload($to, $templateName, $templateParams)
            : [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $to,
                'type' => 'text',
                'text' => [
                    'preview_url' => false,
                    'body' => $fallbackBody,
                ],
            ];

        return $this->sendNow(
            $payload,
            $idempotencyKey,
            WhatsAppDeliveryClass::DirectInteractive,
            allowInlineRetry: true
        );
    }

    /**
     * Legacy compatibility wrapper for callers expecting an exception on failure.
     */
    public function sendRawPayload(array $payload, ?string $idempotencyKey = null): void
    {
        $result = $this->sendNow(
            $payload,
            $idempotencyKey,
            WhatsAppDeliveryClass::DeferredFifo,
            allowInlineRetry: false
        );

        if (!$result->sent) {
            throw new RuntimeException('WhatsApp Cloud API request failed: ' . $result->reason);
        }
    }

    /**
     * Centralized Option A Conservative Meta Graph API sender.
     */
    public function sendNow(
        array $payload,
        ?string $idempotencyKey = null,
        WhatsAppDeliveryClass $deliveryClass = WhatsAppDeliveryClass::DirectInteractive,
        bool $allowInlineRetry = true,
        int $jobTimeout = 15
    ): WhatsAppSendResult {
        $startedAt = microtime(true);
        $rawKey = $idempotencyKey ?: (string) Str::uuid();
        $keyHash = hash('sha256', $rawKey);
        $recipientLast4 = substr(preg_replace('/\D+/', '', (string) ($payload['to'] ?? '')), -4) ?: '0000';
        $messageType = (string) ($payload['type'] ?? 'unknown');

        if (config('services.whatsapp.sandbox', true) || empty($this->token)) {
            Log::info('WhatsApp Dry-Run Dispatch', [
                'delivery_class' => $deliveryClass->value,
                'message_type' => $messageType,
                'recipient_last4' => $recipientLast4,
                'idempotency_key' => $keyHash,
            ]);

            return new WhatsAppSendResult(
                sent: true,
                outboundWamid: 'wamid.sandbox.' . Str::uuid(),
                httpStatus: 200,
                reason: 'sandbox_dry_run'
            );
        }

        $connectTimeout = max(1, min(15, (int) config('services.whatsapp.connect_timeout', 3)));
        $timeout = max($connectTimeout, min(30, (int) config('services.whatsapp.timeout', 6)));
        $ttl = max(3600, (int) config('services.whatsapp.idempotency_ttl', 86400));
        $turnBudget = max(4, min(20, (int) config('services.whatsapp.turn_retry_budget_seconds', 12)));

        $sentCacheKey = 'wa_outbound_sent:' . $keyHash;
        if (Cache::has($sentCacheKey)) {
            return new WhatsAppSendResult(
                sent: true,
                skippedDuplicate: true,
                reason: 'duplicate_skipped'
            );
        }

        $maxAttempts = ($deliveryClass === WhatsAppDeliveryClass::DirectInteractive && $allowInlineRetry) ? 2 : 1;
        $leaseSeconds = $deliveryClass === WhatsAppDeliveryClass::DirectInteractive
            ? max(30, $maxAttempts * $timeout + 17)
            : max(45, $jobTimeout + 15);

        $lock = Cache::lock('wa_outbound_lock:' . $keyHash, $leaseSeconds);
        if (!$lock->get()) {
            return new WhatsAppSendResult(
                sent: false,
                failureClassification: 'lock_contention',
                reason: 'Concurrent send lock held'
            );
        }

        try {
            if (Cache::has($sentCacheKey)) {
                return new WhatsAppSendResult(
                    sent: true,
                    skippedDuplicate: true,
                    reason: 'duplicate_skipped_in_lock'
                );
            }

            $attempt = 0;
            $retryAttempted = false;

            while ($attempt < $maxAttempts) {
                $attempt++;
                $result = $this->executeHttpAttempt($payload, $connectTimeout, $timeout);

                if ($result['sent']) {
                    Cache::put($sentCacheKey, true, now()->addSeconds($ttl));
                    Cache::forget('wa_circuit_breaker_count');

                    return new WhatsAppSendResult(
                        sent: true,
                        outboundWamid: $result['outbound_wamid'],
                        httpStatus: $result['http_status'],
                        reason: 'accepted_by_meta'
                    );
                }

                $classification = $result['classification'];
                $canRetryInline = $attempt < $maxAttempts
                    && $deliveryClass === WhatsAppDeliveryClass::DirectInteractive
                    && $allowInlineRetry
                    && $classification === 'pre_acceptance_transient'
                    && $result['retry_after_ok'];

                $elapsed = microtime(true) - $startedAt;
                if ($canRetryInline && ($elapsed + 0.5 + $timeout) <= $turnBudget) {
                    $retryAttempted = true;
                    usleep(500_000);
                    continue;
                }

                $this->logRedactedFailure(
                    classification: $classification,
                    deliveryClass: $deliveryClass,
                    messageType: $messageType,
                    recipientLast4: $recipientLast4,
                    keyHash: $keyHash,
                    httpStatus: $result['http_status'],
                    metaErrorCode: $result['meta_error_code'],
                    metaErrorSubcode: $result['meta_error_subcode'],
                    fbtraceId: $result['fbtrace_id'],
                    retryAttempted: $retryAttempted,
                    elapsedMs: (int) round((microtime(true) - $startedAt) * 1000),
                    reason: $result['reason']
                );

                return new WhatsAppSendResult(
                    sent: false,
                    failureClassification: $classification,
                    httpStatus: $result['http_status'],
                    metaErrorCode: $result['meta_error_code'],
                    reason: $result['reason']
                );
            }

            return new WhatsAppSendResult(
                sent: false,
                failureClassification: 'delivery_unknown',
                reason: 'Exhausted send attempts'
            );
        } finally {
            $lock->release();
        }
    }

    private function dispatchByClass(
        array $payload,
        ?string $idempotencyKey,
        WhatsAppDeliveryClass $deliveryClass
    ): WhatsAppSendResult {
        if ($deliveryClass === WhatsAppDeliveryClass::DeferredFifo) {
            $key = $idempotencyKey ?: (string) Str::uuid();
            SendWhatsAppMessageJob::dispatch($payload, $key)
                ->onQueue('deferred')
                ->afterCommit();

            return new WhatsAppSendResult(sent: true, reason: 'queued_deferred');
        }

        $mode = strtolower(trim((string) config('services.whatsapp.interactive_send_mode', 'direct')));
        if (!in_array($mode, ['direct', 'queue'], true)) {
            Log::warning('Invalid WHATSAPP_INTERACTIVE_SEND_MODE configured; falling back to direct.', [
                'configured_mode' => $mode,
            ]);
            $mode = 'direct';
        }

        if ($mode === 'queue') {
            $key = $idempotencyKey ?: (string) Str::uuid();
            SendWhatsAppMessageJob::dispatch($payload, $key)->afterCommit();

            return new WhatsAppSendResult(sent: true, reason: 'queued_interactive');
        }

        return $this->sendNow(
            $payload,
            $idempotencyKey,
            WhatsAppDeliveryClass::DirectInteractive,
            allowInlineRetry: true
        );
    }

    /**
     * @return array{sent: bool, outbound_wamid: ?string, http_status: ?int, meta_error_code: ?string, meta_error_subcode: ?string, fbtrace_id: ?string, classification: string, retry_after_ok: bool, reason: string}
     */
    private function executeHttpAttempt(array $payload, int $connectTimeout, int $timeout): array
    {
        try {
            /** @var Response $response */
            $response = Http::withToken($this->token)
                ->connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->acceptJson()
                ->post($this->baseUrl, $payload);

            if ($response->successful()) {
                $wamid = $response->json('messages.0.id');
                return [
                    'sent' => true,
                    'outbound_wamid' => is_string($wamid) && $wamid !== '' ? $wamid : null,
                    'http_status' => $response->status(),
                    'meta_error_code' => null,
                    'meta_error_subcode' => null,
                    'fbtrace_id' => null,
                    'classification' => 'ok',
                    'retry_after_ok' => false,
                    'reason' => 'accepted_by_meta',
                ];
            }

            $status = $response->status();
            $json = $response->json() ?? [];
            $error = is_array($json['error'] ?? null) ? $json['error'] : [];
            $metaCode = isset($error['code']) ? (string) $error['code'] : null;
            $metaSubcode = isset($error['error_subcode']) ? (string) $error['error_subcode'] : null;
            $fbtraceId = isset($error['fbtrace_id']) ? (string) $error['fbtrace_id'] : null;

            $retryAfterHeader = $response->header('Retry-After');
            $retryAfterOk = $retryAfterHeader === null || $retryAfterHeader === '' || (is_numeric($retryAfterHeader) && (float) $retryAfterHeader <= 1.0);

            if ($status === 429 || $status === 503) {
                $classification = 'pre_acceptance_transient';
            } elseif (in_array($status, [408, 500, 502, 504], true)) {
                $classification = 'delivery_unknown';
            } elseif ($status >= 400 && $status < 500) {
                $classification = 'permanent_4xx';
            } else {
                $classification = 'delivery_unknown';
            }

            return [
                'sent' => false,
                'outbound_wamid' => null,
                'http_status' => $status,
                'meta_error_code' => $metaCode,
                'meta_error_subcode' => $metaSubcode,
                'fbtrace_id' => $fbtraceId,
                'classification' => $classification,
                'retry_after_ok' => $status === 429 ? $retryAfterOk : true,
                'reason' => "HTTP {$status}" . ($metaCode ? " (Meta {$metaCode})" : ''),
            ];
        } catch (ConnectionException $e) {
            $prev = $e->getPrevious();
            $isPreTransmission = $prev instanceof ConnectException && $this->isPositivelyPreTransmission($prev);

            return [
                'sent' => false,
                'outbound_wamid' => null,
                'http_status' => null,
                'meta_error_code' => null,
                'meta_error_subcode' => null,
                'fbtrace_id' => null,
                'classification' => $isPreTransmission ? 'pre_acceptance_transient' : 'delivery_unknown',
                'retry_after_ok' => $isPreTransmission,
                'reason' => $isPreTransmission ? 'Pre-transmission connect failure' : 'Ambiguous transport timeout/drop',
            ];
        } catch (\Throwable $e) {
            return [
                'sent' => false,
                'outbound_wamid' => null,
                'http_status' => null,
                'meta_error_code' => null,
                'meta_error_subcode' => null,
                'fbtrace_id' => null,
                'classification' => 'delivery_unknown',
                'retry_after_ok' => false,
                'reason' => 'Unexpected transport error',
            ];
        }
    }

    private function isPositivelyPreTransmission(ConnectException $e): bool
    {
        $ctx = $e->getHandlerContext();
        if (!is_array($ctx) || $ctx === []) {
            return false;
        }

        $errno = (int) ($ctx['errno'] ?? 0);
        if (in_array($errno, [6, 7], true)) {
            return true;
        }

        $connectTime = (float) ($ctx['connect_time'] ?? -1);
        $pretransferTime = (float) ($ctx['pretransfer_time'] ?? -1);
        $startTransferTime = (float) ($ctx['starttransfer_time'] ?? -1);
        $primaryIp = (string) ($ctx['primary_ip'] ?? '');

        if ($errno === 28 && $connectTime === 0.0 && $pretransferTime === 0.0) {
            return true;
        }

        return $primaryIp === '' && $startTransferTime === 0.0 && $pretransferTime <= 0.0;
    }

    private function logRedactedFailure(
        string $classification,
        WhatsAppDeliveryClass $deliveryClass,
        string $messageType,
        string $recipientLast4,
        string $keyHash,
        ?int $httpStatus,
        ?string $metaErrorCode,
        ?string $metaErrorSubcode,
        ?string $fbtraceId,
        bool $retryAttempted,
        int $elapsedMs,
        string $reason
    ): void {
        $context = [
            'failure_classification' => $classification,
            'delivery_class' => $deliveryClass->value,
            'message_type' => $messageType,
            'recipient_last4' => $recipientLast4,
            'idempotency_key' => $keyHash,
            'http_status' => $httpStatus,
            'meta_error_code' => $metaErrorCode,
            'meta_error_subcode' => $metaErrorSubcode,
            'fbtrace_id' => $fbtraceId,
            'retry_attempted' => $retryAttempted,
            'elapsed_ms' => $elapsedMs,
            'reason' => $reason,
        ];

        $isAuthError = in_array($httpStatus, [401, 403], true) || $metaErrorCode === '190';
        if ($isAuthError) {
            Log::critical('WhatsApp Cloud API authentication/authorization failure.', $context);
            $this->maybeEmitCircuitBreakerAlert('auth_failure', $context);
            return;
        }

        Log::warning('WhatsApp Cloud API delivery issue.', $context);

        if ($httpStatus === 503) {
            $this->maybeEmitCircuitBreakerAlert('service_unavailable', $context);
        }
    }

    private function maybeEmitCircuitBreakerAlert(string $kind, array $context): void
    {
        $count = (int) Cache::increment('wa_circuit_breaker_count');
        if ($count >= 3 && Cache::add('wa_circuit_breaker_alert_' . $kind, true, now()->addMinutes(15))) {
            Log::critical("WhatsApp Cloud API circuit-breaker alert ({$kind}).", $context);
        }
    }
}
