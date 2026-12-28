<?php

namespace App\Services;

use App\Jobs\SendOrderRecoveryCode;
use App\Mail\OrderRecoveryCodeMail;
use App\Models\Order;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Gives a guest access to one order again after proving control of its email address.
 *
 * Every request opens a challenge bound to the current session, whether or not the order
 * exists. The queued job looks the order up and creates the code, so neither the answer
 * nor its duration reveals anything, and the plain code only ever travels in the email.
 */
class OrderRecoveryService
{
    public const SESSION_KEY = 'orders.recovery_challenge';

    public const EXPIRES_IN_MINUTES = 10;

    private const MAX_ATTEMPTS = 5;

    private const MAX_REQUESTS_PER_REFERENCE = 3;

    private const MAX_REQUESTS_PER_IP = 10;

    private const REQUEST_WINDOW_SECONDS = 3600;

    public function __construct(
        private readonly Session $session,
        private readonly OrderAccessService $orderAccess,
    ) {}

    /**
     * Mailers that only log or discard messages cannot deliver the code, and the log one
     * would also write it to disk in plain text.
     */
    public function isAvailable(): bool
    {
        return $this->mailerDelivers((string) config('mail.default'));
    }

    public function hasPendingChallenge(): bool
    {
        return is_string($this->session->get(self::SESSION_KEY));
    }

    /**
     * Open a challenge, replacing the previous one of this session.
     *
     * @return int|null Seconds to wait when there have been too many requests.
     */
    public function request(string $reference, ?string $ip): ?int
    {
        $limits = [
            'order-recovery:ip:'.hash('sha256', (string) $ip) => self::MAX_REQUESTS_PER_IP,
            'order-recovery:reference:'.hash('sha256', $reference) => self::MAX_REQUESTS_PER_REFERENCE,
        ];

        foreach ($limits as $key => $maximum) {
            if (RateLimiter::hit($key, self::REQUEST_WINDOW_SECONDS) > $maximum) {
                return max(1, RateLimiter::availableIn($key));
            }
        }

        $this->forgetChallenge();

        $challengeId = Str::random(40);
        $this->store($challengeId, [
            'expires_at' => now()->addMinutes(self::EXPIRES_IN_MINUTES)->getTimestamp(),
            'attempts' => 0,
            'order_id' => null,
            'code_hash' => null,
        ]);
        $this->session->put(self::SESSION_KEY, $challengeId);

        SendOrderRecoveryCode::dispatch($challengeId, $reference);

        return null;
    }

    /**
     * Create and send the code of an open challenge. Only guest orders are recoverable.
     */
    public function sendCode(string $challengeId, string $reference): void
    {
        $order = Order::query()->where('reference', $reference)->whereNull('user_id')->first();

        if ($order === null || blank($order->customer_email)) {
            return;
        }

        $code = str_pad((string) random_int(0, 99_999_999), 8, '0', STR_PAD_LEFT);

        $isOpen = $this->locked($challengeId, function () use ($challengeId, $order, $code): bool {
            $challenge = $this->find($challengeId);

            if ($challenge === null) {
                return false;
            }

            $this->store($challengeId, [
                ...$challenge,
                'order_id' => $order->id,
                'code_hash' => $this->hash($challengeId, $code),
            ]);

            return true;
        });

        if ($isOpen) {
            Mail::to($order->customer_email)->send(new OrderRecoveryCodeMail($code, $order->reference));
        }
    }

    /**
     * Check the code of this session's challenge and open its order, and no other.
     */
    public function verify(string $code): ?Order
    {
        $challengeId = $this->session->get(self::SESSION_KEY);

        if (! is_string($challengeId)) {
            return null;
        }

        $orderId = $this->locked($challengeId, function () use ($challengeId, $code): ?int {
            $challenge = $this->find($challengeId);

            if ($challenge === null || $challenge['attempts'] >= self::MAX_ATTEMPTS) {
                return null;
            }

            if (! hash_equals((string) $challenge['code_hash'], $this->hash($challengeId, $code))) {
                $this->store($challengeId, [...$challenge, 'attempts' => $challenge['attempts'] + 1]);

                return null;
            }

            Cache::forget($this->cacheKey($challengeId));

            return $challenge['order_id'];
        });

        $order = $orderId === null
            ? null
            : Order::query()->whereKey($orderId)->whereNull('user_id')->first();

        if ($order === null) {
            return null;
        }

        $this->session->forget(self::SESSION_KEY);
        $this->session->regenerate();
        $this->orderAccess->grantToSession($order);

        return $order;
    }

    private function forgetChallenge(): void
    {
        $previous = $this->session->pull(self::SESSION_KEY);

        if (is_string($previous)) {
            Cache::forget($this->cacheKey($previous));
        }
    }

    /**
     * Serialize every use of a challenge so attempts are counted and the code is used once.
     */
    private function locked(string $challengeId, callable $callback): mixed
    {
        return Cache::lock($this->cacheKey($challengeId).':lock', 10)->block(5, $callback);
    }

    /**
     * @return array{expires_at: int, attempts: int, order_id: ?int, code_hash: ?string}|null
     */
    private function find(string $challengeId): ?array
    {
        $challenge = Cache::get($this->cacheKey($challengeId));

        return is_array($challenge) && $challenge['expires_at'] > now()->getTimestamp() ? $challenge : null;
    }

    /**
     * @param  array{expires_at: int, attempts: int, order_id: ?int, code_hash: ?string}  $challenge
     */
    private function store(string $challengeId, array $challenge): void
    {
        Cache::put($this->cacheKey($challengeId), $challenge, Carbon::createFromTimestamp($challenge['expires_at']));
    }

    private function cacheKey(string $challengeId): string
    {
        return "order-recovery:challenge:{$challengeId}";
    }

    /**
     * Keyed with APP_KEY: a leaked cache is not enough to try every possible code.
     */
    private function hash(string $challengeId, string $code): string
    {
        return hash_hmac('sha256', "{$challengeId}|{$code}", (string) config('app.key'));
    }

    private function mailerDelivers(string $mailer): bool
    {
        $config = config("mail.mailers.{$mailer}");

        if (! is_array($config)) {
            return false;
        }

        $nested = (array) ($config['mailers'] ?? []);

        return $nested === []
            ? ! in_array($config['transport'] ?? null, [null, 'log', 'array'], true)
            : collect($nested)->every(fn (string $name): bool => $this->mailerDelivers($name));
    }
}
