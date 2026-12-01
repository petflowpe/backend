<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Boleta;
use App\Models\Branch;
use App\Models\Client;
use App\Models\Invoice;
use Exception;

class AppointmentBillingService
{
    public function __construct(
        private DocumentService $documentService,
        private AppointmentPaymentStatusService $paymentStatusService,
        private AppointmentStockService $stockService,
    ) {
    }

    public function preview(Appointment $appointment): array
    {
        $appointment->load(['client', 'pet', 'items.product', 'branch', 'vehicle']);

        $tipo = $this->resolveDocumentType($appointment->client);
        $payload = $this->buildDocumentPayload($appointment, $tipo);
        $cobroStatus = $this->paymentStatusService->resolveStatus($appointment);

        return [
            'appointment_id' => $appointment->id,
            'tipo_documento' => $tipo,
            'tipo_nombre' => $tipo === '01' ? 'Factura' : 'Boleta',
            'serie' => $payload['serie'],
            'client' => $payload['client'],
            'detalles' => $payload['detalles'],
            'total' => (float) $appointment->total,
            'already_issued' => $appointment->boleta_id || $appointment->invoice_id,
            'numero_existente' => $this->existingDocumentNumber($appointment),
            'payment_status' => $cobroStatus,
            'suggested_forma_pago' => $payload['forma_pago_tipo'] ?? 'Contado',
            'supports_credito' => $tipo === '01',
            'default_credit_days' => 30,
        ];
    }

    public function issue(Appointment $appointment, array $options = []): array
    {
        $sendSunat = (bool) ($options['send_to_sunat'] ?? false);

        // Fase 1 (Atómica con lockForUpdate): valida, crea CPE, enlaza cita y descuenta stock sin carrera.
        $issued = \Illuminate\Support\Facades\DB::transaction(function () use ($appointment, $options) {
            /** @var Appointment $locked */
            $locked = Appointment::query()
                ->whereKey($appointment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->boleta_id || $locked->invoice_id) {
                throw new Exception('La cita ya tiene un comprobante emitido');
            }

            if (!in_array($locked->status, ['Completada', 'En Proceso', 'Confirmada'], true)) {
                throw new Exception('Solo se puede facturar citas confirmadas, en proceso o completadas');
            }

            $locked->load(['client', 'pet', 'items.product', 'branch']);

            $tipo = $options['tipo'] ?? 'auto';
            if ($tipo === 'auto') {
                $tipo = $this->resolveDocumentType($locked->client);
            }
            if (!in_array($tipo, ['01', '03'], true)) {
                throw new Exception('Tipo de comprobante no válido');
            }

            // Validar stock antes de emitir; el descuento kardex ocurre dentro de la misma transacción.
            $this->stockService->assertStockAvailable($locked);

            $payload = $this->buildDocumentPayload($locked, $tipo, $options['serie'] ?? null, $options);
            // El stock de citas (insumos + ítems PRODUCTO) lo descuenta deductOnInvoice.
            $payload['skip_stock'] = true;

            if ($tipo === '01') {
                $payload['tipo_operacion'] = '0101';
                $payload['forma_pago_tipo'] = $payload['forma_pago_tipo'] ?? 'Contado';
                $invoice = $this->documentService->createInvoice($payload);
                $invoice->update(['appointment_id' => $locked->id]);

                // Emitir CPE no implica cobro: no forzar Pagado (crédito / parcial permitido).
                $locked->update([
                    'invoice_id' => $invoice->id,
                ]);
                $this->stockService->deductOnInvoice($locked->fresh(['items']));
                $this->paymentStatusService->sync($locked->fresh());

                return [
                    'tipo_documento' => '01',
                    'document' => $invoice,
                ];
            }

            // Boleta: SUNAT no usa forma_pago Contado/Credito; se emite al contado operativo.
            $boleta = $this->documentService->createBoleta($payload);
            $boleta->update(['appointment_id' => $locked->id]);

            $locked->update([
                'boleta_id' => $boleta->id,
            ]);
            $this->stockService->deductOnInvoice($locked->fresh(['items']));
            $this->paymentStatusService->sync($locked->fresh());

            return [
                'tipo_documento' => '03',
                'document' => $boleta,
            ];
        });

        // Fase 2 (Red externa SUNAT fuera de la transacción de BD para evitar locks prolongados)
        $doc = $issued['document'];
        if ($sendSunat) {
            $this->documentService->sendToSunat($doc, $issued['tipo_documento'] === '01' ? 'invoice' : 'boleta');
            $doc->refresh();
        }

        if ($issued['tipo_documento'] === '01') {
            return [
                'tipo_documento' => '01',
                'document' => $doc->load(['client', 'branch']),
                'numero_completo' => $doc->numero_completo,
                'forma_pago_tipo' => $doc->forma_pago_tipo,
                'fecha_vencimiento' => optional($doc->fecha_vencimiento)->toDateString(),
            ];
        }

        return [
            'tipo_documento' => '03',
            'document' => $doc->load(['client', 'branch']),
            'numero_completo' => $doc->numero_completo,
            'forma_pago_tipo' => 'Contado',
        ];
    }

    private function resolveDocumentType(?Client $client): string
    {
        if (!$client) {
            return '03';
        }

        $tipo = (string) ($client->tipo_documento ?? '1');
        $numero = preg_replace('/\D/', '', (string) $client->numero_documento);

        if ($tipo === '6' || strlen($numero) === 11) {
            return '01';
        }

        return '03';
    }

    private function buildDocumentPayload(
        Appointment $appointment,
        string $tipo,
        ?string $serieOverride = null,
        array $options = []
    ): array {
        $client = $appointment->client;
        if (!$client) {
            throw new Exception('La cita no tiene cliente asociado');
        }

        $branchId = $appointment->branch_id
            ?? Branch::where('company_id', $appointment->company_id)->where('activo', true)->value('id');

        if (!$branchId) {
            throw new Exception('No hay sucursal configurada para emitir el comprobante');
        }

        $company = $appointment->company ?? $client->company;
        $invoiceConfig = $company ? $company->getInvoiceConfig() : [];
        $series = $invoiceConfig['series'] ?? [];

        $serie = $serieOverride
            ?: ($tipo === '01'
                ? ($series['factura'] ?? 'F001')
                : ($series['boleta'] ?? 'B001'));

        $petLabel = $appointment->pet?->name ? " — Mascota: {$appointment->pet->name}" : '';
        $detalles = $this->buildDetalles($appointment, $petLabel);

        $fechaEmision = ($appointment->date ?? now())->format('Y-m-d');
        $total = (float) ($appointment->total ?: $appointment->price ?: 0);

        // Contado solo si el cobro está al 100%; si no, crédito (facturar sin cobrar / parcial).
        $cobroStatus = $this->paymentStatusService->resolveStatus($appointment);
        $paymentMethod = strtolower((string) ($appointment->payment_method ?? ''));
        $suggested = ($cobroStatus === 'Pagado' && !str_contains($paymentMethod, 'credito'))
            ? 'Contado'
            : 'Credito';

        // Boleta: siempre Contado a nivel operativo (no hay forma_pago SUNAT Contado/Credito).
        if ($tipo !== '01') {
            $formaPago = 'Contado';
            $fechaVencimiento = null;
            $cuotas = null;
        } else {
            $formaPago = $this->normalizeFormaPago($options['forma_pago_tipo'] ?? $suggested);
            [$fechaVencimiento, $cuotas] = $this->resolveCreditTerms(
                $formaPago,
                $fechaEmision,
                $total,
                $options
            );
        }

        return [
            'company_id' => $appointment->company_id,
            'branch_id' => $branchId,
            'serie' => strtoupper($serie),
            'fecha_emision' => $fechaEmision,
            'fecha_vencimiento' => $fechaVencimiento,
            'moneda' => 'PEN',
            'metodo_envio' => 'individual',
            'forma_pago_tipo' => $formaPago,
            'forma_pago_cuotas' => $cuotas,
            'client' => [
                'tipo_documento' => $this->normalizeTipoDoc($client),
                'numero_documento' => $client->numero_documento,
                'razon_social' => $client->razon_social ?: $client->nombre_comercial ?: 'Cliente',
                'nombre_comercial' => $client->nombre_comercial,
                'direccion' => $client->direccion ?: $appointment->address,
                'ubigeo' => $client->ubigeo,
                'distrito' => $client->distrito ?: $appointment->district,
                'provincia' => $client->provincia ?: $appointment->province,
                'departamento' => $client->departamento ?: $appointment->department,
                'telefono' => $client->telefono,
                'email' => $client->email,
            ],
            'detalles' => $detalles,
            'datos_adicionales' => [
                'appointment_id' => $appointment->id,
                'tracking_code' => $appointment->tracking_code,
                'vehicle_id' => $appointment->vehicle_id,
                'forma_pago_tipo' => $formaPago,
                'credit_days' => $formaPago === 'Credito'
                    ? (int) ($options['credit_days'] ?? 30)
                    : null,
            ],
            'usuario_creacion' => 'appointment:' . $appointment->id,
        ];
    }

    private function normalizeFormaPago(?string $value): string
    {
        $v = strtolower(trim((string) $value));
        if (in_array($v, ['credito', 'crédito', 'credit'], true)) {
            return 'Credito';
        }

        return 'Contado';
    }

    /**
     * @return array{0: ?string, 1: ?array}
     */
    private function resolveCreditTerms(string $formaPago, string $fechaEmision, float $total, array $options): array
    {
        if ($formaPago !== 'Credito') {
            return [null, null];
        }

        $cuotasRaw = $options['forma_pago_cuotas'] ?? null;
        if (is_array($cuotasRaw) && count($cuotasRaw) > 0) {
            $cuotas = [];
            $maxDate = null;
            foreach ($cuotasRaw as $c) {
                $fecha = $c['fecha_pago'] ?? null;
                $monto = (float) ($c['monto'] ?? 0);
                if (! $fecha || $monto <= 0) {
                    continue;
                }
                $cuotas[] = [
                    'moneda' => $c['moneda'] ?? 'PEN',
                    'monto' => round($monto, 2),
                    'fecha_pago' => $fecha,
                ];
                if (! $maxDate || $fecha > $maxDate) {
                    $maxDate = $fecha;
                }
            }
            if ($cuotas === []) {
                throw new Exception('Indique al menos una cuota válida (monto y fecha)');
            }

            return [$maxDate, $cuotas];
        }

        $days = max(1, min(365, (int) ($options['credit_days'] ?? 30)));
        $due = \Illuminate\Support\Carbon::parse($fechaEmision)->addDays($days)->toDateString();

        // Una sola cuota por defecto: compatible con Tesorería y SUNAT Credito.
        $cuotas = [[
            'moneda' => 'PEN',
            'monto' => round(max(0, $total), 2),
            'fecha_pago' => $due,
        ]];

        return [$due, $cuotas];
    }

    private function buildDetalles(Appointment $appointment, string $petSuffix): array
    {
        $lines = [];

        if ($appointment->items->isNotEmpty()) {
            foreach ($appointment->items as $item) {
                $subtotal = (float) ($item->subtotal ?? ($item->price * $item->quantity));
                $lines[] = $this->taxLine(
                    'SRV' . $item->id,
                    ($item->name ?: 'Servicio') . $petSuffix,
                    $subtotal,
                    (float) max(1, $item->quantity),
                    $item->product_id
                );
            }

            return $lines;
        }

        $total = (float) ($appointment->total ?: $appointment->price);
        $desc = ($appointment->service_name ?: $appointment->service_type ?: 'Servicio veterinario móvil') . $petSuffix;

        return [$this->taxLine('CITA' . $appointment->id, $desc, $total, 1.0, $appointment->service_id)];
    }

    private function taxLine(string $codigo, string $descripcion, float $totalConIgv, float $cantidad, $productId = null): array
    {
        $cantidad = max(0.01, $cantidad);
        $valorUnit = round(($totalConIgv / 1.18) / $cantidad, 2);

        return [
            'codigo' => substr($codigo, 0, 30),
            'descripcion' => substr($descripcion, 0, 255),
            'unidad' => 'NIU',
            'cantidad' => $cantidad,
            'mto_valor_unitario' => $valorUnit,
            'porcentaje_igv' => 18,
            'tip_afe_igv' => '10',
            'product_id' => $productId,
        ];
    }

    private function normalizeTipoDoc(Client $client): string
    {
        $tipo = (string) ($client->tipo_documento ?? '1');
        if (in_array($tipo, ['1', '6'], true)) {
            return $tipo;
        }
        $numero = preg_replace('/\D/', '', (string) $client->numero_documento);

        return strlen($numero) === 11 ? '6' : '1';
    }

    private function existingDocumentNumber(Appointment $appointment): ?string
    {
        if ($appointment->boleta_id) {
            return Boleta::find($appointment->boleta_id)?->numero_completo;
        }
        if ($appointment->invoice_id) {
            return Invoice::find($appointment->invoice_id)?->numero_completo;
        }

        return null;
    }
}
