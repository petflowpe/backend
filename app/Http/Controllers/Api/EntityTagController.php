<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Client;
use App\Models\Company;
use App\Models\EntityTag;
use App\Models\EntityTagAssignment;
use App\Models\EntityTagLog;
use App\Models\Pet;
use App\Models\VaccineRecord;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EntityTagController extends Controller
{
    private function resolveCompanyId(Request $request): int
    {
        $user = Auth::user();
        $scoped = $request->attributes->get('scope_company_id');
        if ($scoped !== null && (int) $scoped > 0) {
            return (int) $scoped;
        }

        if ($user && method_exists($user, 'hasRole') && $user->hasRole('super_admin')) {
            $reqCid = $request->integer('company_id');
            if ($reqCid > 0) {
                return $reqCid;
            }
        }

        $cid = $user?->company_id ? (int) $user->company_id : 0;
        if ($cid <= 0) {
            abort(403, 'Usuario sin empresa asignada.');
        }

        return $cid;
    }

    private function assertEntityBelongsToCompany(string $entityType, int $entityId, int $companyId): void
    {
        $exists = match ($entityType) {
            'client' => Client::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $entityId)->exists(),
            'pet' => Pet::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $entityId)->exists(),
            'appointment' => Appointment::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $entityId)->exists(),
            'service' => \App\Models\Service::withoutGlobalScopes()->where('company_id', $companyId)->where('id', $entityId)->exists(),
            'internal' => true,
            default => false,
        };

        if (! $exists) {
            abort(404, 'El registro indicado no pertenece a esta empresa.');
        }
    }

    private function userCanConfig(): bool
    {
        $user = Auth::user();
        if (! $user) {
            return false;
        }
        $roleKey = strtolower((string) ($user->role?->key ?? $user->role?->name ?? $user->user_type ?? ''));
        if (in_array($roleKey, ['super_admin', 'admin', 'company_admin', 'administrador', 'superadmin'], true)) {
            return true;
        }
        if (method_exists($user, 'hasPermission') && ($user->hasPermission('*') || $user->hasPermission('settings.manage'))) {
            return true;
        }
        $perms = is_array($user->permissions ?? null) ? $user->permissions : [];

        return in_array('*', $perms, true) || in_array('settings.manage', $perms, true);
    }

    private function isBirthdayThisWeek($dateValue): bool
    {
        if (! $dateValue) {
            return false;
        }
        try {
            $birth = Carbon::parse($dateValue);
        } catch (\Throwable) {
            return false;
        }
        $today = Carbon::today();
        for ($i = 0; $i < 7; $i++) {
            $check = $today->copy()->addDays($i);
            if ($birth->month === $check->month && $birth->day === $check->day) {
                return true;
            }
        }

        return false;
    }

    private function isNewClient(int $companyId, int $clientId): bool
    {
        $todayStr = Carbon::today()->toDateString();

        $hasPastCompleted = Appointment::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('client_id', $clientId)
            ->whereIn('status', ['Completada', 'completed', 'completada', 'COMPLETADA'])
            ->whereDate('date', '<', $todayStr)
            ->exists();

        if ($hasPastCompleted) {
            return false;
        }

        // Si no tiene citas completadas anteriores a hoy, es cliente nuevo
        // (ya sea que su primera cita sea hoy/futura o que acaba de registrarse).
        return true;
    }

    private function hasExpiredVaccines(Pet $pet): bool
    {
        $today = Carbon::today();

        if ($pet->next_vaccination_date && Carbon::parse($pet->next_vaccination_date)->lt($today)) {
            return true;
        }

        return VaccineRecord::query()
            ->where('pet_id', $pet->id)
            ->whereNotNull('next_due_date')
            ->whereDate('next_due_date', '<', $today->toDateString())
            ->exists();
    }

    /**
     * Evalúa en vivo las etiquetas automáticas para un cliente o mascota.
     *
     * @return array<int, array<string, mixed>>
     */
    private function evaluateAutoTagsForEntity(int $companyId, string $entityType, int $entityId): array
    {
        $auto = [];

        if ($entityType === 'client') {
            $client = Client::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->find($entityId);

            if (! $client) {
                return [];
            }

            if ($this->isNewClient($companyId, $client->id)) {
                $auto[] = [
                    'id' => -101,
                    'company_id' => $companyId,
                    'name' => 'Cliente nuevo',
                    'entity_type' => 'client',
                    'color' => 'blue',
                    'icon' => 'star',
                    'behavior' => 'show_only',
                    'visibility' => EntityTag::ALL_VISIBILITY,
                    'instruction' => 'Automática: su primera cita es hoy o más adelante (sin citas completadas previas).',
                    'assign_permission' => 'config_only',
                    'sort_order' => -10,
                    'is_auto' => true,
                    'auto_key' => 'new_client',
                ];
            }

            if ($this->isBirthdayThisWeek($client->fecha_nacimiento)) {
                $auto[] = [
                    'id' => -102,
                    'company_id' => $companyId,
                    'name' => 'Cumpleaños',
                    'entity_type' => 'client',
                    'color' => 'pink',
                    'icon' => 'megaphone',
                    'behavior' => 'show_only',
                    'visibility' => EntityTag::ALL_VISIBILITY,
                    'instruction' => 'Automática: cumple años esta semana.',
                    'assign_permission' => 'config_only',
                    'sort_order' => -9,
                    'is_auto' => true,
                    'auto_key' => 'birthday',
                ];
            }
        } elseif ($entityType === 'pet') {
            $pet = Pet::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->find($entityId);

            if (! $pet) {
                return [];
            }

            if ($this->isBirthdayThisWeek($pet->birth_date)) {
                $auto[] = [
                    'id' => -103,
                    'company_id' => $companyId,
                    'name' => 'Cumpleaños',
                    'entity_type' => 'pet',
                    'color' => 'pink',
                    'icon' => 'megaphone',
                    'behavior' => 'show_only',
                    'visibility' => EntityTag::ALL_VISIBILITY,
                    'instruction' => 'Automática: cumple años esta semana.',
                    'assign_permission' => 'config_only',
                    'sort_order' => -10,
                    'is_auto' => true,
                    'auto_key' => 'birthday',
                ];
            }

            if ($this->hasExpiredVaccines($pet)) {
                $auto[] = [
                    'id' => -104,
                    'company_id' => $companyId,
                    'name' => 'Vacuna vencida',
                    'entity_type' => 'pet',
                    'color' => 'red',
                    'icon' => 'briefcase-medical',
                    'behavior' => 'alert_on_open',
                    'visibility' => EntityTag::ALL_VISIBILITY,
                    'instruction' => 'Automática: tiene al menos una vacuna con fecha de refuerzo vencida.',
                    'assign_permission' => 'config_only',
                    'sort_order' => -9,
                    'is_auto' => true,
                    'auto_key' => 'expired_vaccines',
                ];
            }

            if ((bool) $pet->fallecido) {
                $auto[] = [
                    'id' => -105,
                    'company_id' => $companyId,
                    'name' => 'Fallecido',
                    'entity_type' => 'pet',
                    'color' => 'slate',
                    'icon' => 'ban',
                    'behavior' => 'block_booking',
                    'visibility' => EntityTag::ALL_VISIBILITY,
                    'instruction' => 'Automática: mascota marcada como fallecida.',
                    'assign_permission' => 'config_only',
                    'sort_order' => -8,
                    'is_auto' => true,
                    'auto_key' => 'deceased',
                ];
            }
        }

        return $auto;
    }

    /**
     * Calcula el resumen actual de cuántos clientes y mascotas cumplen cada regla automática.
     */
    private function computeAutoSummary(int $companyId): array
    {
        $todayStr = Carbon::today()->toDateString();

        // Clientes con al menos una cita completada anterior a hoy
        $returningClientIds = Appointment::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('status', ['Completada', 'completed', 'completada', 'COMPLETADA'])
            ->whereDate('date', '<', $todayStr)
            ->distinct()
            ->pluck('client_id')
            ->filter()
            ->all();

        $clients = Client::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->select(['id', 'fecha_nacimiento'])
            ->get();

        $newClientsCount = 0;
        $birthdayClientsCount = 0;
        $returningSet = array_flip($returningClientIds);

        foreach ($clients as $c) {
            if (! isset($returningSet[$c->id])) {
                $newClientsCount++;
            }
            if ($this->isBirthdayThisWeek($c->fecha_nacimiento)) {
                $birthdayClientsCount++;
            }
        }

        $pets = Pet::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->select(['id', 'birth_date', 'next_vaccination_date', 'fallecido'])
            ->get();

        $expiredPetIdsFromVaccines = VaccineRecord::query()
            ->whereIn('pet_id', $pets->pluck('id'))
            ->whereNotNull('next_due_date')
            ->whereDate('next_due_date', '<', $todayStr)
            ->distinct()
            ->pluck('pet_id')
            ->all();
        $expiredVaccineSet = array_flip($expiredPetIdsFromVaccines);

        $birthdayPetsCount = 0;
        $expiredVaccinesCount = 0;
        $deceasedPetsCount = 0;
        $today = Carbon::today();

        foreach ($pets as $p) {
            if ($this->isBirthdayThisWeek($p->birth_date)) {
                $birthdayPetsCount++;
            }
            $hasExp = isset($expiredVaccineSet[$p->id])
                || ($p->next_vaccination_date && Carbon::parse($p->next_vaccination_date)->lt($today));
            if ($hasExp) {
                $expiredVaccinesCount++;
            }
            if ((bool) $p->fallecido) {
                $deceasedPetsCount++;
            }
        }

        return [
            'new_clients' => $newClientsCount,
            'birthday_total' => $birthdayClientsCount + $birthdayPetsCount,
            'birthday_clients' => $birthdayClientsCount,
            'birthday_pets' => $birthdayPetsCount,
            'expired_vaccines' => $expiredVaccinesCount,
            'deceased_pets' => $deceasedPetsCount,
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        EntityTag::seedDefaultsForCompany($companyId);

        $entityType = $request->get('entity_type');
        $search = trim((string) $request->get('search', ''));

        $baseQuery = EntityTag::withoutGlobalScopes()
            ->where('company_id', $companyId);

        $counts = [];
        foreach (EntityTag::ALLOWED_ENTITY_TYPES as $t) {
            $counts[$t] = (clone $baseQuery)->where('entity_type', $t)->count();
        }

        $query = (clone $baseQuery)
            ->withCount('assignments as usage_count')
            ->when(
                $entityType && in_array($entityType, EntityTag::ALLOWED_ENTITY_TYPES, true),
                fn ($q) => $q->where('entity_type', $entityType)
            )
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('instruction', 'like', "%{$search}%");
                });
            })
            ->orderBy('sort_order')
            ->orderBy('id');

        return response()->json([
            'success' => true,
            'data' => $query->get(),
            'meta' => [
                'counts' => $counts,
                'can_config' => $this->userCanConfig(),
                'auto_summary' => $this->computeAutoSummary($companyId),
            ],
        ]);
    }

    public function syncAuto(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        $summary = $this->computeAutoSummary($companyId);

        return response()->json([
            'success' => true,
            'data' => $summary,
            'message' => 'Etiquetas automáticas recalculadas correctamente.',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->userCanConfig()) {
            return response()->json(['success' => false, 'message' => 'Solo administradores pueden crear etiquetas.'], 403);
        }

        $companyId = $this->resolveCompanyId($request);
        $allowedRule = 'in:' . implode(',', EntityTag::ALLOWED_ENTITY_TYPES);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'entity_type' => ['required', $allowedRule],
            'color' => ['required', 'string', 'max:30'],
            'icon' => ['required', 'string', 'max:40'],
            'behavior' => ['required', 'in:show_only,alert_on_open,block_booking'],
            'visibility' => ['nullable', 'array'],
            'visibility.*' => ['string', 'in:record,agenda,queue,attention,sale,search,lists,whatsapp'],
            'instruction' => ['nullable', 'string', 'max:500'],
            'assign_permission' => ['required', 'in:all,config_only'],
        ]);

        $visibility = $validated['visibility'] ?? EntityTag::ALL_VISIBILITY;
        if (! in_array('record', $visibility, true)) {
            array_unshift($visibility, 'record');
        }

        $maxSort = (int) EntityTag::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('entity_type', $validated['entity_type'])
            ->max('sort_order');

        $tag = EntityTag::withoutGlobalScopes()->create([
            'company_id' => $companyId,
            'name' => trim($validated['name']),
            'entity_type' => $validated['entity_type'],
            'color' => $validated['color'],
            'icon' => $validated['icon'],
            'behavior' => $validated['behavior'],
            'visibility' => array_values(array_unique($visibility)),
            'instruction' => isset($validated['instruction']) && trim($validated['instruction']) !== '' ? trim($validated['instruction']) : null,
            'assign_permission' => $validated['assign_permission'],
            'sort_order' => $maxSort + 1,
        ]);

        $tag->usage_count = 0;

        return response()->json([
            'success' => true,
            'data' => $tag,
            'message' => 'Etiqueta creada correctamente.',
        ], 201);
    }

    public function update(Request $request, EntityTag $entityTag): JsonResponse
    {
        if (! $this->userCanConfig()) {
            return response()->json(['success' => false, 'message' => 'Solo administradores pueden editar etiquetas.'], 403);
        }

        $companyId = $this->resolveCompanyId($request);
        if ((int) $entityTag->company_id !== $companyId) {
            return response()->json(['success' => false, 'message' => 'Etiqueta no pertenece a esta empresa.'], 403);
        }

        $allowedRule = 'in:' . implode(',', EntityTag::ALLOWED_ENTITY_TYPES);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'entity_type' => ['sometimes', $allowedRule],
            'color' => ['required', 'string', 'max:30'],
            'icon' => ['required', 'string', 'max:40'],
            'behavior' => ['required', 'in:show_only,alert_on_open,block_booking'],
            'visibility' => ['nullable', 'array'],
            'visibility.*' => ['string', 'in:record,agenda,queue,attention,sale,search,lists,whatsapp'],
            'instruction' => ['nullable', 'string', 'max:500'],
            'assign_permission' => ['required', 'in:all,config_only'],
        ]);

        $usageCount = $entityTag->assignments()->count();
        if (isset($validated['entity_type']) && $validated['entity_type'] !== $entityTag->entity_type && $usageCount > 0) {
            return response()->json([
                'success' => false,
                'message' => 'No se puede cambiar el tipo de la etiqueta porque ya está en uso.',
            ], 422);
        }

        $visibility = $validated['visibility'] ?? $entityTag->visibility ?? EntityTag::ALL_VISIBILITY;
        if (! in_array('record', $visibility, true)) {
            array_unshift($visibility, 'record');
        }

        $entityTag->update([
            'name' => trim($validated['name']),
            'entity_type' => $usageCount === 0 && isset($validated['entity_type']) ? $validated['entity_type'] : $entityTag->entity_type,
            'color' => $validated['color'],
            'icon' => $validated['icon'],
            'behavior' => $validated['behavior'],
            'visibility' => array_values(array_unique($visibility)),
            'instruction' => isset($validated['instruction']) && trim($validated['instruction']) !== '' ? trim($validated['instruction']) : null,
            'assign_permission' => $validated['assign_permission'],
        ]);

        $entityTag->usage_count = $usageCount;

        return response()->json([
            'success' => true,
            'data' => $entityTag,
            'message' => 'Etiqueta actualizada correctamente.',
        ]);
    }

    public function destroy(Request $request, EntityTag $entityTag): JsonResponse
    {
        if (! $this->userCanConfig()) {
            return response()->json(['success' => false, 'message' => 'Solo administradores pueden eliminar etiquetas.'], 403);
        }

        $companyId = $this->resolveCompanyId($request);
        if ((int) $entityTag->company_id !== $companyId) {
            return response()->json(['success' => false, 'message' => 'Etiqueta no pertenece a esta empresa.'], 403);
        }

        $entityTag->delete();

        return response()->json([
            'success' => true,
            'message' => 'Etiqueta eliminada correctamente.',
        ]);
    }

    public function entityTags(Request $request, string $entityType, int $entityId): JsonResponse
    {
        if (! in_array($entityType, EntityTag::ALLOWED_ENTITY_TYPES, true)) {
            return response()->json(['success' => false, 'message' => 'Tipo de entidad inválido.'], 422);
        }

        $companyId = $this->resolveCompanyId($request);
        $this->assertEntityBelongsToCompany($entityType, $entityId, $companyId);
        EntityTag::seedDefaultsForCompany($companyId);

        $available = EntityTag::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('entity_type', $entityType)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $assignedIds = EntityTagAssignment::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->pluck('entity_tag_id')
            ->all();

        $manualAssigned = $available->whereIn('id', $assignedIds)->values()->toArray();
        $autoAssigned = $this->evaluateAutoTagsForEntity($companyId, $entityType, $entityId);

        return response()->json([
            'success' => true,
            'data' => [
                'assigned' => array_merge($autoAssigned, $manualAssigned),
                'available' => $available,
                'can_config' => $this->userCanConfig(),
            ],
        ]);
    }

    public function attach(Request $request, string $entityType, int $entityId): JsonResponse
    {
        if (! in_array($entityType, EntityTag::ALLOWED_ENTITY_TYPES, true)) {
            return response()->json(['success' => false, 'message' => 'Tipo de entidad inválido.'], 422);
        }

        $validated = $request->validate([
            'tag_id' => ['required', 'integer', 'exists:entity_tags,id'],
        ]);

        $companyId = $this->resolveCompanyId($request);
        $this->assertEntityBelongsToCompany($entityType, $entityId, $companyId);
        $tag = EntityTag::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('id', $validated['tag_id'])
            ->firstOrFail();

        if ($tag->entity_type !== $entityType) {
            return response()->json(['success' => false, 'message' => 'La etiqueta no corresponde a este tipo de registro.'], 422);
        }

        if ($tag->assign_permission === 'config_only' && ! $this->userCanConfig()) {
            return response()->json(['success' => false, 'message' => 'Solo usuarios con permiso de Configuración pueden asignar esta etiqueta.'], 403);
        }

        $user = Auth::user();
        $userName = $user?->name ?? $user?->email ?? 'Sistema';

        $assignment = EntityTagAssignment::withoutGlobalScopes()->firstOrCreate(
            [
                'entity_tag_id' => $tag->id,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
            ],
            [
                'company_id' => $companyId,
                'assigned_by' => $user?->id,
                'assigned_by_name' => $userName,
                'created_at' => now(),
            ]
        );

        if ($assignment->wasRecentlyCreated) {
            EntityTagLog::withoutGlobalScopes()->create([
                'company_id' => $companyId,
                'entity_tag_id' => $tag->id,
                'tag_name' => $tag->name,
                'tag_color' => $tag->color,
                'tag_icon' => $tag->icon,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'action' => 'added',
                'user_id' => $user?->id,
                'user_name' => $userName,
                'created_at' => now(),
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => $tag,
            'message' => 'Etiqueta agregada.',
        ]);
    }

    public function detach(Request $request, string $entityType, int $entityId, EntityTag $entityTag): JsonResponse
    {
        if (! in_array($entityType, EntityTag::ALLOWED_ENTITY_TYPES, true)) {
            return response()->json(['success' => false, 'message' => 'Tipo de entidad inválido.'], 422);
        }

        if ($entityTag->assign_permission === 'config_only' && ! $this->userCanConfig()) {
            return response()->json(['success' => false, 'message' => 'Solo usuarios con permiso de Configuración pueden quitar esta etiqueta.'], 403);
        }

        $companyId = $this->resolveCompanyId($request);
        if ((int) $entityTag->company_id !== $companyId) {
            return response()->json(['success' => false, 'message' => 'Etiqueta no pertenece a esta empresa.'], 403);
        }
        $this->assertEntityBelongsToCompany($entityType, $entityId, $companyId);
        $deleted = EntityTagAssignment::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('entity_tag_id', $entityTag->id)
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->delete();

        if ($deleted > 0) {
            $user = Auth::user();
            EntityTagLog::withoutGlobalScopes()->create([
                'company_id' => $companyId,
                'entity_tag_id' => $entityTag->id,
                'tag_name' => $entityTag->name,
                'tag_color' => $entityTag->color,
                'tag_icon' => $entityTag->icon,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'action' => 'removed',
                'user_id' => $user?->id,
                'user_name' => $user?->name ?? $user?->email ?? 'Sistema',
                'created_at' => now(),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Etiqueta quitada.',
        ]);
    }

    public function history(Request $request, string $entityType, int $entityId): JsonResponse
    {
        if (! in_array($entityType, EntityTag::ALLOWED_ENTITY_TYPES, true)) {
            return response()->json(['success' => false, 'message' => 'Tipo de entidad inválido.'], 422);
        }

        $companyId = $this->resolveCompanyId($request);
        $this->assertEntityBelongsToCompany($entityType, $entityId, $companyId);
        $logs = EntityTagLog::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $logs,
        ]);
    }
}
