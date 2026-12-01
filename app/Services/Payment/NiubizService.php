<?php

namespace App\Services\Payment;

use App\Models\Payment;
use App\Services\PaymentGatewaySettingsService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class NiubizService
{
    public function __construct(
        protected PaymentGatewaySettingsService $settings
    ) {}

    protected function baseUrl(string $environment): string
    {
        return $environment === 'production'
            ? 'https://apiprod.vnforapps.com'
            : 'https://apisandbox.vnforappstest.com';
    }

    public function isConfigured(int $companyId): bool
    {
        $cfg = $this->settings->credentials($companyId, 'niubiz');

        return !empty($cfg['enabled'])
            && !empty($cfg['merchant_id'])
            && !empty($cfg['user'])
            && !empty($cfg['password']);
    }

    public function testConnection(int $companyId): array
    {
        try {
            $token = $this->securityToken($companyId);

            return $token
                ? ['ok' => true, 'message' => 'Conexión exitosa con Niubiz']
                : ['ok' => false, 'message' => 'No se obtuvo token de seguridad'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    protected function securityToken(int $companyId): ?string
    {
        $cfg = $this->settings->credentials($companyId, 'niubiz');
        $user = $cfg['user'] ?? '';
        $password = $cfg['password'] ?? '';
        if ($user === '' || $password === '') {
            throw new \RuntimeException('Credenciales Niubiz incompletas');
        }

        $base = $this->baseUrl($cfg['environment'] ?? 'sandbox');
        $response = Http::withHeaders([
            'Authorization' => 'Basic ' . base64_encode($user . ':' . $password),
        ])->post($base . '/api.security/v1/security');

        if (!$response->successful()) {
            throw new \RuntimeException('Error de autenticación Niubiz');
        }

        return trim((string) $response->body(), '"');
    }

    /**
     * @return array{checkout_url: string, session_key: string, purchase_number: string}
     */
    public function createSession(Payment $payment, string $email = 'cliente@smartpet.pe'): array
    {
        $cfg = $this->settings->credentials($payment->company_id, 'niubiz');
        $merchantId = $cfg['merchant_id'] ?? '';
        if ($merchantId === '') {
            throw new \RuntimeException('Merchant ID de Niubiz no configurado');
        }

        $token = $this->securityToken($payment->company_id);
        $base = $this->baseUrl($cfg['environment'] ?? 'sandbox');
        $purchaseNumber = (string) ($payment->id . time());
        $amount = number_format((float) $payment->amount, 2, '.', '');

        $response = Http::withToken($token)
            ->acceptJson()
            ->post($base . '/api.ecommerce/v2/ecommerce/token/session/' . $merchantId, [
                'channel' => 'web',
                'amount' => (float) $amount,
                'antifraud' => [
                    'clientIp' => request()->ip() ?? '127.0.0.1',
                    'merchantDefineData' => [
                        'MDD4' => $email,
                        'MDD21' => '0',
                        'MDD32' => (string) $payment->id,
                        'MDD75' => 'Registrado',
                        'MDD77' => '1',
                    ],
                ],
                'dataMap' => [
                    'cardholderCity' => 'Lima',
                    'cardholderCountry' => 'PE',
                    'cardholderAddress' => 'Lima',
                    'cardholderPostalCode' => '15001',
                    'cardholderState' => 'LIM',
                    'cardholderPhoneNumber' => '999999999',
                    'email' => $email,
                ],
            ]);

        if (!$response->successful()) {
            throw new \RuntimeException(
                $response->json('errorMessage') ?? 'Error al crear sesión Niubiz'
            );
        }

        $data = $response->json();
        $sessionKey = $data['sessionKey'] ?? $data['sessionkey'] ?? '';
        if ($sessionKey === '') {
            throw new \RuntimeException('Niubiz no devolvió sessionKey');
        }

        $externalRef = 'SPT-NV-' . $payment->id . '-' . Str::lower(Str::random(4));
        $payment->update([
            'reference' => $externalRef,
            'external_id' => $purchaseNumber,
            'metadata' => array_merge($payment->metadata ?? [], [
                'session_key' => $sessionKey,
                'purchase_number' => $purchaseNumber,
            ]),
        ]);

        $checkoutUrl = $base . '/api.ecommerce/v2/ecommerce/token/checkout/' . $merchantId . '/' . $sessionKey;

        return [
            'checkout_url' => $checkoutUrl,
            'session_key' => $sessionKey,
            'purchase_number' => $purchaseNumber,
        ];
    }

    public function verifyWebhookRequest(int $companyId, \Illuminate\Http\Request $request): bool
    {
        $cfg = $this->settings->credentials($companyId, 'niubiz');
        $secret = trim((string) ($cfg['webhook_secret'] ?? env('NIUBIZ_WEBHOOK_SECRET', '')));

        if ($secret === '') {
            // Nunca aceptar webhooks Niubiz sin secreto configurado
            return false;
        }

        // Soportar firma HMAC-SHA256 en X-Niubiz-Signature o secreto compartido en X-Webhook-Secret
        $signatureHeader = trim((string) $request->header('X-Niubiz-Signature', ''));
        if ($signatureHeader !== '') {
            $expectedHmac = hash_hmac('sha256', (string) $request->getContent(), $secret);
            if (hash_equals($expectedHmac, $signatureHeader)) {
                return true;
            }
        }

        $tokenHeader = trim((string) $request->header('X-Webhook-Secret', ''));
        if ($tokenHeader !== '' && hash_equals($secret, $tokenHeader)) {
            return true;
        }

        return false;
    }

    public function markCompletedFromWebhook(Payment $payment, array $payload): Payment
    {
        // Si llega transactionToken de Niubiz, autorizar/verificar autoritativamente contra el API de Niubiz
        $verifiedPayload = $payload;
        $transactionToken = trim((string) ($payload['transactionToken'] ?? $payload['transaction_token'] ?? ''));

        if ($transactionToken !== '' && $this->isConfigured((int) $payment->company_id)) {
            $cfg = $this->settings->credentials((int) $payment->company_id, 'niubiz');
            $merchantId = (string) ($cfg['merchant_id'] ?? '');
            $base = $this->baseUrl($cfg['environment'] ?? 'sandbox');
            $secToken = $this->securityToken((int) $payment->company_id);

            $authResp = Http::withHeaders([
                'Authorization' => $secToken,
                'Content-Type' => 'application/json',
            ])->timeout(15)->post($base . '/api.authorization/v3/authorization/ecommerce/' . $merchantId, [
                'channel' => 'web',
                'captureType' => 'manual',
                'countable' => true,
                'order' => [
                    'tokenId' => $transactionToken,
                    'purchaseNumber' => (string) $payment->external_id,
                    'amount' => round((float) $payment->amount, 2),
                    'currency' => $payment->currency === 'USD' ? 'USD' : 'PEN',
                ],
            ]);

            if ($authResp->successful()) {
                $verifiedPayload = $authResp->json() ?? [];
                $actionCode = (string) ($verifiedPayload['dataMap']['ACTION_CODE'] ?? $verifiedPayload['order']['actionCode'] ?? '');
                $verifiedPayload['status'] = $actionCode === '000' ? 'AUTHORIZED' : 'REJECTED';
            } else {
                $verifiedPayload['status'] = 'REJECTED';
            }
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($payment, $verifiedPayload) {
            $locked = Payment::withoutGlobalScopes()->lockForUpdate()->findOrFail($payment->id);
            $wasCompleted = $locked->status === 'completed';

            $status = match (strtoupper((string) ($verifiedPayload['status'] ?? $verifiedPayload['ACTION'] ?? ''))) {
                'AUTHORIZED', 'APPROVED', 'CONFIRM' => 'completed',
                'REJECTED', 'DENIED' => 'failed',
                default => $locked->status === 'completed' ? 'completed' : 'pending',
            };

            $locked->update([
                'status' => $status,
                'paid_at' => $status === 'completed' ? ($locked->paid_at ?? now()) : $locked->paid_at,
                'metadata' => array_merge($locked->metadata ?? [], ['niubiz_webhook' => $verifiedPayload]),
            ]);

            if ($status === 'completed' && !$wasCompleted) {
                app(\App\Services\PaymentLedgerSyncService::class)->onPaymentCompleted($locked->fresh());
            }

            return $locked->fresh();
        });
    }
}
