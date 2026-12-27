<?php

namespace App\Jobs;

use App\Services\WhatsAppCloudService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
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
        $sentCacheKey = 'wa_outbound_sent:' . $this->idempotencyKey;
        if (Cache::has($sentCacheKey)) {
            Log::info('Duplicate outbound WhatsApp job skipped.', [
                'idempotency_key' => $this->idempotencyKey,
            ]);
            return;
        }

        $lock = Cache::lock('wa_outbound_lock:' . $this->idempotencyKey, 20);
        if (!$lock->get()) {
            return;
        }

        try {
            if (Cache::has($sentCacheKey)) {
                return;
            }

            $whatsapp->sendRawPayload($this->payload);
            Cache::put($sentCacheKey, true, now()->addHours(24));
        } finally {
            $lock->release();
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('WhatsApp outbound message permanently failed after retries.', [
            'idempotency_key' => $this->idempotencyKey,
            'to' => $this->payload['to'] ?? null,
            'type' => $this->payload['type'] ?? null,
            'error' => $exception->getMessage(),
        ]);
    }
}
