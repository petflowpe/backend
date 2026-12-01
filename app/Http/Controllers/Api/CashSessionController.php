<?php

namespace App\Http\Controllers\Api;

use App\Helpers\ScopeHelper;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\CashMovement;
use App\Models\CashSession;
use App\Models\Payment;
use App\Models\Vehicle;
use App\Services\AppointmentPaymentStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CashSessionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = CashSession::with(['company', 'branch', 'user', 'vehicle'])
            ->when($request->filled('company_id'), fn ($q) => $q->where('company_id', $request->integer('company_id')))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->integer('branch_id')))
            ->when($request->filled('vehicle_id'), fn ($q) => $q->where('vehicle_id', $request->integer('vehicle_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->get('status')))
            ->orderByDesc('opened_at');

        $perPage = min(max((int) $request->get('per_page', 20), 1), 200);

        return response()->json([
            'success' => true,
            'data' => $query->paginate($perPage),
        ]);
    }

    public function current(Request $request): JsonResponse
    {
        $request->validate([
            'company_id' => 'required|integer|exists:companies,id',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'vehicle_id' => 'nullable|integer|exists:vehicles,id',
        ]);

        $query = CashSession::with(['branch', 'user', 'vehicle'])
            ->where('company_id', $request->integer('company_id'))
            ->where('status', 'OPEN');

        if ($request->filled('branch_id')) {
            $query->where('branch_id', $request->integer('branch_id'));
        }
        if ($request->filled('vehicle_id')) {
            $query->where('vehicle_id', $request->integer('vehicle_id'));
        }

        $session = $query->orderByDesc('opened_at')->first();

        return response()->json([
            'success' => true,
            'data' => $session,
        ]);
    }

    public function daySummary(Request $request): JsonResponse
    {
        $request->validate([
            'company_id' => 'required|integer|exists:companies,id',
            'date' => 'nullable|date_format:Y-m-d',
            'vehicle_id' => 'nullable|integer|exists:vehicles,id',
            'cash_session_id' => 'nullable|integer|exists:cash_sessions,id',
        ]);

        $companyId = $request->integer('company_id');
        $date = $request->input('date', now()->toDateString());
        $vehicleId = $request->filled('vehicle_id') ? $request->integer('vehicle_id') : null;

        $appointmentsQuery = Appointment::query()
            ->where('company_id', $companyId)
            ->where('date', $date)
            ->whereNotIn('status', ['Cancelada']);

        if ($vehicleId) {
            $appointmentsQuery->where('vehicle_id', $vehicleId);
        }

        $appointments = $appointmentsQuery
            ->with('client:id,razon_social,nombre_comercial')
            ->get([
                'id', 'client_id', 'vehicle_id', 'service_name', 'status', 'payment_status',
                'payment_method', 'total', 'time', 'district', 'boleta_id', 'invoice_id',
                'advance_amount', 'advance_paid_at',
            ]);

        $paidByAppointment = Payment::query()
            ->whereIn('appointment_id', $appointments->pluck('id')->filter())
            ->where('status', 'completed')
            ->selectRaw('appointment_id, SUM(amount) as paid_amount')
            ->groupBy('appointment_id')
            ->pluck('paid_amount', 'appointment_id');

        $methodTotals = [
            'efectivo' => 0.0,
            'tarjeta' => 0.0,
            'transferencia' => 0.0,
            'yape_plin' => 0.0,
            'otro' => 0.0,
        ];

        $pending = [];
        $pendingInvoicing = [];
        $issuedToday = [];
        foreach ($appointments as $apt) {
            $clientName = $apt->client?->razon_social
                ?? $apt->client?->nombre_comercial
                ?? null;
            $invoiced = !empty($apt->boleta_id) || !empty($apt->invoice_id);

            $paidAmount = (float) ($paidByAppointment[$apt->id] ?? 0);
            if ($paidAmount <= AppointmentPaymentStatusService::EPSILON
                && $apt->advance_paid_at
                && (float) ($apt->advance_amount ?? 0) > 0
            ) {
                $paidAmount = (float) $apt->advance_amount;
            }
            $remaining = round(max(0, (float) $apt->total - $paidAmount), 2);

            $aptRow = [
                'id' => $apt->id,
                'service_name' => $apt->service_name,
                'client_name' => $clientName,
                'total' => (float) $apt->total,
                'paid_amount' => round($paidAmount, 2),
                'remaining_amount' => $remaining,
                'time' => $apt->time,
                'district' => $apt->district,
                'vehicle_id' => $apt->vehicle_id,
                'status' => $apt->status,
                'payment_status' => $apt->payment_status,
                'invoiced' => $invoiced,
                'boleta_id' => $apt->boleta_id,
                'invoice_id' => $apt->invoice_id,
            ];

            if ($invoiced && $apt->status === 'Completada') {
                $issuedToday[] = $aptRow;
            }

            if ($apt->payment_status === 'Pagado') {
                $bucket = $this->paymentMethodBucket($apt->payment_method);
                $methodTotals[$bucket] += (float) $apt->total;
                if ($apt->status === 'Completada' && !$invoiced) {
                    $pendingInvoicing[] = $aptRow;
                }
            } elseif (in_array($apt->status, ['Completada', 'En Proceso'], true)) {
                // Pendiente o Parcial: pendiente de cobro (saldo)
                if ($paidAmount > AppointmentPaymentStatusService::EPSILON) {
                    $bucket = $this->paymentMethodBucket($apt->payment_method);
                    $methodTotals[$bucket] += $paidAmount;
                }
                $pending[] = $aptRow;
                if ($apt->status === 'Completada' && !$invoiced) {
                    $pendingInvoicing[] = $aptRow;
                }
            }
        }

        $pendingInvoicing = collect($pendingInvoicing)
            ->unique('id')
            ->values()
            ->all();
        $issuedToday = collect($issuedToday)->unique('id')->values()->all();

        $movementsQuery = CashMovement::query()
            ->where('company_id', $companyId)
            ->whereDate('movement_date', $date);

        if ($request->filled('cash_session_id')) {
            $movementsQuery->where('cash_session_id', $request->integer('cash_session_id'));
        }
        if ($vehicleId) {
            $movementsQuery->where('vehicle_id', $vehicleId);
        }

        $movements = $movementsQuery->orderByDesc('movement_date')->get();
        $expensesTotal = (float) $movements->where('type', 'EXPENSE')->sum('amount');

        $byVehicle = $appointments->groupBy('vehicle_id')->map(function ($group, $vid) {
            $paid = $group->where('payment_status', 'Pagado')->sum('total');
            $pendingCount = $group->where('payment_status', '!=', 'Pagado')
                ->whereIn('status', ['Completada', 'En Proceso'])
                ->count();

            return [
                'vehicle_id' => $vid ? (int) $vid : null,
                'appointments' => $group->count(),
                'paid_total' => (float) $paid,
                'pending_count' => $pendingCount,
            ];
        })->values();

        $vehicles = Vehicle::where('company_id', $companyId)
            ->get(['id', 'name', 'placa'])
            ->keyBy('id');

        $byVehicle = $byVehicle->map(function ($row) use ($vehicles) {
            $v = $vehicles->get($row['vehicle_id']);
            $row['vehicle_name'] = $v?->name ?? ($row['vehicle_id'] ? "Móvil #{$row['vehicle_id']}" : 'Sin móvil');
            $row['plate'] = $v?->placa;

            return $row;
        });

        return response()->json([
            'success' => true,
            'data' => [
                'date' => $date,
                'sales' => [
                    'cash' => $methodTotals['efectivo'],
                    'card' => $methodTotals['tarjeta'],
                    'transfer' => $methodTotals['transferencia'],
                    'qr' => $methodTotals['yape_plin'],
                    'other' => $methodTotals['otro'],
                    'total' => array_sum($methodTotals),
                ],
                'pending_collections' => $pending,
                'pending_invoicing' => $pendingInvoicing,
                'issued_today' => $issuedToday,
                'expenses_total' => $expensesTotal,
                'movements' => $movements,
                'by_vehicle' => $byVehicle,
            ],
        ]);
    }

    public function open(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'vehicle_id' => ['nullable', 'integer', 'exists:vehicles,id'],
            'opening_amount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
        ]);

        $companyId = (int) $validated['company_id'];
        $branchId = (int) $validated['branch_id'];
        if (! $request->user()?->canAccessCompany($companyId)) {
            return response()->json(['success' => false, 'message' => 'No tienes acceso a esta empresa.'], 403);
        }
        if (!ScopeHelper::branchBelongsToCompany($branchId, $companyId)) {
            return response()->json(['success' => false, 'message' => 'La sucursal no pertenece a la empresa indicada.'], 422);
        }
        if (!empty($validated['vehicle_id'])) {
            $vehicleOk = \App\Models\Vehicle::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('id', (int) $validated['vehicle_id'])
                ->exists();
            if (! $vehicleOk) {
                return response()->json(['success' => false, 'message' => 'El vehículo no pertenece a la empresa indicada.'], 422);
            }
        }

        $result = DB::transaction(function () use ($companyId, $branchId, $validated) {
            $openQuery = CashSession::where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->where('status', 'OPEN')
                ->when(!empty($validated['vehicle_id']), fn ($q) => $q->where('vehicle_id', $validated['vehicle_id']))
                ->when(empty($validated['vehicle_id']), fn ($q) => $q->whereNull('vehicle_id'))
                ->lockForUpdate();

            $openSessions = $openQuery->get();
            $today = now()->toDateString();
            $hasActiveToday = false;

            foreach ($openSessions as $existing) {
                if ($existing->opened_at && $existing->opened_at->toDateString() < $today) {
                    $existing->update([
                        'status' => 'CLOSED',
                        'closed_at' => now(),
                        'closing_amount' => $existing->opening_amount,
                        'expected_cash' => $existing->opening_amount,
                        'difference' => 0,
                        'notes' => trim(($existing->notes ? $existing->notes.' | ' : '').'Auto-cerrada por sesión obsoleta'),
                    ]);
                } else {
                    $hasActiveToday = true;
                }
            }

            if ($hasActiveToday) {
                return null;
            }

            return CashSession::create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'vehicle_id' => $validated['vehicle_id'] ?? null,
                'user_id' => Auth::id(),
                'opening_amount' => $validated['opening_amount'] ?? 0,
                'opened_at' => now(),
                'status' => 'OPEN',
                'notes' => $validated['notes'] ?? null,
            ]);
        });

        if (! $result) {
            return response()->json([
                'success' => false,
                'message' => 'Ya existe una sesión de caja abierta para este turno.',
            ], 409);
        }

        return response()->json([
            'success' => true,
            'data' => $result->load(['company', 'branch', 'user', 'vehicle']),
        ], 201);
    }

    public function close(Request $request, CashSession $cashSession): JsonResponse
    {
        if (! $request->user()?->canAccessCompany((int) $cashSession->company_id)) {
            return response()->json(['success' => false, 'message' => 'No tienes acceso a esta sesión de caja.'], 403);
        }

        $validated = $request->validate([
            'closing_amount' => ['required', 'numeric'],
            'expected_cash' => ['nullable', 'numeric'],
            'notes' => ['nullable', 'string'],
        ]);

        if ($cashSession->status === 'CLOSED') {
            return response()->json([
                'success' => true,
                'data' => $cashSession->load(['company', 'branch', 'user', 'vehicle']),
                'message' => 'La sesión ya estaba cerrada.',
            ]);
        }

        $closingAmount = (float) $validated['closing_amount'];
        $notes = $validated['notes'] ?? $cashSession->notes;
        $closedAt = now();

        $session = DB::transaction(function () use ($cashSession, $closingAmount, $notes, $closedAt) {
            /** @var CashSession $locked */
            $locked = CashSession::query()
                ->whereKey($cashSession->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === 'CLOSED') {
                return $locked;
            }

            // Recalcular saldo esperado autoritativamente en servidor desde apertura + movimientos en efectivo
            $cashIn = (float) CashMovement::query()
                ->where('cash_session_id', $locked->id)
                ->where('type', 'INCOME')
                ->where(function ($q) {
                    $q->whereNull('payment_method')
                        ->orWhereRaw('LOWER(payment_method) IN (?, ?)', ['efectivo', 'cash']);
                })
                ->sum('amount');

            $cashOut = (float) CashMovement::query()
                ->where('cash_session_id', $locked->id)
                ->where('type', 'EXPENSE')
                ->where(function ($q) {
                    $q->whereNull('payment_method')
                        ->orWhereRaw('LOWER(payment_method) IN (?, ?)', ['efectivo', 'cash']);
                })
                ->sum('amount');

            $expected = round((float) $locked->opening_amount + $cashIn - $cashOut, 2);

            $locked->update([
                'closing_amount' => $closingAmount,
                'expected_cash' => $expected,
                'difference' => round($closingAmount - $expected, 2),
                'closed_at' => $closedAt,
                'status' => 'CLOSED',
                'notes' => $notes,
            ]);

            // Cierra zombies OPEN del mismo turno (misma empresa/sucursal/móvil).
            // Evita que al cerrar una quede otra abierta y la UI “no cierre”.
            $zombieQuery = CashSession::query()
                ->where('company_id', $locked->company_id)
                ->where('branch_id', $locked->branch_id)
                ->where('status', 'OPEN')
                ->where('id', '!=', $locked->id);

            if ($locked->vehicle_id) {
                $zombieQuery->where('vehicle_id', $locked->vehicle_id);
            } else {
                $zombieQuery->whereNull('vehicle_id');
            }

            $zombieQuery->update([
                'closing_amount' => $closingAmount,
                'expected_cash' => $expected,
                'difference' => $closingAmount - $expected,
                'closed_at' => $closedAt,
                'status' => 'CLOSED',
                'notes' => trim(($notes ? $notes.' | ' : '').'Cerrada junto a sesión #'.$locked->id),
                'updated_at' => $closedAt,
            ]);

            return $locked->fresh();
        });

        return response()->json([
            'success' => true,
            'data' => $session->load(['company', 'branch', 'user', 'vehicle']),
        ]);
    }

    private function paymentMethodBucket(?string $method): string
    {
        $m = strtolower($method ?? 'efectivo');

        return match (true) {
            str_contains($m, 'tarjeta'), str_contains($m, 'card') => 'tarjeta',
            str_contains($m, 'transfer') => 'transferencia',
            str_contains($m, 'yape'), str_contains($m, 'plin') => 'yape_plin',
            str_contains($m, 'efectivo'), str_contains($m, 'cash') => 'efectivo',
            default => 'otro',
        };
    }
}
