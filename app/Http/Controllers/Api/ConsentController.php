<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Company;
use App\Models\ConsentTemplate;
use App\Models\Pet;
use App\Models\SignedConsent;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ConsentController extends Controller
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

    private function assertSameCompany(Request $request, int $resourceCompanyId): void
    {
        $companyId = $this->resolveCompanyId($request);
        if ($resourceCompanyId !== $companyId) {
            abort(403, 'No tienes permisos para acceder a este recurso de otra empresa.');
        }
    }

    public function templates(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        ConsentTemplate::seedDefaultsForCompany($companyId);

        $query = ConsentTemplate::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->withCount('signedConsents as usage_count');

        if ($request->boolean('only_active', false)) {
            $query->where('is_active', true);
        }

        $items = $query->orderBy('sort_order')->orderBy('id')->get();

        return response()->json([
            'success' => true,
            'data' => $items,
        ]);
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'category' => ['required', 'in:grooming,medical,anesthesia,third_party,behavior,other'],
            'description' => ['nullable', 'string', 'max:300'],
            'content' => ['required', 'string', 'max:20000'],
            'is_active' => ['sometimes', 'boolean'],
            'requires_procedure' => ['sometimes', 'boolean'],
        ]);

        $maxSort = (int) ConsentTemplate::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->max('sort_order');

        $tpl = ConsentTemplate::withoutGlobalScopes()->create([
            'company_id' => $companyId,
            'name' => trim($validated['name']),
            'category' => $validated['category'],
            'description' => isset($validated['description']) ? trim($validated['description']) : null,
            'content' => $validated['content'],
            'is_active' => $validated['is_active'] ?? true,
            'requires_procedure' => $validated['requires_procedure'] ?? false,
            'sort_order' => $maxSort + 1,
        ]);

        $tpl->usage_count = 0;

        return response()->json([
            'success' => true,
            'data' => $tpl,
            'message' => 'Plantilla de consentimiento creada correctamente.',
        ], 201);
    }

    public function updateTemplate(Request $request, ConsentTemplate $template): JsonResponse
    {
        $this->assertSameCompany($request, (int) $template->company_id);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'category' => ['required', 'in:grooming,medical,anesthesia,third_party,behavior,other'],
            'description' => ['nullable', 'string', 'max:300'],
            'content' => ['required', 'string', 'max:20000'],
            'is_active' => ['sometimes', 'boolean'],
            'requires_procedure' => ['sometimes', 'boolean'],
        ]);

        $template->update([
            'name' => trim($validated['name']),
            'category' => $validated['category'],
            'description' => isset($validated['description']) ? trim($validated['description']) : null,
            'content' => $validated['content'],
            'is_active' => $validated['is_active'] ?? $template->is_active,
            'requires_procedure' => $validated['requires_procedure'] ?? $template->requires_procedure,
        ]);

        $template->usage_count = $template->signedConsents()->count();

        return response()->json([
            'success' => true,
            'data' => $template,
            'message' => 'Plantilla actualizada correctamente.',
        ]);
    }

    public function destroyTemplate(Request $request, ConsentTemplate $template): JsonResponse
    {
        $this->assertSameCompany($request, (int) $template->company_id);

        $template->delete();

        return response()->json([
            'success' => true,
            'message' => 'Plantilla eliminada.',
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);

        $query = SignedConsent::withoutGlobalScopes()
            ->with(['client:id,razon_social,numero_documento,telefono', 'pet:id,name,species,breed', 'template:id,name,category'])
            ->where('company_id', $companyId);

        if ($request->filled('client_id')) {
            $query->where('client_id', (int) $request->client_id);
        }
        if ($request->filled('pet_id')) {
            $query->where('pet_id', (int) $request->pet_id);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $items = $query->orderByDesc('created_at')->limit(100)->get();

        return response()->json([
            'success' => true,
            'data' => $items,
        ]);
    }

    public function issue(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);

        $validated = $request->validate([
            'consent_template_id' => ['required', 'integer', 'exists:consent_templates,id'],
            'client_id' => ['required', 'integer', 'exists:clients,id'],
            'pet_id' => ['nullable', 'integer', 'exists:pets,id'],
            'appointment_id' => ['nullable', 'integer'],
            'title' => ['nullable', 'string', 'max:180'],
            'procedure_name' => ['nullable', 'string', 'max:200'],
            'professional_name' => ['nullable', 'string', 'max:150'],
        ]);

        $template = ConsentTemplate::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->findOrFail($validated['consent_template_id']);

        if ($template->requires_procedure && empty(trim((string) ($validated['procedure_name'] ?? '')))) {
            return response()->json([
                'success' => false,
                'message' => 'Esta plantilla requiere especificar el procedimiento o tratamiento.',
            ], 422);
        }

        $company = Company::find($companyId);
        $client = Client::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->findOrFail($validated['client_id']);
        $pet = ! empty($validated['pet_id'])
            ? Pet::withoutGlobalScopes()->where('company_id', $companyId)->findOrFail($validated['pet_id'])
            : null;
        if (! empty($validated['appointment_id'])) {
            \App\Models\Appointment::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->findOrFail($validated['appointment_id']);
        }
        $user = Auth::user();

        $professional = trim((string) ($validated['professional_name'] ?? '')) ?: ($user?->name ?? 'Equipo SmartPet');
        $now = Carbon::now();

        $replacements = [
            '{{cliente.nombre}}' => $client->razon_social ?? $client->nombre ?? 'Cliente',
            '{{cliente.documento}}' => $client->numero_documento ?? '—',
            '{{cliente.telefono}}' => $client->telefono ?? '—',
            '{{mascota.nombre}}' => $pet?->name ?? '—',
            '{{mascota.especie}}' => $pet?->species ?? '—',
            '{{mascota.raza}}' => $pet?->breed ?? '—',
            '{{empresa.nombre}}' => $company?->nombre_comercial ?: ($company?->razon_social ?? 'SmartPet'),
            '{{fecha}}' => $now->format('d/m/Y'),
            '{{hora}}' => $now->format('H:i'),
            '{{procedimiento}}' => trim((string) ($validated['procedure_name'] ?? '')) ?: 'Grooming / Atención',
            '{{profesional}}' => $professional,
        ];

        $rendered = strtr($template->content, $replacements);

        $consent = DB::transaction(function () use ($companyId, $template, $client, $pet, $validated, $user, $professional, $rendered) {
            $lastId = (int) SignedConsent::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->max('id');
            $folio = 'CONS-' . str_pad((string) ($lastId + 1), 5, '0', STR_PAD_LEFT);

            return SignedConsent::withoutGlobalScopes()->create([
                'company_id' => $companyId,
                'consent_template_id' => $template->id,
                'folio' => $folio,
                'public_token' => Str::random(48),
                'client_id' => $client->id,
                'pet_id' => $pet?->id,
                'appointment_id' => $validated['appointment_id'] ?? null,
                'issued_by' => $user?->id,
                'professional_name' => $professional,
                'title' => trim((string) ($validated['title'] ?? '')) ?: $template->name,
                'procedure_name' => $validated['procedure_name'] ?? null,
                'rendered_content' => $rendered,
                'status' => 'pending',
                'signer_name' => $client->razon_social ?? $client->nombre ?? null,
                'signer_document' => $client->numero_documento ?? null,
            ]);
        });
        $folio = $consent->folio;

        return response()->json([
            'success' => true,
            'data' => $consent->load(['client:id,razon_social,numero_documento,telefono', 'pet:id,name,species,breed']),
            'message' => "Consentimiento {$folio} emitido correctamente.",
        ], 201);
    }

    public function signInPerson(Request $request, SignedConsent $consent): JsonResponse
    {
        $this->assertSameCompany($request, (int) $consent->company_id);

        if ($consent->status === 'signed') {
            return response()->json(['success' => false, 'message' => 'Este consentimiento ya fue firmado.'], 422);
        }

        $validated = $request->validate([
            'signer_name' => ['required', 'string', 'max:150'],
            'signer_document' => ['nullable', 'string', 'max:40'],
            'signature_data' => ['required', 'string'],
        ]);

        $consent->update([
            'status' => 'signed',
            'signer_name' => trim($validated['signer_name']),
            'signer_document' => isset($validated['signer_document']) ? trim($validated['signer_document']) : $consent->signer_document,
            'signature_data' => $validated['signature_data'],
            'signed_at' => now(),
            'signed_ip' => $request->ip(),
            'signed_user_agent' => Str::limit((string) $request->userAgent(), 290),
            'signed_channel' => 'in_person',
        ]);

        return response()->json([
            'success' => true,
            'data' => $consent->fresh(['client:id,razon_social,numero_documento,telefono', 'pet:id,name,species,breed']),
            'message' => 'Consentimiento firmado correctamente.',
        ]);
    }

    public function revoke(Request $request, SignedConsent $consent): JsonResponse
    {
        $this->assertSameCompany($request, (int) $consent->company_id);

        if ($consent->status === 'signed') {
            return response()->json(['success' => false, 'message' => 'No se puede anular un consentimiento ya firmado.'], 422);
        }
        $consent->update(['status' => 'revoked']);

        return response()->json([
            'success' => true,
            'message' => 'Consentimiento anulado.',
        ]);
    }

    // ============ ENDPOINTS PÚBLICOS (FIRMA A DISTANCIA SIN LOGIN) ============

    public function publicShow(string $token): JsonResponse
    {
        $consent = SignedConsent::withoutGlobalScopes()
            ->with(['company:id,razon_social,nombre_comercial,telefono,email', 'client:id,razon_social,numero_documento', 'pet:id,name,species,breed'])
            ->where('public_token', $token)
            ->first();

        if (! $consent) {
            return response()->json(['success' => false, 'message' => 'Enlace de consentimiento no encontrado.'], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $consent,
        ]);
    }

    public function publicSign(Request $request, string $token): JsonResponse
    {
        $consent = SignedConsent::withoutGlobalScopes()
            ->where('public_token', $token)
            ->first();

        if (! $consent) {
            return response()->json(['success' => false, 'message' => 'Enlace de consentimiento no encontrado.'], 404);
        }
        if ($consent->status === 'revoked') {
            return response()->json(['success' => false, 'message' => 'Este consentimiento fue anulado por la clínica.'], 422);
        }
        if ($consent->status === 'signed') {
            return response()->json(['success' => false, 'message' => 'Este consentimiento ya fue firmado anteriormente.'], 422);
        }

        $validated = $request->validate([
            'signer_name' => ['required', 'string', 'max:150'],
            'signer_document' => ['nullable', 'string', 'max:40'],
            'signature_data' => ['required', 'string'],
        ]);

        $consent->update([
            'status' => 'signed',
            'signer_name' => trim($validated['signer_name']),
            'signer_document' => isset($validated['signer_document']) ? trim($validated['signer_document']) : $consent->signer_document,
            'signature_data' => $validated['signature_data'],
            'signed_at' => now(),
            'signed_ip' => $request->ip(),
            'signed_user_agent' => Str::limit((string) $request->userAgent(), 290),
            'signed_channel' => 'remote_link',
        ]);

        return response()->json([
            'success' => true,
            'data' => $consent->fresh(['company:id,razon_social,nombre_comercial', 'client:id,razon_social', 'pet:id,name']),
            'message' => '¡Gracias! Tu consentimiento ha sido firmado y registrado correctamente.',
        ]);
    }
}
