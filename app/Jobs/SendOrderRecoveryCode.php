<?php

namespace App\Jobs;

use App\Services\OrderRecoveryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Look up the order and email its recovery code. The payload never contains the code.
 */
class SendOrderRecoveryCode implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public int $backoff = 10;

    public function __construct(
        private readonly string $challengeId,
        private readonly string $reference,
    ) {}

    public function handle(OrderRecoveryService $recovery): void
    {
        $recovery->sendCode($this->challengeId, $this->reference);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Order recovery code could not be sent', [
            'order_reference' => $this->reference,
            'exception' => $exception::class,
        ]);
    }
}
