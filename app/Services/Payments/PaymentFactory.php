<?php

namespace App\Services\Payments;

use App\Contracts\PaymentGatewayInterface;
use App\Exceptions\DatafastOperationException;
use App\Exceptions\PaymentOperationException;
use App\Payments\DatafastGateway;
use App\Payments\DeunaGateway;
use App\Payments\ManualPaymentAdapter;

class PaymentFactory
{
    /**
     * Supported gateway identifiers.
     */
    public const SUPPORTED_GATEWAYS = ['manual', 'deuna', 'datafast'];

    /**
     * Resolve and return the correct payment adapter for the given gateway identifier.
     *
     * @throws PaymentOperationException when gateway is not supported
     */
    public function make(string $gateway): PaymentGatewayInterface
    {
        return match ($gateway) {
            'manual', 'transfer' => new ManualPaymentAdapter,
            'deuna' => $this->buildDeunaGateway(),
            'datafast' => $this->buildDatafastGateway(),
            default => throw PaymentOperationException::unsupportedGateway($gateway),
        };
    }

    /**
     * Resolve the adapter that handles provider notifications. The manual Deuna QR flow
     * never receives them, so it is not affected by the API integration being disabled.
     *
     * @throws PaymentOperationException when the gateway is unsupported or disabled
     */
    public function makeForWebhook(string $gateway): PaymentGatewayInterface
    {
        if ($gateway === 'deuna' && ! (bool) config('payment.deuna.enabled', false)) {
            throw PaymentOperationException::webhooksDisabled();
        }

        return $this->make($gateway);
    }

    private function buildDeunaGateway(): DeunaGateway
    {
        /** @var array<string, mixed> $config */
        $config = config('payment.deuna', []);

        return new DeunaGateway(
            baseUrl: (string) ($config['base_url'] ?? ''),
            merchantId: (string) ($config['merchant_id'] ?? ''),
            apiKey: (string) ($config['api_key'] ?? ''),
            webhookSecret: (string) ($config['webhook_secret'] ?? ''),
            timeoutSeconds: (int) ($config['timeout'] ?? 30),
        );
    }

    private function buildDatafastGateway(): DatafastGateway
    {
        /** @var array<string, mixed> $config */
        $config = config('payment.datafast', []);

        if (! (bool) ($config['enabled'] ?? false)) {
            throw DatafastOperationException::disabled();
        }

        return new DatafastGateway(
            requestBuilder: new DatafastRequestBuilder($config),
            resourcePathValidator: new DatafastResourcePathValidator,
        );
    }
}
