<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\Payment\MercadoPagoService;
use App\Services\Payment\NiubizService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class PaymentWebhookController extends Controller
{
    public function mercadoPago(Request $request, MercadoPagoService $service): JsonResponse
    {
        $companyId = (int) $request->query('company_id', $request->input('company_id', 0));
        if ($companyId <= 0) {
            $externalRef = trim((string) ($request->input('external_reference') ?? ''));
            if ($externalRef !== '') {
                $payment = Payment::withoutGlobalScopes()
                    ->where('gateway', 'mercado_pago')
                    ->where('reference', $externalRef)
                    ->first();
                $companyId = (int) ($payment?->company_id ?? 0);
            }
        }

        if ($companyId <= 0) {
            return response()->json(['success' => false, 'message' => 'Empresa no resuelta'], 400);
        }

        // Verificar firma HMAC x-signature de Mercado Pago
        if (!$service->verifyWebhookSignature($companyId, $request)) {
            Log::warning('Webhook MercadoPago rechazado por firma inválida', [
                'company_id' => $companyId,
                'ip' => $request->ip(),
            ]);

            return response()->json(['success' => false, 'message' => 'Firma inválida'], 401);
        }

        $payment = $service->handleWebhook($companyId, $request->all());

        return response()->json(['success' => true, 'payment_id' => $payment?->id]);
    }

    public function niubiz(Request $request, NiubizService $service): JsonResponse
    {
        $purchaseNumber = trim((string) (
            $request->input('purchaseNumber')
            ?? $request->input('purchase_number')
            ?? $request->input('transactionId')
            ?? ''
        ));

        if ($purchaseNumber === '' || strlen($purchaseNumber) > 100) {
            return response()->json(['success' => false, 'message' => 'purchaseNumber inválido'], 400);
        }

        // Igualdad exacta sobre external_id (sin LIKE para evitar coincidencias parciales o cross-tenant)
        $payment = Payment::withoutGlobalScopes()
            ->where('gateway', 'niubiz')
            ->where('external_id', $purchaseNumber)
            ->first();

        if (!$payment) {
            return response()->json(['success' => false, 'message' => 'Pago no encontrado'], 404);
        }

        // Verificación obligatoria de autenticidad del webhook (secreto HMAC/compartido)
        if (!$service->verifyWebhookRequest((int) $payment->company_id, $request)) {
            Log::warning('Webhook Niubiz rechazado por autenticación inválida', [
                'company_id' => $payment->company_id,
                'payment_id' => $payment->id,
                'ip' => $request->ip(),
            ]);

            return response()->json(['success' => false, 'message' => 'Firma o secreto de webhook inválido'], 401);
        }

        $updated = $service->markCompletedFromWebhook($payment, $request->all());

        return response()->json(['success' => true, 'payment_id' => $updated->id, 'status' => $updated->status]);
    }
}
