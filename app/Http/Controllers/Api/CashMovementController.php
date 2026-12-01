<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CashMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CashMovementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = CashMovement::with(['company', 'branch', 'user', 'cashSession'])
            ->when($request->filled('company_id'), fn($q) => $q->where('company_id', $request->integer('company_id')))
            ->when($request->filled('branch_id'), fn($q) => $q->where('branch_id', $request->integer('branch_id')))
            ->when($request->filled('cash_session_id'), fn($q) => $q->where('cash_session_id', $request->integer('cash_session_id')))
            ->when($request->filled('vehicle_id'), fn($q) => $q->where('vehicle_id', $request->integer('vehicle_id')))
            ->when($request->filled('type'), fn($q) => $q->where('type', $request->get('type')))
            ->when($request->filled('date_from') && $request->filled('date_to'), function ($q) use ($request) {
                $q->whereBetween('movement_date', [$request->get('date_from'), $request->get('date_to')]);
            })
            ->orderByDesc('movement_date');

        $perPage = min(max((int) $request->get('per_page', 20), 1), 200);

        return response()->json([
            'success' => true,
            'data' => $query->paginate($perPage),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'cash_session_id' => ['nullable', 'integer', 'exists:cash_sessions,id'],
            'vehicle_id' => ['nullable', 'integer', 'exists:vehicles,id'],
            'appointment_id' => ['nullable', 'integer', 'exists:appointments,id'],
            'type' => ['required', 'string', 'in:INCOME,EXPENSE'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'description' => ['required', 'string'],
            'payment_method' => ['nullable', 'string'],
            'reference' => ['nullable', 'string'],
            'movement_date' => ['nullable', 'date'],
            'metadata' => ['nullable', 'array'],
        ]);

        $companyId = (int) $validated['company_id'];
        if (! $request->user()?->canAccessCompany($companyId)) {
            return response()->json(['success' => false, 'message' => 'No tienes acceso a esta empresa.'], 403);
        }

        if (!empty($validated['cash_session_id'])) {
            $session = \App\Models\CashSession::withoutGlobalScopes()->find($validated['cash_session_id']);
            if (! $session || (int) $session->company_id !== $companyId) {
                return response()->json(['success' => false, 'message' => 'La sesión de caja no pertenece a esta empresa.'], 403);
            }
            if ($session->status !== 'OPEN') {
                return response()->json(['success' => false, 'message' => 'No se pueden registrar movimientos en una sesión de caja cerrada.'], 422);
            }
        }

        $movement = \Illuminate\Support\Facades\DB::transaction(function () use ($validated, $companyId) {
            if (!empty($validated['cash_session_id'])) {
                $lockedSession = \App\Models\CashSession::withoutGlobalScopes()
                    ->whereKey($validated['cash_session_id'])
                    ->lockForUpdate()
                    ->first();
                if (! $lockedSession || $lockedSession->status !== 'OPEN') {
                    abort(422, 'La sesión de caja indicada ya fue cerrada.');
                }
            }

            return CashMovement::create([
                'company_id' => $companyId,
                'branch_id' => $validated['branch_id'] ?? null,
                'vehicle_id' => $validated['vehicle_id'] ?? null,
                'appointment_id' => $validated['appointment_id'] ?? null,
                'user_id' => Auth::id(),
                'cash_session_id' => $validated['cash_session_id'] ?? null,
                'type' => $validated['type'],
                'amount' => $validated['amount'],
                'description' => $validated['description'],
                'payment_method' => $validated['payment_method'] ?? 'Efectivo',
                'reference' => $validated['reference'] ?? null,
                'movement_date' => $validated['movement_date'] ?? now(),
                'metadata' => $validated['metadata'] ?? null,
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Movimiento de caja registrado',
            'data' => $movement->load(['company', 'branch', 'user']),
        ], 201);
    }

    public function show(Request $request, CashMovement $cashMovement): JsonResponse
    {
        if (! $request->user()?->canAccessCompany((int) $cashMovement->company_id)) {
            return response()->json(['success' => false, 'message' => 'No tienes acceso a este movimiento.'], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $cashMovement->load(['company', 'branch', 'user', 'cashSession']),
        ]);
    }

    public function destroy(Request $request, CashMovement $cashMovement): JsonResponse
    {
        if (! $request->user()?->canAccessCompany((int) $cashMovement->company_id)) {
            return response()->json(['success' => false, 'message' => 'No tienes acceso a este movimiento.'], 403);
        }

        if ($cashMovement->cash_session_id) {
            $session = \App\Models\CashSession::withoutGlobalScopes()->find($cashMovement->cash_session_id);
            if ($session && $session->status === 'CLOSED') {
                return response()->json([
                    'success' => false,
                    'message' => 'No se puede eliminar un movimiento perteneciente a una sesión de caja ya cerrada.',
                ], 422);
            }
        }

        $cashMovement->delete();

        return response()->json([
            'success' => true,
            'message' => 'Movimiento de caja eliminado',
        ]);
    }
}
