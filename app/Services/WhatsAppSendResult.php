<?php

namespace App\Services;

readonly class WhatsAppSendResult
{
    public function __construct(
        public bool $sent,
        public ?string $outboundWamid = null,
        public bool $skippedDuplicate = false,
        public ?string $failureClassification = null,
        public ?int $httpStatus = null,
        public ?string $metaErrorCode = null,
        public string $reason = ''
    ) {}
}
