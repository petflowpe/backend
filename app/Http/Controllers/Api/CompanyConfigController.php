<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\CompanyConfigService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;

class CompanyConfigController extends Controller
{
    protected $configService;

    public function __construct(CompanyConfigService $configService)
    {
        $this->configService = $configService;
    }

    /**
     * Obtener configuración completa de una empresa
     */
    public function show(Request $request, $companyId): JsonResponse
    {
        try {
            $company = Company::findOrFail($companyId);
            $this->authorize('view', $company);
            
            $includeCache = $request->boolean('use_cache', true);
            $config = $this->configService->getCompanyConfiguration($company, $includeCache);
            
            return response()->json([
                'success' => true,
                'data' => $config,
                'message' => 'Configuración obtenida correctamente'
            ]);
            
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener configuración: ' . $e->getMessage()
            ], 500);
        }
    }

    private const VALID_SECTIONS = [
        'tax_settings',
        'invoice_settings',
        'gre_settings',
        'document_settings',
        'calendar_settings',
        'portal_settings',
        'business_settings',
        'system_settings',
        'security_settings',
        'templates',
        'integrations',
        'google_maps',
        'staff_catalogs',
        'accounting_settings',
        'notification_settings',
    ];

    private function maskSecret(?string $value): string
    {
        if (!$value || strlen($value) <= 4) {
            return $value ? '••••••••' : '';
        }
        return '••••••••' . substr($value, -4);
    }

    private function maskIntegrationsForOutput(array $config): array
    {
        $masked = $config;
        if (!empty($masked['stripe']['secretKey'])) {
            $masked['stripe']['secretKey'] = $this->maskSecret((string) $masked['stripe']['secretKey']);
        }
        if (!empty($masked['mailgun']['apiKey'])) {
            $masked['mailgun']['apiKey'] = $this->maskSecret((string) $masked['mailgun']['apiKey']);
        }
        if (!empty($masked['twilio']['authToken'])) {
            $masked['twilio']['authToken'] = $this->maskSecret((string) $masked['twilio']['authToken']);
        }
        return $masked;
    }

    private function mergeIntegrationsPreservingSecrets(array $existing, array $incoming): array
    {
        $merged = array_replace_recursive($existing, $incoming);
        $secretPaths = [
            ['stripe', 'secretKey'],
            ['mailgun', 'apiKey'],
            ['twilio', 'authToken'],
        ];
        foreach ($secretPaths as [$group, $field]) {
            $val = (string) ($incoming[$group][$field] ?? '');
            if ($val !== '' && str_starts_with($val, '••••') && !empty($existing[$group][$field])) {
                $merged[$group][$field] = $existing[$group][$field];
            }
        }
        return $merged;
    }

    /**
     * Obtener configuración de una sección específica
     */
    public function getSection(Request $request, $companyId, $section): JsonResponse
    {
        try {
            $validSections = self::VALID_SECTIONS;
            
            if (!in_array($section, $validSections)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Sección no válida',
                    'available_sections' => $validSections
                ], 400);
            }
            
            $company = Company::findOrFail($companyId);
            $this->authorize('view', $company);
            $config = $section === 'calendar_settings'
                ? $company->getCalendarConfig()
                : $company->getConfig($section, null, null, []);

            if ($section === 'integrations' && is_array($config)) {
                $config = $this->maskIntegrationsForOutput($config);
            }
            
            return response()->json([
                'success' => true,
                'data' => [
                    'section' => $section,
                    'config' => $config
                ],
                'message' => "Configuración de {$section} obtenida correctamente"
            ]);
            
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener sección: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Actualizar configuración de una sección específica
     */
    public function updateSection(Request $request, $companyId, $section): JsonResponse
    {
        try {
            $validSections = self::VALID_SECTIONS;
            
            if (!in_array($section, $validSections)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Sección no válida',
                    'available_sections' => $validSections
                ], 400);
            }
            
            $company = Company::findOrFail($companyId);
            $this->authorize('update', $company);

            // Validar datos de entrada según la sección
            $validatedData = $section === 'calendar_settings'
                ? $request->validate([
                    'show_weekends' => 'sometimes|boolean',
                    'interval_minutes' => 'sometimes|integer|in:5,10,15,30,60',
                    'first_day_of_week' => 'sometimes|integer|min:0|max:6',
                    'first_hour' => 'sometimes|integer|min:0|max:23',
                    'last_hour' => 'sometimes|integer|min:0|max:23',
                    'show_day_view_option' => 'sometimes|boolean',
                    'day_view_first_hour' => 'sometimes|integer|min:0|max:23',
                    'day_view_last_hour' => 'sometimes|integer|min:0|max:23',
                    'default_view_current_day' => 'sometimes|boolean',
                    'allow_booking_outside_hours' => 'sometimes|boolean',
                    'worked_hours_per_day' => 'sometimes|integer|min:1|max:24',
                    'daily_plan_enabled' => 'sometimes|boolean',
                    'internal_reservations_enabled' => 'sometimes|boolean',
                    'client_labels_enabled' => 'sometimes|boolean',
                    'create_task_unpaid_invoices' => 'sometimes|boolean',
                    'show_schedules_shift_types' => 'sometimes|boolean',
                    'change_colors_by_status_reason' => 'sometimes|boolean',
                    'show_only_national_holidays' => 'sometimes|boolean',
                    'warn_if_no_visit_reason' => 'sometimes|boolean',
                ])
                : $this->validateSectionData($request, $section);
            
            // Para calendar_settings, fusionar con la config actual para no perder claves no enviadas
            $dataToSave = $validatedData;
            if ($section === 'calendar_settings' && !empty($validatedData)) {
                $dataToSave = array_merge($company->getCalendarConfig(), $validatedData);
            }
            if ($section === 'portal_settings' && !empty($validatedData)) {
                $existing = $company->getConfig($section, null, null, []);
                $dataToSave = array_merge(is_array($existing) ? $existing : [], $validatedData);
            }
            if ($section === 'integrations' && is_array($validatedData)) {
                $existing = $company->getConfig($section, null, null, []);
                $dataToSave = $this->mergeIntegrationsPreservingSecrets(is_array($existing) ? $existing : [], $validatedData);
            }

            // Actualizar configuración
            $updated = $this->configService->updateConfiguration($company, $section, $dataToSave);
            
            if ($updated) {
                $newConfig = $section === 'calendar_settings'
                    ? $company->fresh()->getCalendarConfig()
                    : $company->fresh()->getConfig($section, null, null, []);
                if ($section === 'integrations' && is_array($newConfig)) {
                    $newConfig = $this->maskIntegrationsForOutput($newConfig);
                }
                
                return response()->json([
                    'success' => true,
                    'data' => [
                        'section' => $section,
                        'config' => $newConfig
                    ],
                    'message' => "Configuración de {$section} actualizada correctamente"
                ]);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'No se pudo actualizar la configuración'
                ], 500);
            }
            
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar configuración: ' . $e->getMessage()
            ], 400);
        }
    }

    /**
     * Validar estado de configuraciones de servicios SUNAT
     */
    public function validateServices($companyId): JsonResponse
    {
        try {
            $company = Company::findOrFail($companyId);
            
            $validations = $this->configService->validateSunatServices($company);
            $status = $this->configService->getConfigurationStatus($company);
            
            return response()->json([
                'success' => true,
                'data' => [
                    'validations' => $validations,
                    'status' => $status,
                    'company' => [
                        'id' => $company->id,
                        'ruc' => $company->ruc,
                        'razon_social' => $company->razon_social,
                        'modo_produccion' => $company->modo_produccion
                    ]
                ],
                'message' => 'Validación completada'
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al validar servicios: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Resetear configuración a valores por defecto
     */
    public function resetToDefaults(Request $request, $companyId): JsonResponse
    {
        try {
            $company = Company::findOrFail($companyId);
            
            $section = $request->input('section');
            
            $reset = $this->configService->resetToDefaults($company, $section);
            
            if ($reset) {
                $message = $section 
                    ? "Sección {$section} reseteada a valores por defecto"
                    : "Todas las configuraciones reseteadas a valores por defecto";
                
                return response()->json([
                    'success' => true,
                    'data' => [
                        'section' => $section,
                        'reset_all' => !$section
                    ],
                    'message' => $message
                ]);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'No se pudo resetear la configuración'
                ], 500);
            }
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al resetear configuración: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Migrar empresa al nuevo sistema de configuraciones
     */
    public function migrateCompany($companyId): JsonResponse
    {
        try {
            $company = Company::findOrFail($companyId);
            
            $migrated = $this->configService->migrateCompany($company);
            
            if ($migrated) {
                return response()->json([
                    'success' => true,
                    'data' => [
                        'company_id' => $company->id,
                        'ruc' => $company->ruc,
                        'migrated_at' => now()
                    ],
                    'message' => 'Empresa migrada exitosamente al nuevo sistema de configuraciones'
                ]);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'No se pudo migrar la empresa'
                ], 500);
            }
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al migrar empresa: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Obtener configuraciones por defecto
     */
    public function getDefaults(): JsonResponse
    {
        try {
            // Crear una instancia temporal para obtener defaults
            $company = new Company();
            $defaults = $company->getDefaultConfigurations();
            
            return response()->json([
                'success' => true,
                'data' => $defaults,
                'message' => 'Configuraciones por defecto obtenidas correctamente'
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener configuraciones por defecto: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Obtener resumen de configuración para múltiples empresas
     */
    public function getSummary(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'company_ids' => 'array',
                'company_ids.*' => 'integer|exists:companies,id'
            ]);
            
            $companyIds = $request->input('company_ids', []);
            $query = Company::query();
            
            if (!empty($companyIds)) {
                $query->whereIn('id', $companyIds);
            }
            
            $companies = $query->get();
            $summary = [];
            
            foreach ($companies as $company) {
                $status = $this->configService->getConfigurationStatus($company);
                $summary[] = [
                    'company' => [
                        'id' => $company->id,
                        'ruc' => $company->ruc,
                        'razon_social' => $company->razon_social,
                        'modo_produccion' => $company->modo_produccion,
                        'activo' => $company->activo,
                    ],
                    'config_status' => $status,
                ];
            }
            
            return response()->json([
                'success' => true,
                'data' => $summary,
                'total' => count($summary),
                'message' => 'Resumen de configuraciones obtenido correctamente'
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al obtener resumen: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Limpiar cache de configuración
     */
    public function clearCache($companyId): JsonResponse
    {
        try {
            $company = Company::findOrFail($companyId);
            
            $this->configService->clearCompanyCache($company);
            
            return response()->json([
                'success' => true,
                'message' => 'Cache de configuración limpiado correctamente'
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al limpiar cache: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Validar datos de entrada según la sección
     */
    private function validateSectionData(Request $request, string $section): array
    {
        switch ($section) {
            case 'tax_settings':
                return $request->validate([
                    'igv_porcentaje' => 'sometimes|numeric|min:0|max:50',
                    'isc_porcentaje' => 'sometimes|numeric|min:0|max:50',
                    'icbper_monto' => 'sometimes|numeric|min:0',
                    'ivap_porcentaje' => 'sometimes|numeric|min:0|max:50',
                    'redondeo_automatico' => 'sometimes|boolean',
                    'decimales_precio_unitario' => 'sometimes|integer|min:2|max:10',
                    'decimales_cantidad' => 'sometimes|integer|min:2|max:10',
                    'incluir_leyenda_monto' => 'sometimes|boolean',
                    'validar_ruc_cliente' => 'sometimes|boolean',
                    'permitir_precio_cero' => 'sometimes|boolean',
                ]);
                
            case 'invoice_settings':
                return $request->validate([
                    'ubl_version' => 'sometimes|in:2.0,2.1',
                    'formato_numero' => 'sometimes|string|max:50',
                    'moneda_default' => 'sometimes|in:PEN,USD,EUR',
                    'tipo_operacion_default' => 'sometimes|string|max:10',
                    'incluir_leyendas_automaticas' => 'sometimes|boolean',
                    'envio_automatico' => 'sometimes|boolean',
                    'regimen_tributario' => 'sometimes|string|in:RG,RER,MYPE,RUS',
                    'ose_provider' => 'sometimes|string|in:sunat,nubefact,facturador,otro',
                    'ose_config' => 'sometimes|array',
                    'series' => 'sometimes|array',
                    'series.factura' => 'sometimes|string|max:4',
                    'series.boleta' => 'sometimes|string|max:4',
                    'series.nota_credito' => 'sometimes|string|max:4',
                    'series.nota_debito' => 'sometimes|string|max:4',
                    'series.guia_remision' => 'sometimes|string|max:4',
                ]);
                
            case 'gre_settings':
                return $request->validate([
                    'peso_default_kg' => 'sometimes|numeric|min:0.001',
                    'bultos_default' => 'sometimes|integer|min:1',
                    'modalidad_transporte_default' => 'sometimes|in:01,02',
                    'motivo_traslado_default' => 'sometimes|in:01,02,03,04,05,06,07,08,09,13,14,18,19',
                    'verificacion_automatica' => 'sometimes|boolean',
                ]);
                
            case 'portal_settings':
                return $request->validate([
                    'guest_booking_enabled' => 'sometimes|boolean',
                    'registered_only' => 'sometimes|boolean',
                    'require_advance' => 'sometimes|boolean',
                    'advance_type' => 'sometimes|in:percent,fixed',
                    'advance_value' => 'sometimes|numeric|min:0',
                    'payment_mode' => 'sometimes|in:simulated,gateway',
                    'auto_confirm_on_advance' => 'sometimes|boolean',
                    'new_clients_require_approval' => 'sometimes|boolean',
                ]);

            case 'document_settings':
                return $request->validate([
                    'generar_xml_automatico' => 'sometimes|boolean',
                    'generar_pdf_automatico' => 'sometimes|boolean',
                    'enviar_sunat_automatico' => 'sometimes|boolean',
                    'formato_pdf_default' => 'sometimes|in:a4,letter,legal',
                    'orientacion_pdf_default' => 'sometimes|in:portrait,landscape',
                    'incluir_qr_pdf' => 'sometimes|boolean',
                    'incluir_hash_pdf' => 'sometimes|boolean',
                    'logo_en_pdf' => 'sometimes|boolean',
                    // Horarios laborales (usados al crear citas)
                    'working_hours' => 'sometimes|array',
                    'working_hours.monday' => 'sometimes|array',
                    'working_hours.tuesday' => 'sometimes|array',
                    'working_hours.wednesday' => 'sometimes|array',
                    'working_hours.thursday' => 'sometimes|array',
                    'working_hours.friday' => 'sometimes|array',
                    'working_hours.saturday' => 'sometimes|array',
                    'working_hours.sunday' => 'sometimes|array',
                    'working_hours.*.open' => 'sometimes|boolean',
                    'working_hours.*.start' => 'sometimes|string',
                    'working_hours.*.end' => 'sometimes|string',
                ]);
                
            default:
                return $request->all();
        }
    }
}