<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\BoletaController;
use App\Http\Controllers\Api\DailySummaryController;
use App\Http\Controllers\Api\CreditNoteController;
use App\Http\Controllers\Api\DebitNoteController;
use App\Http\Controllers\Api\RetentionController;
use App\Http\Controllers\Api\VoidedDocumentController;
use App\Http\Controllers\Api\DispatchGuideController;
use App\Http\Controllers\Api\PdfController;
use App\Http\Controllers\Api\CompanyConfigController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\BranchController;
use App\Http\Controllers\Api\ClientController;
use App\Http\Controllers\Api\EntityTagController;
use App\Http\Controllers\Api\CorrelativeController;
use App\Http\Controllers\Api\CashSessionController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\TreasuryController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\KardexController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ServiceController;
use App\Http\Controllers\Api\CashMovementController;
use App\Http\Controllers\Api\OptimizationRecordController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\UnitController;
use App\Http\Controllers\Api\AreaController;
use App\Http\Controllers\Api\BrandController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\PurchaseOrderController;
use App\Http\Controllers\Api\GreCredentialsController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ConsultaCpeController;
use App\Http\Controllers\Api\SetupController;
use App\Http\Controllers\Api\UbigeoController;
use App\Http\Controllers\Api\PetController;
use App\Http\Controllers\Api\AppointmentController;
use App\Http\Controllers\Api\VehicleController;
use App\Http\Controllers\Api\VehicleConfigurationController;
use App\Http\Controllers\Api\VehicleInspectionController;
use App\Http\Controllers\Api\VehicleCoverageRuleController;
use App\Http\Controllers\Api\MedicalRecordController;
use App\Http\Controllers\Api\PetConfigurationController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\ZoneController;
use App\Http\Controllers\Api\RoutePlanController;
use App\Http\Controllers\Api\AccountingEntryController;
use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\CoreController;
use App\Http\Controllers\Api\PublicBookingController;
use App\Http\Middleware\EnsureUserCompanyScope;

// ========================
// RUTAS PÚBLICAS (SIN AUTENTICACIÓN)
// ========================

// Información del sistema
Route::get('/system/info', [AuthController::class, 'systemInfo']);

// Setup del sistema (endpoints destructivos deshabilitados en producción)
if (!app()->environment('production')) {
    Route::prefix('setup')->group(function () {
        Route::post('/migrate', [SetupController::class, 'migrate']);
        Route::post('/seed', [SetupController::class, 'seed']);
    });
}

// Estado del setup (seguro de exponer en producción)
Route::get('/setup/status', [SetupController::class, 'status']);

// Inicialización del sistema
Route::post('/auth/initialize', [AuthController::class, 'initialize'])->middleware('throttle:5,1');

// Autenticación (protegido contra fuerza bruta)
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1');
Route::post('/auth/request-access', [AuthController::class, 'requestAccess'])->middleware('throttle:5,1');

// Reserva y seguimiento público (portal invitado)
Route::prefix('public/booking')->middleware('throttle:60,1')->group(function () {
    // Legacy: empresa por SMARTPET_PUBLIC_COMPANY_ID / slug default
    Route::get('/config', [PublicBookingController::class, 'config']);
    Route::get('/services', [PublicBookingController::class, 'services']);
    Route::get('/availability', [PublicBookingController::class, 'availability']);
    Route::post('/', [PublicBookingController::class, 'store'])
        ->middleware('throttle:public-booking-store');
    Route::get('/track/{code}', [PublicBookingController::class, 'track']);
    Route::post('/track/{code}/otp', [PublicBookingController::class, 'requestTrackingOtp'])
        ->middleware('throttle:10,1');

    // Multi-tenant: /public/booking/{slug}/...
    Route::prefix('{companySlug}')
        ->where(['companySlug' => '[a-z0-9][a-z0-9\-]{0,62}'])
        ->group(function () {
            Route::get('/config', [PublicBookingController::class, 'config']);
            Route::get('/services', [PublicBookingController::class, 'services']);
            Route::get('/availability', [PublicBookingController::class, 'availability']);
            Route::post('/', [PublicBookingController::class, 'store'])
                ->middleware('throttle:public-booking-store');
            Route::get('/track/{code}', [PublicBookingController::class, 'track']);
            Route::post('/track/{code}/otp', [PublicBookingController::class, 'requestTrackingOtp'])
                ->middleware('throttle:10,1');
        });
});

Route::prefix('public/consents')->middleware('throttle:60,1')->group(function () {
    Route::get('/{token}', [\App\Http\Controllers\Api\ConsentController::class, 'publicShow']);
    Route::post('/{token}/sign', [\App\Http\Controllers\Api\ConsentController::class, 'publicSign']);
});

Route::prefix('public/chat')->middleware('throttle:120,1')->group(function () {
    Route::get('/config', [\App\Http\Controllers\Api\PublicChatController::class, 'config']);
    Route::post('/start', [\App\Http\Controllers\Api\PublicChatController::class, 'start']);
    Route::get('/{guestToken}/messages', [\App\Http\Controllers\Api\PublicChatController::class, 'messages']);
    Route::post('/{guestToken}/messages', [\App\Http\Controllers\Api\PublicChatController::class, 'send']);

    Route::prefix('{companySlug}')
        ->where(['companySlug' => '[a-z0-9][a-z0-9\-]{0,62}'])
        ->group(function () {
            Route::get('/config', [\App\Http\Controllers\Api\PublicChatController::class, 'config']);
            Route::post('/start', [\App\Http\Controllers\Api\PublicChatController::class, 'start']);
        });
});

Route::prefix('public/webhooks')->middleware('throttle:120,1')->group(function () {
    Route::post('/mercadopago', [\App\Http\Controllers\Api\PaymentWebhookController::class, 'mercadoPago']);
    Route::post('/niubiz', [\App\Http\Controllers\Api\PaymentWebhookController::class, 'niubiz']);
});

// ========================
// RUTAS PROTEGIDAS (CON AUTENTICACIÓN + RATE LIMITING)
// ========================
Route::prefix('v1')->middleware(['auth:sanctum', 'throttle:api', EnsureUserCompanyScope::class])->group(function () {

    // ========================
    // AUTENTICACIÓN Y USUARIO
    // ========================
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/create-user', [AuthController::class, 'createUser']);

    // Core: monedas y módulos activos
    Route::get('/core/currencies', [CoreController::class, 'currencies']);
    Route::get('/core/modules', [CoreController::class, 'modules']);

    Route::get('/users', [UserController::class, 'index']);
    Route::get('/users/{id}', [UserController::class, 'show']);
    Route::post('/users', [UserController::class, 'store']);
    Route::put('/users/{id}', [UserController::class, 'update']);
    Route::delete('/users/{id}', [UserController::class, 'destroy']);
    Route::post('/users/{id}/reset-password', [UserController::class, 'resetPassword']);
    Route::post('/users/{id}/revoke-tokens', [UserController::class, 'revokeTokens']);

    // Perfil y configuración del usuario autenticado
    Route::get('/profile', [ProfileController::class, 'show']);
    Route::put('/profile', [ProfileController::class, 'update']);
    Route::get('/settings', [SettingsController::class, 'index']);
    Route::put('/settings', [SettingsController::class, 'update']);

    // Roles y permisos
    Route::get('/roles', [RoleController::class, 'index']);
    Route::get('/roles/{id}', [RoleController::class, 'show']);
    Route::post('/roles', [RoleController::class, 'store']);
    Route::put('/roles/{id}', [RoleController::class, 'update']);
    Route::patch('/roles/{id}/toggle', [RoleController::class, 'toggle']);
    Route::delete('/roles/{id}', [RoleController::class, 'destroy']);
    Route::get('/permissions', [PermissionController::class, 'index']);

    // ========================
    // AUDITORÍA
    // ========================
    Route::get('/audit-logs', [AuditLogController::class, 'index'])
        ->middleware('permission:system.logs|company.manage|users.manage|system.manage');

    // ========================
    // ZONAS Y RUTAS (OPERACIONES)
    // ========================
    Route::get('/zones', [ZoneController::class, 'index'])
        ->middleware('permission:vehicles.view|appointments.view|company.manage');
    Route::get('/zones/{zone}', [ZoneController::class, 'show'])
        ->middleware('permission:vehicles.view|appointments.view|company.manage');
    Route::post('/zones', [ZoneController::class, 'store'])
        ->middleware('permission:vehicles.manage|vehicles.coverage.manage|company.manage');
    Route::put('/zones/{zone}', [ZoneController::class, 'update'])
        ->middleware('permission:vehicles.manage|vehicles.coverage.manage|company.manage');
    Route::delete('/zones/{zone}', [ZoneController::class, 'destroy'])
        ->middleware('permission:vehicles.manage|vehicles.coverage.manage|company.manage');

    Route::get('/route-plans/daily-schedule', [RoutePlanController::class, 'dailySchedule'])
        ->middleware('permission:vehicles.view|appointments.view|company.manage');
    Route::post('/route-plans/from-appointments', [RoutePlanController::class, 'saveFromAppointments'])
        ->middleware('permission:vehicles.manage|appointments.update|appointments.manage|company.manage');
    Route::get('/driver/day', [RoutePlanController::class, 'driverDay'])
        ->middleware('permission:vehicles.view|appointments.view|company.manage');
    Route::get('/route-plans', [RoutePlanController::class, 'index'])
        ->middleware('permission:vehicles.view|appointments.view|company.manage');
    Route::post('/route-plans', [RoutePlanController::class, 'store'])
        ->middleware('permission:vehicles.manage|appointments.manage|company.manage');
    Route::get('/route-plans/{route}', [RoutePlanController::class, 'show'])
        ->middleware('permission:vehicles.view|appointments.view|company.manage');
    Route::put('/route-plans/{route}', [RoutePlanController::class, 'update'])
        ->middleware('permission:vehicles.manage|appointments.manage|company.manage');
    Route::delete('/route-plans/{route}', [RoutePlanController::class, 'destroy'])
        ->middleware('permission:vehicles.manage|appointments.manage|company.manage');

    // ========================
    // CONTABILIDAD (ASIENTOS)
    // ========================
    Route::get('/accounting-entries', [AccountingEntryController::class, 'index'])
        ->middleware('permission:reports.view|invoices.view|company.manage');
    Route::post('/accounting-entries', [AccountingEntryController::class, 'store'])
        ->middleware('permission:invoices.create|company.manage|system.manage');
    Route::get('/accounting-entries/{accounting_entry}', [AccountingEntryController::class, 'show'])
        ->middleware('permission:reports.view|invoices.view|company.manage');

    // ========================
    // BÚSQUEDA GLOBAL
    // ========================
    Route::get('/search', [SearchController::class, 'index']);

    // Usuario autenticado
    Route::get('/user', function (Request $request) {
        return $request->user();
    });

    // ========================
    // SETUP AVANZADO
    // ========================
    Route::prefix('setup')->group(function () {
        Route::post('/complete', [SetupController::class, 'setup']);
        Route::post('/configure-sunat', [SetupController::class, 'configureSunat']);
    });

    // ========================
    // GESTIÓN DE UBIGEOS
    // ========================
    Route::prefix('ubigeos')->group(function () {
        Route::get('/regiones', [UbigeoController::class, 'getRegiones']);
        Route::get('/provincias', [UbigeoController::class, 'getProvincias']);
        Route::get('/distritos', [UbigeoController::class, 'getDistritos']);
        Route::get('/search', [UbigeoController::class, 'searchUbigeo']);
        Route::get('/{id}', [UbigeoController::class, 'getUbigeoById']);
    });

    // ========================
    // EMPRESAS Y CONFIGURACIONES
    // ========================

    // Empresas
    Route::apiResource('companies', CompanyController::class);
    Route::post('/company-onboardings', [\App\Http\Controllers\Api\CompanyOnboardingController::class, 'store']);
    Route::post('/companies/{company}/activate', [CompanyController::class, 'activate']);
    Route::post('/companies/{company}/toggle-production', [CompanyController::class, 'toggleProductionMode']);

    Route::get('/companies/{company}/sunat-config', [\App\Http\Controllers\Api\SunatConfigController::class, 'show']);
    Route::put('/companies/{company}/sunat-config', [\App\Http\Controllers\Api\SunatConfigController::class, 'update']);
    Route::post('/companies/{company}/sunat-config/environment', [\App\Http\Controllers\Api\SunatConfigController::class, 'setEnvironment']);
    Route::post('/companies/{company}/sunat-config/certificate', [\App\Http\Controllers\Api\SunatConfigController::class, 'uploadCertificate']);

    // Configuraciones de empresas
    Route::prefix('companies/{company_id}/config')->group(function () {
        Route::get('/', [CompanyConfigController::class, 'show']);
        Route::get('/{section}', [CompanyConfigController::class, 'getSection']);
        Route::put('/{section}', [CompanyConfigController::class, 'updateSection']);
        Route::get('/validate/services', [CompanyConfigController::class, 'validateServices']);
        Route::post('/reset', [CompanyConfigController::class, 'resetToDefaults']);
        Route::post('/migrate', [CompanyConfigController::class, 'migrateCompany']);
        Route::delete('/cache', [CompanyConfigController::class, 'clearCache']);
    });

    // Configuraciones generales
    Route::prefix('config')->group(function () {
        Route::get('/defaults', [CompanyConfigController::class, 'getDefaults']);
        Route::get('/summary', [CompanyConfigController::class, 'getSummary']);
    });

    // ========================
    // CREDENCIALES GRE
    // ========================

    // Credenciales GRE por empresa
    Route::prefix('companies/{company}/gre-credentials')->group(function () {
        Route::get('/', [GreCredentialsController::class, 'show']);
        Route::put('/', [GreCredentialsController::class, 'update']);
        Route::post('/test-connection', [GreCredentialsController::class, 'testConnection']);
        Route::delete('/clear', [GreCredentialsController::class, 'clear']);
        Route::post('/copy', [GreCredentialsController::class, 'copy']);
    });

    // Credenciales GRE - Configuraciones globales
    Route::prefix('gre-credentials')->group(function () {
        Route::get('/defaults/{mode}', [GreCredentialsController::class, 'getDefaults'])
            ->where('mode', 'beta|produccion');
    });

    // ========================
    // SUCURSALES
    // ========================
    Route::apiResource('branches', BranchController::class);
    Route::post('/branches/{branch}/activate', [BranchController::class, 'activate']);
    Route::get('/companies/{company}/branches', [BranchController::class, 'getByCompany']);

    // ========================
    // CLIENTES
    // ========================
    Route::apiResource('clients', ClientController::class);
    Route::post('/clients/{client}/activate', [ClientController::class, 'activate']);
    Route::get('/clients/{client}/pets', [ClientController::class, 'pets']);
    Route::get('/clients/{client}/billing-history', [ClientController::class, 'billingHistory']);
    Route::get('/companies/{company}/clients', [ClientController::class, 'getByCompany']);
    Route::post('/clients/search-by-document', [ClientController::class, 'searchByDocument']);
    Route::post('/clients/{client}/loyalty-adjust', [ClientController::class, 'adjustLoyalty']);

    // ========================
    // ETIQUETAS (MASCOTAS / CLIENTES / CITAS / SERVICIOS)
    // ========================
    Route::get('/entity-tags', [EntityTagController::class, 'index']);
    Route::post('/entity-tags/sync-auto', [EntityTagController::class, 'syncAuto'])
        ->middleware('permission:config.update|company.manage|users.manage|appointments.manage');
    Route::post('/entity-tags', [EntityTagController::class, 'store'])
        ->middleware('permission:config.update|company.manage|users.manage|system.manage');
    Route::put('/entity-tags/{entityTag}', [EntityTagController::class, 'update'])
        ->middleware('permission:config.update|company.manage|users.manage|system.manage');
    Route::delete('/entity-tags/{entityTag}', [EntityTagController::class, 'destroy'])
        ->middleware('permission:config.update|company.manage|users.manage|system.manage');
    Route::get('/entity-tags/{entityType}/{entityId}', [EntityTagController::class, 'entityTags']);
    Route::post('/entity-tags/{entityType}/{entityId}/attach', [EntityTagController::class, 'attach'])
        ->middleware('permission:appointments.update|pets.update|company.manage|services.update');
    Route::delete('/entity-tags/{entityType}/{entityId}/detach/{entityTag}', [EntityTagController::class, 'detach'])
        ->middleware('permission:appointments.update|pets.update|company.manage|services.update');
    Route::get('/entity-tags/{entityType}/{entityId}/history', [EntityTagController::class, 'history']);

    // ========================
    // CONSENTIMIENTOS INFORMADOS (PLANTILLAS + FIRMA DIGITAL)
    // ========================
    Route::get('/consents/templates', [\App\Http\Controllers\Api\ConsentController::class, 'templates']);
    Route::post('/consents/templates', [\App\Http\Controllers\Api\ConsentController::class, 'storeTemplate'])
        ->middleware('permission:config.update|company.manage|users.manage|system.manage');
    Route::put('/consents/templates/{template}', [\App\Http\Controllers\Api\ConsentController::class, 'updateTemplate'])
        ->middleware('permission:config.update|company.manage|users.manage|system.manage');
    Route::delete('/consents/templates/{template}', [\App\Http\Controllers\Api\ConsentController::class, 'destroyTemplate'])
        ->middleware('permission:config.update|company.manage|users.manage|system.manage');
    Route::get('/consents', [\App\Http\Controllers\Api\ConsentController::class, 'index'])
        ->middleware('permission:pets.view|appointments.view|medical_records.view|company.manage');
    Route::post('/consents/issue', [\App\Http\Controllers\Api\ConsentController::class, 'issue'])
        ->middleware('permission:pets.update|appointments.create|appointments.update|medical_records.create|company.manage');
    Route::post('/consents/{consent}/sign-in-person', [\App\Http\Controllers\Api\ConsentController::class, 'signInPerson'])
        ->middleware('permission:pets.update|appointments.update|medical_records.create|company.manage');
    Route::post('/consents/{consent}/revoke', [\App\Http\Controllers\Api\ConsentController::class, 'revoke'])
        ->middleware('permission:pets.update|appointments.manage|company.manage');

    // ========================
    // PRODUCTOS / SERVICIOS (CATÁLOGO)
    // Rutas estáticas ANTES del apiResource para no capturar "low-stock" como {product}
    // ========================
    // Lecturas abiertas dentro de la empresa: citas y facturación consumen el catálogo.
    // "products.manage" se mantiene como respaldo para roles creados antes de estos permisos.
    Route::get('/products/low-stock', [ProductController::class, 'getLowStock']);
    Route::get('/companies/{company}/products/kpis', [ProductController::class, 'getKPIs']);
    Route::get('/companies/{company}/products', [ProductController::class, 'getByCompany']);
    Route::get('/products', [ProductController::class, 'index']);
    Route::get('/products/{product}', [ProductController::class, 'show']);
    Route::post('/products', [ProductController::class, 'store'])
        ->middleware('permission:products.create|products.manage');
    Route::match(['put', 'patch'], '/products/{product}', [ProductController::class, 'update'])
        ->middleware('permission:products.update|products.manage');
    Route::post('/products/{product}/image', [ProductController::class, 'uploadImage'])
        ->middleware('permission:products.update|products.manage');
    Route::delete('/products/{product}/image', [ProductController::class, 'deleteImage'])
        ->middleware('permission:products.update|products.manage');
    Route::delete('/products/{product}', [ProductController::class, 'destroy'])
        ->middleware('permission:products.delete|products.manage');
    Route::post('/products/{product}/activate', [ProductController::class, 'activate'])
        ->middleware('permission:products.delete|products.manage');
    Route::post('/products/{product}/adjust-stock', [ProductController::class, 'adjustStock'])
        ->middleware('permission:inventory.adjust|products.manage');
    Route::middleware('permission:kardex.view|products.view|products.manage')->group(function () {
        Route::get('/products/{product}/kardex', [KardexController::class, 'index']);
        Route::get('/kardex/summary', [KardexController::class, 'summary']);
        Route::get('/kardex/export', [KardexController::class, 'export']);
        Route::get('/products/{product}/batches', [\App\Http\Controllers\Api\BatchController::class, 'index']);
        Route::get('/inventory/batches/expiring', [\App\Http\Controllers\Api\BatchController::class, 'expiring']);
        Route::get('/inventory/reports/shrinkage', [\App\Http\Controllers\Api\InventoryReportController::class, 'shrinkage']);
        Route::get('/inventory/reports/margin', [\App\Http\Controllers\Api\InventoryReportController::class, 'margin']);
    });
    Route::post('/inventory/batches/{batch}/write-off', [\App\Http\Controllers\Api\BatchController::class, 'writeOff'])
        ->middleware('permission:inventory.adjust|products.manage');

    // ========================
    // SERVICIOS (catálogo operativo canónico)
    // ========================
    Route::get('/services', [ServiceController::class, 'index']);
    Route::get('/services/{service}', [ServiceController::class, 'show']);
    Route::post('/services', [ServiceController::class, 'store'])
        ->middleware('permission:services.create|services.manage|products.manage');
    Route::match(['put', 'patch'], '/services/{service}', [ServiceController::class, 'update'])
        ->middleware('permission:services.update|services.manage|products.manage');
    Route::delete('/services/{service}', [ServiceController::class, 'destroy'])
        ->middleware('permission:services.delete|services.manage|products.manage');
    Route::post('/services/{service}/activate', [ServiceController::class, 'activate'])
        ->middleware('permission:services.delete|services.manage|products.manage');

    // ========================
    // MAESTROS DE CATÁLOGO (categorías, unidades, áreas, marcas)
    // ========================
    Route::get('/categories', [CategoryController::class, 'index']);
    Route::get('/categories/{category}', [CategoryController::class, 'show']);
    Route::get('/units', [UnitController::class, 'index']);
    Route::get('/units/{unit}', [UnitController::class, 'show']);
    Route::get('/areas', [AreaController::class, 'index']);
    Route::get('/areas/{area}', [AreaController::class, 'show']);
    Route::get('/brands/kpis', [BrandController::class, 'getKPIs']);
    Route::get('/brands', [BrandController::class, 'index']);
    Route::get('/brands/{brand}', [BrandController::class, 'show']);

    Route::middleware('permission:products.update|products.manage|services.update|services.manage')->group(function () {
        Route::post('/categories', [CategoryController::class, 'store']);
        Route::match(['put', 'patch'], '/categories/{category}', [CategoryController::class, 'update']);
        Route::delete('/categories/{category}', [CategoryController::class, 'destroy']);
        Route::post('/categories/{category}/toggle-active', [CategoryController::class, 'toggleActive']);

        Route::post('/units', [UnitController::class, 'store']);
        Route::match(['put', 'patch'], '/units/{unit}', [UnitController::class, 'update']);
        Route::delete('/units/{unit}', [UnitController::class, 'destroy']);
        Route::post('/units/{unit}/toggle-active', [UnitController::class, 'toggleActive']);

        Route::post('/areas', [AreaController::class, 'store']);
        Route::match(['put', 'patch'], '/areas/{area}', [AreaController::class, 'update']);
        Route::delete('/areas/{area}', [AreaController::class, 'destroy']);
        Route::post('/areas/{area}/toggle-active', [AreaController::class, 'toggleActive']);

        Route::post('/brands', [BrandController::class, 'store']);
        Route::match(['put', 'patch'], '/brands/{brand}', [BrandController::class, 'update']);
        Route::delete('/brands/{brand}', [BrandController::class, 'destroy']);
        Route::post('/brands/{brand}/toggle-active', [BrandController::class, 'toggleActive']);
    });

    // ========================
    // PROVEEDORES
    // ========================
    Route::middleware('permission:suppliers.view|suppliers.manage|purchases.view|purchases.manage|products.manage')->group(function () {
        Route::get('/suppliers/kpis', [SupplierController::class, 'getKPIs']);
        Route::get('/suppliers', [SupplierController::class, 'index']);
        Route::get('/suppliers/{supplier}', [SupplierController::class, 'show']);
    });
    Route::middleware('permission:suppliers.manage|products.manage')->group(function () {
        Route::post('/suppliers', [SupplierController::class, 'store']);
        Route::match(['put', 'patch'], '/suppliers/{supplier}', [SupplierController::class, 'update']);
        Route::delete('/suppliers/{supplier}', [SupplierController::class, 'destroy']);
        Route::post('/suppliers/{supplier}/toggle-active', [SupplierController::class, 'toggleActive']);
    });

    // ========================
    // ÓRDENES DE COMPRA
    // ========================
    Route::middleware('permission:purchases.view|purchases.manage|products.manage')->group(function () {
        Route::get('/purchase-orders', [PurchaseOrderController::class, 'index']);
        Route::get('/purchase-orders/suggest-restock', [PurchaseOrderController::class, 'suggestRestock']);
        Route::get('/purchase-orders/delivery-alerts', [PurchaseOrderController::class, 'deliveryAlerts']);
        Route::get('/purchase-orders/price-history', [PurchaseOrderController::class, 'priceHistory']);
        Route::get('/purchase-orders/payables', [PurchaseOrderController::class, 'payables']);
        Route::get('/purchase-orders/summary', [PurchaseOrderController::class, 'summary']);
        Route::get('/purchase-orders/settings', [PurchaseOrderController::class, 'settings']);
        Route::get('/purchase-orders/lookup-barcode', [PurchaseOrderController::class, 'lookupBarcode']);
        Route::get('/purchase-orders/{purchase_order}/download-pdf', [PurchaseOrderController::class, 'downloadPdf']);
        Route::get('/purchase-orders/{purchase_order}/invoice-attachment', [PurchaseOrderController::class, 'downloadInvoiceAttachment']);
        Route::get('/purchase-orders/{purchase_order}', [PurchaseOrderController::class, 'show']);
    });
    Route::match(['put', 'post'], '/purchase-orders/settings', [PurchaseOrderController::class, 'settings'])
        ->middleware('permission:purchases.manage|products.manage');
    Route::middleware('permission:purchases.create|purchases.manage|products.manage')->group(function () {
        Route::post('/purchase-orders', [PurchaseOrderController::class, 'store']);
        Route::post('/purchase-orders/from-restock', [PurchaseOrderController::class, 'createFromRestock']);
        Route::post('/purchase-orders/{purchase_order}/invoice-attachment', [PurchaseOrderController::class, 'uploadInvoiceAttachment']);
        Route::delete('/purchase-orders/{purchase_order}/invoice-attachment', [PurchaseOrderController::class, 'deleteInvoiceAttachment']);
        Route::put('/purchase-orders/{purchase_order}', [PurchaseOrderController::class, 'update']);
        Route::delete('/purchase-orders/{purchase_order}', [PurchaseOrderController::class, 'destroy']);
        Route::patch('/purchase-orders/{purchase_order}/status', [PurchaseOrderController::class, 'changeStatus']);
        Route::post('/purchase-orders/{purchase_order}/cancel', [PurchaseOrderController::class, 'cancel']);
        Route::post('/purchase-orders/{purchase_order}/email', [PurchaseOrderController::class, 'emailSupplier']);
    });
    Route::middleware('permission:purchases.receive|inventory.adjust|purchases.manage|products.manage')->group(function () {
        Route::post('/purchase-orders/{purchase_order}/receive', [PurchaseOrderController::class, 'receive']);
        Route::post('/purchase-orders/{purchase_order}/complete', [PurchaseOrderController::class, 'complete']);
    });
    Route::post('/purchase-orders/{purchase_order}/pay', [PurchaseOrderController::class, 'pay'])
        ->middleware('permission:purchases.pay|purchases.manage|products.manage');
    Route::middleware('permission:purchases.approve|purchases.manage|products.manage')->group(function () {
        Route::post('/purchase-orders/{purchase_order}/approve', [PurchaseOrderController::class, 'approve']);
        Route::post('/purchase-orders/{purchase_order}/reject', [PurchaseOrderController::class, 'reject']);
    });

    // ========================
    // CORRELATIVOS
    // ========================
    Route::get('/branches/{branch}/correlatives', [CorrelativeController::class, 'index'])
        ->middleware('permission:invoices.view|boletas.view|config.view|company.manage');
    Route::post('/branches/{branch}/correlatives', [CorrelativeController::class, 'store'])
        ->middleware('permission:config.update|company.manage|system.manage');
    Route::put('/branches/{branch}/correlatives/{correlative}', [CorrelativeController::class, 'update'])
        ->middleware('permission:config.update|company.manage|system.manage');
    Route::delete('/branches/{branch}/correlatives/{correlative}', [CorrelativeController::class, 'destroy'])
        ->middleware('permission:config.update|company.manage|system.manage');
    Route::post('/branches/{branch}/correlatives/batch', [CorrelativeController::class, 'createBatch'])
        ->middleware('permission:config.update|company.manage|system.manage');
    Route::post('/branches/{branch}/correlatives/sync-sunat-config', [CorrelativeController::class, 'syncFromSunatConfig'])
        ->middleware('permission:config.update|company.manage|system.manage');
    Route::post('/branches/{branch}/correlatives/{correlative}/increment', [CorrelativeController::class, 'increment'])
        ->middleware('permission:config.update|company.manage|system.manage');

    // Catálogos de correlativos
    Route::get('/correlatives/document-types', [CorrelativeController::class, 'getDocumentTypes']);

    // ========================
    // CAJA Y PAGOS
    // ========================
    Route::get('/cash-sessions', [CashSessionController::class, 'index'])
        ->middleware('permission:invoices.view|boletas.view|appointments.view|company.manage');
    Route::get('/cash-sessions/current', [CashSessionController::class, 'current'])
        ->middleware('permission:invoices.view|boletas.view|appointments.view|company.manage');
    Route::get('/cash-sessions/day-summary', [CashSessionController::class, 'daySummary'])
        ->middleware('permission:invoices.view|boletas.view|appointments.view|company.manage');
    Route::post('/cash-sessions/open', [CashSessionController::class, 'open'])
        ->middleware('permission:invoices.create|boletas.create|appointments.manage|company.manage');
    Route::post('/cash-sessions/{cashSession}/close', [CashSessionController::class, 'close'])
        ->middleware('permission:invoices.create|boletas.create|appointments.manage|company.manage');

    Route::get('/payments', [PaymentController::class, 'index'])
        ->middleware('permission:invoices.view|boletas.view|appointments.view|company.manage');
    Route::post('/payments', [PaymentController::class, 'store'])
        ->middleware('permission:invoices.create|boletas.create|appointments.update|appointments.manage|company.manage');
    Route::post('/payments/checkout', [PaymentController::class, 'createCheckout'])
        ->middleware('permission:invoices.create|boletas.create|appointments.create|appointments.manage|company.manage');

    // Tesorería (CxC / CxP)
    Route::get('/treasury/receivables', [TreasuryController::class, 'receivables'])
        ->middleware('permission:invoices.view|boletas.view|reports.view|company.manage');
    Route::get('/treasury/payables', [PurchaseOrderController::class, 'payables'])
        ->middleware('permission:purchases.view|purchases.manage|reports.view|company.manage');

    Route::get('/companies/{company}/payment-gateways', [\App\Http\Controllers\Api\PaymentGatewayController::class, 'show'])
        ->middleware('permission:config.view|company.manage|system.manage');
    Route::put('/companies/{company}/payment-gateways', [\App\Http\Controllers\Api\PaymentGatewayController::class, 'update'])
        ->middleware('permission:config.update|company.manage|system.manage');
    Route::post('/companies/{company}/payment-gateways/{gateway}/test', [\App\Http\Controllers\Api\PaymentGatewayController::class, 'test'])
        ->middleware('permission:config.update|company.manage|system.manage');

    Route::middleware('permission:reports.view|invoices.view|boletas.view|company.manage')->group(function () {
        Route::get('/reports/sales', [ReportController::class, 'salesSummary']);
        Route::get('/reports/stats', [ReportController::class, 'dashboardStats']);
        Route::get('/reports/products', [ReportController::class, 'productAnalytics']);
        Route::get('/reports/clients', [ReportController::class, 'clientAnalytics']);
        Route::get('/reports/growth/overview', [\App\Http\Controllers\Api\GrowthAnalyticsController::class, 'overview']);
        Route::get('/reports/growth/appointment-trends', [\App\Http\Controllers\Api\GrowthAnalyticsController::class, 'appointmentTrends']);
        Route::get('/reports/growth/geographic', [\App\Http\Controllers\Api\GrowthAnalyticsController::class, 'geographic']);
        Route::get('/reports/growth/segmentation', [\App\Http\Controllers\Api\GrowthAnalyticsController::class, 'segmentation']);
        Route::get('/reports/growth/mobile-patterns', [\App\Http\Controllers\Api\GrowthAnalyticsController::class, 'mobilePatterns']);
    });
    Route::get('/reports/export/dataset/{dataset}', [\App\Http\Controllers\Api\ExportController::class, 'dataset'])
        ->middleware('permission:reports.export|reports.view|company.manage');
    Route::get('/reports/export/report/{reportId}', [\App\Http\Controllers\Api\ExportController::class, 'report'])
        ->middleware('permission:reports.export|reports.view|company.manage');

    Route::get('/chat/settings', [\App\Http\Controllers\Api\ChatController::class, 'settings']);
    Route::put('/chat/settings', [\App\Http\Controllers\Api\ChatController::class, 'updateSettings'])
        ->middleware('permission:config.update|company.manage|system.manage');
    Route::get('/chat/conversations', [\App\Http\Controllers\Api\ChatController::class, 'index']);
    Route::get('/chat/conversations/{id}', [\App\Http\Controllers\Api\ChatController::class, 'show']);
    Route::post('/chat/conversations/{id}/messages', [\App\Http\Controllers\Api\ChatController::class, 'reply']);
    Route::patch('/chat/conversations/{id}/read', [\App\Http\Controllers\Api\ChatController::class, 'markRead']);
    Route::patch('/chat/conversations/{id}/close', [\App\Http\Controllers\Api\ChatController::class, 'close']);
    Route::get('/reviews', [\App\Http\Controllers\Api\ClientReviewController::class, 'index']);
    Route::post('/reviews', [\App\Http\Controllers\Api\ClientReviewController::class, 'store']);
    Route::post('/reviews/{clientReview}/respond', [\App\Http\Controllers\Api\ClientReviewController::class, 'respond']);

    Route::get('/cash-movements', [CashMovementController::class, 'index'])
        ->middleware('permission:invoices.view|boletas.view|appointments.view|company.manage');
    Route::get('/cash-movements/{cash_movement}', [CashMovementController::class, 'show'])
        ->middleware('permission:invoices.view|boletas.view|appointments.view|company.manage');
    Route::post('/cash-movements', [CashMovementController::class, 'store'])
        ->middleware('permission:invoices.create|boletas.create|appointments.manage|company.manage');
    Route::put('/cash-movements/{cash_movement}', [CashMovementController::class, 'update'])
        ->middleware('permission:invoices.update|company.manage|system.manage');
    Route::delete('/cash-movements/{cash_movement}', [CashMovementController::class, 'destroy'])
        ->middleware('permission:invoices.delete|company.manage|system.manage');
    Route::apiResource('optimization-records', OptimizationRecordController::class);

    // ========================
    // DOCUMENTOS ELECTRÓNICOS SUNAT
    // ========================

    // PDF Formatos
    Route::prefix('pdf')->group(function () {
        Route::get('/formats', [PdfController::class, 'getAvailableFormats']);
    });

    // Facturas
    Route::prefix('invoices')->group(function () {
        Route::get('/', [InvoiceController::class, 'index'])->middleware('permission:invoices.view|company.manage');
        Route::post('/', [InvoiceController::class, 'store'])->middleware('permission:invoices.create|company.manage');
        Route::get('/{id}', [InvoiceController::class, 'show'])->middleware('permission:invoices.view|company.manage');
        Route::delete('/{id}', [InvoiceController::class, 'destroy'])->middleware('permission:invoices.delete|company.manage');
        Route::post('/{id}/send-sunat', [InvoiceController::class, 'sendToSunat'])->middleware('permission:invoices.send|company.manage');
        Route::get('/{id}/download-xml', [InvoiceController::class, 'downloadXml'])->middleware('permission:invoices.download|invoices.view|company.manage');
        Route::get('/{id}/download-cdr', [InvoiceController::class, 'downloadCdr'])->middleware('permission:invoices.download|invoices.view|company.manage');
        Route::get('/{id}/download-pdf', [InvoiceController::class, 'downloadPdf'])->middleware('permission:invoices.download|invoices.view|company.manage');
        Route::post('/{id}/generate-pdf', [InvoiceController::class, 'generatePdf'])->middleware('permission:invoices.download|invoices.view|company.manage');
    });

    // Boletas
    Route::prefix('boletas')->group(function () {
        Route::get('/', [BoletaController::class, 'index'])->middleware('permission:boletas.view|company.manage');
        Route::post('/', [BoletaController::class, 'store'])->middleware('permission:boletas.create|company.manage');
        Route::get('/{id}', [BoletaController::class, 'show'])->middleware('permission:boletas.view|company.manage');
        Route::post('/{id}/send-sunat', [BoletaController::class, 'sendToSunat'])->middleware('permission:boletas.send|company.manage');
        Route::get('/{id}/download-xml', [BoletaController::class, 'downloadXml'])->middleware('permission:boletas.download|boletas.view|company.manage');
        Route::get('/{id}/download-cdr', [BoletaController::class, 'downloadCdr'])->middleware('permission:boletas.download|boletas.view|company.manage');
        Route::get('/{id}/download-pdf', [BoletaController::class, 'downloadPdf'])->middleware('permission:boletas.download|boletas.view|company.manage');
        Route::post('/{id}/generate-pdf', [BoletaController::class, 'generatePdf'])->middleware('permission:boletas.download|boletas.view|company.manage');

        // Funciones de resumen diario desde boletas
        Route::get('/pending-for-summary', [BoletaController::class, 'getBoletsasPendingForSummary'])->middleware('permission:daily_summaries.view|boletas.view|company.manage');
        Route::post('/create-daily-summary', [BoletaController::class, 'createDailySummaryFromDate'])->middleware('permission:daily_summaries.create|company.manage');
        Route::post('/summary/{id}/send-sunat', [BoletaController::class, 'sendSummaryToSunat'])->middleware('permission:daily_summaries.send|company.manage');
        Route::post('/summary/{id}/check-status', [BoletaController::class, 'checkSummaryStatus'])->middleware('permission:daily_summaries.check|daily_summaries.view|company.manage');
    });

    // Resúmenes Diarios
    Route::prefix('daily-summaries')->group(function () {
        Route::get('/', [DailySummaryController::class, 'index'])->middleware('permission:daily_summaries.view|company.manage');
        Route::post('/', [DailySummaryController::class, 'store'])->middleware('permission:daily_summaries.create|company.manage');
        Route::get('/pending', [DailySummaryController::class, 'getPendingSummaries'])->middleware('permission:daily_summaries.view|company.manage');
        Route::post('/check-all-pending', [DailySummaryController::class, 'checkAllPendingStatus'])->middleware('permission:daily_summaries.check|company.manage');
        Route::get('/{id}', [DailySummaryController::class, 'show'])->middleware('permission:daily_summaries.view|company.manage');
        Route::post('/{id}/send-sunat', [DailySummaryController::class, 'sendToSunat'])->middleware('permission:daily_summaries.send|company.manage');
        Route::post('/{id}/check-status', [DailySummaryController::class, 'checkStatus'])->middleware('permission:daily_summaries.check|daily_summaries.view|company.manage');
        Route::get('/{id}/download-xml', [DailySummaryController::class, 'downloadXml'])->middleware('permission:daily_summaries.download|daily_summaries.view|company.manage');
        Route::get('/{id}/download-cdr', [DailySummaryController::class, 'downloadCdr'])->middleware('permission:daily_summaries.download|daily_summaries.view|company.manage');
        Route::get('/{id}/download-pdf', [DailySummaryController::class, 'downloadPdf'])->middleware('permission:daily_summaries.download|daily_summaries.view|company.manage');
        Route::post('/{id}/generate-pdf', [DailySummaryController::class, 'generatePdf'])->middleware('permission:daily_summaries.download|daily_summaries.view|company.manage');
    });

    // Notas de Crédito
    Route::prefix('credit-notes')->group(function () {
        Route::get('/', [CreditNoteController::class, 'index'])->middleware('permission:credit_notes.view|company.manage');
        Route::post('/', [CreditNoteController::class, 'store'])->middleware('permission:credit_notes.create|company.manage');
        // Catálogo ANTES de /{id} para no capturar "catalogs" como id
        Route::get('/catalogs/motivos', [CreditNoteController::class, 'getMotivos'])->middleware('permission:credit_notes.view|company.manage');
        Route::get('/{id}', [CreditNoteController::class, 'show'])->middleware('permission:credit_notes.view|company.manage');
        Route::post('/{id}/send-sunat', [CreditNoteController::class, 'sendToSunat'])->middleware('permission:credit_notes.send|company.manage');
        Route::get('/{id}/download-xml', [CreditNoteController::class, 'downloadXml'])->middleware('permission:credit_notes.download|credit_notes.view|company.manage');
        Route::get('/{id}/download-cdr', [CreditNoteController::class, 'downloadCdr'])->middleware('permission:credit_notes.download|credit_notes.view|company.manage');
        Route::get('/{id}/download-pdf', [CreditNoteController::class, 'downloadPdf'])->middleware('permission:credit_notes.download|credit_notes.view|company.manage');
        Route::post('/{id}/generate-pdf', [CreditNoteController::class, 'generatePdf'])->middleware('permission:credit_notes.download|credit_notes.view|company.manage');
    });

    // Notas de Débito
    Route::prefix('debit-notes')->group(function () {
        Route::get('/', [DebitNoteController::class, 'index'])->middleware('permission:debit_notes.view|company.manage');
        Route::post('/', [DebitNoteController::class, 'store'])->middleware('permission:debit_notes.create|company.manage');
        Route::get('/catalogs/motivos', [DebitNoteController::class, 'getMotivos'])->middleware('permission:debit_notes.view|company.manage');
        Route::get('/{id}', [DebitNoteController::class, 'show'])->middleware('permission:debit_notes.view|company.manage');
        Route::post('/{id}/send-sunat', [DebitNoteController::class, 'sendToSunat'])->middleware('permission:debit_notes.send|company.manage');
        Route::get('/{id}/download-xml', [DebitNoteController::class, 'downloadXml'])->middleware('permission:debit_notes.download|debit_notes.view|company.manage');
        Route::get('/{id}/download-cdr', [DebitNoteController::class, 'downloadCdr'])->middleware('permission:debit_notes.download|debit_notes.view|company.manage');
        Route::get('/{id}/download-pdf', [DebitNoteController::class, 'downloadPdf'])->middleware('permission:debit_notes.download|debit_notes.view|company.manage');
        Route::post('/{id}/generate-pdf', [DebitNoteController::class, 'generatePdf'])->middleware('permission:debit_notes.download|debit_notes.view|company.manage');
    });

    // Comprobantes de Retención
    Route::prefix('retentions')->group(function () {
        Route::get('/', [RetentionController::class, 'index'])->middleware('permission:invoices.view|company.manage');
        Route::post('/', [RetentionController::class, 'store'])->middleware('permission:invoices.create|company.manage');
        Route::get('/{id}', [RetentionController::class, 'show'])->middleware('permission:invoices.view|company.manage');
        Route::post('/{id}/send-sunat', [RetentionController::class, 'sendToSunat'])->middleware('permission:invoices.send|company.manage');
        Route::get('/{id}/download-xml', [RetentionController::class, 'downloadXml'])->middleware('permission:invoices.download|invoices.view|company.manage');
        Route::get('/{id}/download-cdr', [RetentionController::class, 'downloadCdr'])->middleware('permission:invoices.download|invoices.view|company.manage');
        Route::get('/{id}/download-pdf', [RetentionController::class, 'downloadPdf'])->middleware('permission:invoices.download|invoices.view|company.manage');
        Route::post('/{id}/generate-pdf', [RetentionController::class, 'generatePdf'])->middleware('permission:invoices.download|invoices.view|company.manage');
    });

    // Comunicaciones de Baja
    Route::prefix('voided-documents')->group(function () {
        Route::get('/', [VoidedDocumentController::class, 'index'])->middleware('permission:voided_documents.view|invoices.view|company.manage');
        Route::post('/', [VoidedDocumentController::class, 'store'])->middleware('permission:voided_documents.create|invoices.delete|company.manage');
        Route::get('/available-documents', [VoidedDocumentController::class, 'getDocumentsForVoiding'])->middleware('permission:voided_documents.view|invoices.view|company.manage');
        Route::get('/{id}', [VoidedDocumentController::class, 'show'])->middleware('permission:voided_documents.view|invoices.view|company.manage');
        Route::post('/{id}/send-sunat', [VoidedDocumentController::class, 'sendToSunat'])->middleware('permission:voided_documents.send|invoices.delete|company.manage');
        Route::post('/{id}/check-status', [VoidedDocumentController::class, 'checkStatus'])->middleware('permission:voided_documents.check|voided_documents.view|company.manage');
        Route::get('/{id}/download-xml', [VoidedDocumentController::class, 'downloadXml'])->middleware('permission:voided_documents.download|voided_documents.view|company.manage');
        Route::get('/{id}/download-cdr', [VoidedDocumentController::class, 'downloadCdr'])->middleware('permission:voided_documents.download|voided_documents.view|company.manage');
    });

    // Guías de Remisión
    Route::prefix('dispatch-guides')->group(function () {
        Route::get('/', [DispatchGuideController::class, 'index'])->middleware('permission:dispatch_guides.view|company.manage');
        Route::post('/', [DispatchGuideController::class, 'store'])->middleware('permission:dispatch_guides.create|company.manage');
        Route::get('/catalogs/transfer-reasons', [DispatchGuideController::class, 'getTransferReasons'])->middleware('permission:dispatch_guides.view|company.manage');
        Route::get('/catalogs/transport-modes', [DispatchGuideController::class, 'getTransportModes'])->middleware('permission:dispatch_guides.view|company.manage');
        Route::get('/{id}', [DispatchGuideController::class, 'show'])->middleware('permission:dispatch_guides.view|company.manage');
        Route::post('/{id}/send-sunat', [DispatchGuideController::class, 'sendToSunat'])->middleware('permission:dispatch_guides.send|company.manage');
        Route::post('/{id}/check-status', [DispatchGuideController::class, 'checkStatus'])->middleware('permission:dispatch_guides.check|dispatch_guides.view|company.manage');
        Route::get('/{id}/download-xml', [DispatchGuideController::class, 'downloadXml'])->middleware('permission:dispatch_guides.download|dispatch_guides.view|company.manage');
        Route::get('/{id}/download-cdr', [DispatchGuideController::class, 'downloadCdr'])->middleware('permission:dispatch_guides.download|dispatch_guides.view|company.manage');
        Route::get('/{id}/download-pdf', [DispatchGuideController::class, 'downloadPdf'])->middleware('permission:dispatch_guides.download|dispatch_guides.view|company.manage');
        Route::post('/{id}/generate-pdf', [DispatchGuideController::class, 'generatePdf'])->middleware('permission:dispatch_guides.download|dispatch_guides.view|company.manage');
    });

    // ========================
    // CONSULTA DE COMPROBANTES ELECTRÓNICOS (CPE)
    // ========================
    Route::prefix('consulta-cpe')->middleware('permission:invoices.view|boletas.view|company.manage')->group(function () {
        // Consultas individuales por tipo de documento
        Route::post('/factura/{id}', [ConsultaCpeController::class, 'consultarFactura']);
        Route::post('/boleta/{id}', [ConsultaCpeController::class, 'consultarBoleta']);
        Route::post('/nota-credito/{id}', [ConsultaCpeController::class, 'consultarNotaCredito']);
        Route::post('/nota-debito/{id}', [ConsultaCpeController::class, 'consultarNotaDebito']);

        // Consulta masiva
        Route::post('/masivo', [ConsultaCpeController::class, 'consultarDocumentosMasivo']);

        // Estadísticas de consultas
        Route::get('/estadisticas', [ConsultaCpeController::class, 'estadisticasConsultas']);
    });

    // ========================
    // MASCOTAS (PETS)
    // ========================
    Route::get('/pets/export/pdf', [PetController::class, 'exportPdf']);
    Route::get('/pets/reminders', [PetController::class, 'reminders']);
    Route::get('/pets/duplicates', [PetController::class, 'duplicates']);
    Route::apiResource('pets', PetController::class);
    Route::post('/pets/{id}/photos', [PetController::class, 'storePhotos']);
    Route::get('/pets/{id}/timeline', [PetController::class, 'timeline']);
    Route::post('/pets/{id}/vaccine-records', [PetController::class, 'storeVaccineRecord']);
    Route::get('/pets/{id}/audit-history', [PetController::class, 'auditHistory']);
    Route::get('/clients/{clientId}/pets', [PetController::class, 'getByClient']);

    // Configuraciones de Mascotas (Razas, Temperamentos, Comportamientos)
    Route::get('/pet-configurations', [PetConfigurationController::class, 'index']);
    Route::get('/pet-configurations/all', [PetConfigurationController::class, 'getAll']);
    Route::post('/pet-configurations', [PetConfigurationController::class, 'store']);
    Route::post('/pet-configurations/add-item', [PetConfigurationController::class, 'addItem']);
    Route::delete('/pet-configurations/{id}', [PetConfigurationController::class, 'destroy']);

    // ========================
    // CITAS (APPOINTMENTS)
    // ========================
    Route::get('/booking/availability', [AppointmentController::class, 'availability']);
    // Citas: permission + fallback pets.* para no bloquear roles ya desplegados.
    Route::get('/appointments', [AppointmentController::class, 'index'])
        ->middleware('permission:appointments.view|appointments.manage|pets.view|pets.manage');
    Route::post('/appointments', [AppointmentController::class, 'store'])
        ->middleware('permission:appointments.create|appointments.manage|pets.create|pets.manage');
    Route::get('/appointments/{appointment}', [AppointmentController::class, 'show'])
        ->middleware('permission:appointments.view|appointments.manage|pets.view|pets.manage');
    Route::put('/appointments/{appointment}', [AppointmentController::class, 'update'])
        ->middleware('permission:appointments.update|appointments.manage|pets.update|pets.manage');
    Route::patch('/appointments/{appointment}', [AppointmentController::class, 'update'])
        ->middleware('permission:appointments.update|appointments.manage|pets.update|pets.manage');
    Route::delete('/appointments/{appointment}', [AppointmentController::class, 'destroy'])
        ->middleware('permission:appointments.delete|appointments.manage|pets.delete|pets.manage');
    Route::post('/appointments/{appointment}/reschedule', [AppointmentController::class, 'reschedule'])
        ->middleware('permission:appointments.update|appointments.manage|pets.update|pets.manage');
    Route::post('/appointments/{appointment}/change-status', [AppointmentController::class, 'changeStatus'])
        ->middleware('permission:appointments.update|appointments.manage|pets.update|pets.manage');
    Route::post('/appointments/{appointment}/send-reminder', [AppointmentController::class, 'sendReminder'])
        ->middleware('permission:appointments.update|appointments.manage|pets.manage');
    Route::post('/appointments/{appointment}/confirm', [AppointmentController::class, 'confirm'])
        ->middleware('permission:appointments.update|appointments.manage|pets.update|pets.manage');
    Route::post('/appointments/{appointment}/register-payment', [AppointmentController::class, 'registerPayment'])
        ->middleware('permission:appointments.manage|pets.manage');
    Route::post('/appointments/{appointment}/pay-advance', [AppointmentController::class, 'payAdvance'])
        ->middleware('permission:appointments.manage|pets.manage|appointments.update');
    Route::get('/appointments/{appointment}/billing-preview', [AppointmentController::class, 'billingPreview'])
        ->middleware('permission:appointments.view|appointments.manage|pets.view|pets.manage');
    Route::post('/appointments/{appointment}/issue-document', [AppointmentController::class, 'issueDocument'])
        ->middleware('permission:appointments.manage|invoices.create|boletas.create|pets.manage');
    Route::get('/appointments/{appointment}/document-correction-options', [AppointmentController::class, 'documentCorrectionOptions'])
        ->middleware('permission:appointments.view|appointments.manage|pets.view|pets.manage');
    Route::post('/appointments/{appointment}/void-document', [AppointmentController::class, 'voidDocument'])
        ->middleware('permission:appointments.manage|voided_documents.create|pets.manage');
    Route::post('/appointments/{appointment}/credit-note', [AppointmentController::class, 'issueCreditNote'])
        ->middleware('permission:appointments.manage|credit_notes.create|pets.manage');
    Route::get('/clients/{clientId}/appointments', [AppointmentController::class, 'getByClient'])
        ->middleware('permission:appointments.view|appointments.manage|pets.view|pets.manage');
    Route::get('/appointments/recurring-series/{seriesId}', [AppointmentController::class, 'getRecurringSeries'])
        ->middleware('permission:appointments.view|appointments.manage|pets.view|pets.manage');

    // ========================
    // VEHÍCULOS
    // ========================
    Route::get('/vehicles', [VehicleController::class, 'index'])->middleware('permission:vehicles.view|appointments.view|company.manage');
    Route::get('/vehicles/{vehicle}', [VehicleController::class, 'show'])->middleware('permission:vehicles.view|appointments.view|company.manage');
    Route::post('/vehicles', [VehicleController::class, 'store'])->middleware('permission:vehicles.manage|company.manage');
    // Nota: conductores transmiten GPS vía PUT /vehicles/{id}, por eso vehicles.view|vehicles.manage|company.manage
    Route::put('/vehicles/{vehicle}', [VehicleController::class, 'update'])->middleware('permission:vehicles.manage|vehicles.view|company.manage');
    Route::delete('/vehicles/{vehicle}', [VehicleController::class, 'destroy'])->middleware('permission:vehicles.manage|company.manage');
    Route::get('/companies/{company}/vehicles', [VehicleController::class, 'index'])->middleware('permission:vehicles.view|appointments.view|company.manage');

    // Configuraciones de Vehículos (Marcas, Modelos, Tipos de Mantenimiento, Talleres)
    Route::get('/vehicle-configurations/all', [VehicleConfigurationController::class, 'getAll'])->middleware('permission:vehicles.view|company.manage');
    Route::post('/vehicle-configurations', [VehicleConfigurationController::class, 'store'])->middleware('permission:vehicles.manage|config.update|company.manage');

    // Alertas e inspecciones de flota
    Route::get('/vehicle-alerts', [VehicleController::class, 'alerts'])->middleware('permission:vehicles.view|company.manage');
    Route::get('/vehicle-inspection-templates', [VehicleInspectionController::class, 'templates'])->middleware('permission:vehicles.view|company.manage');
    Route::post('/vehicle-inspection-templates', [VehicleInspectionController::class, 'storeTemplate'])->middleware('permission:vehicles.manage|company.manage');
    Route::post('/vehicle-inspection-templates/restore', [VehicleInspectionController::class, 'restoreTemplate'])->middleware('permission:vehicles.manage|company.manage');
    Route::get('/vehicle-inspections', [VehicleInspectionController::class, 'list'])->middleware('permission:vehicles.view|company.manage');
    Route::get('/vehicle-inspections/{vehicleInspection}', [VehicleInspectionController::class, 'show'])->middleware('permission:vehicles.view|company.manage');
    Route::delete('/vehicle-inspections/{vehicleInspection}', [VehicleInspectionController::class, 'destroy'])->middleware('permission:vehicles.manage|company.manage');
    Route::post('/vehicles/{vehicle}/inspections', [VehicleInspectionController::class, 'store'])->middleware('permission:vehicles.manage|vehicles.view|company.manage');

    // Reglas de cobertura vehículo → distrito → día → hora
    Route::get('/vehicle-coverage-rules/available-vehicles', [VehicleCoverageRuleController::class, 'availableVehicles'])->middleware('permission:vehicles.coverage.view|vehicles.view|appointments.view|company.manage');
    Route::get('/vehicles/{vehicle}/coverage-rules', [VehicleCoverageRuleController::class, 'index'])->middleware('permission:vehicles.coverage.view|vehicles.view|company.manage');
    Route::post('/vehicles/{vehicle}/coverage-rules', [VehicleCoverageRuleController::class, 'store'])->middleware('permission:vehicles.coverage.manage|vehicles.manage|company.manage');
    Route::put('/vehicle-coverage-rules/{vehicleCoverageRule}', [VehicleCoverageRuleController::class, 'update'])->middleware('permission:vehicles.coverage.manage|vehicles.manage|company.manage');
    Route::delete('/vehicle-coverage-rules/{vehicleCoverageRule}', [VehicleCoverageRuleController::class, 'destroy'])->middleware('permission:vehicles.coverage.manage|vehicles.manage|company.manage');

    // Vehículos: Mantenimientos / Gastos / Servicios programados
    Route::get('/vehicle-maintenances', [\App\Http\Controllers\Api\VehicleMaintenanceController::class, 'list'])->middleware('permission:vehicles.view|company.manage');
    Route::get('/vehicles/{vehicle}/maintenances', [\App\Http\Controllers\Api\VehicleMaintenanceController::class, 'index'])->middleware('permission:vehicles.view|company.manage');
    Route::post('/vehicles/{vehicle}/maintenances', [\App\Http\Controllers\Api\VehicleMaintenanceController::class, 'store'])->middleware('permission:vehicles.manage|company.manage');
    Route::get('/vehicle-maintenances/{vehicleMaintenance}', [\App\Http\Controllers\Api\VehicleMaintenanceController::class, 'show'])->middleware('permission:vehicles.view|company.manage');
    Route::put('/vehicle-maintenances/{vehicleMaintenance}', [\App\Http\Controllers\Api\VehicleMaintenanceController::class, 'update'])->middleware('permission:vehicles.manage|company.manage');
    Route::delete('/vehicle-maintenances/{vehicleMaintenance}', [\App\Http\Controllers\Api\VehicleMaintenanceController::class, 'destroy'])->middleware('permission:vehicles.manage|company.manage');

    Route::get('/vehicle-expenses', [\App\Http\Controllers\Api\VehicleExpenseController::class, 'list'])->middleware('permission:vehicles.view|company.manage');
    Route::get('/vehicles/{vehicle}/expenses', [\App\Http\Controllers\Api\VehicleExpenseController::class, 'index'])->middleware('permission:vehicles.view|company.manage');
    Route::post('/vehicles/{vehicle}/expenses', [\App\Http\Controllers\Api\VehicleExpenseController::class, 'store'])->middleware('permission:vehicles.manage|company.manage');
    Route::get('/vehicle-expenses/{vehicleExpense}', [\App\Http\Controllers\Api\VehicleExpenseController::class, 'show'])->middleware('permission:vehicles.view|company.manage');
    Route::put('/vehicle-expenses/{vehicleExpense}', [\App\Http\Controllers\Api\VehicleExpenseController::class, 'update'])->middleware('permission:vehicles.manage|company.manage');
    Route::delete('/vehicle-expenses/{vehicleExpense}', [\App\Http\Controllers\Api\VehicleExpenseController::class, 'destroy'])->middleware('permission:vehicles.manage|company.manage');

    Route::get('/vehicle-services', [\App\Http\Controllers\Api\VehicleServiceController::class, 'list'])->middleware('permission:vehicles.view|company.manage');
    Route::get('/vehicles/{vehicle}/services', [\App\Http\Controllers\Api\VehicleServiceController::class, 'index'])->middleware('permission:vehicles.view|company.manage');
    Route::post('/vehicles/{vehicle}/services', [\App\Http\Controllers\Api\VehicleServiceController::class, 'store'])->middleware('permission:vehicles.manage|company.manage');
    Route::post('/vehicle-services/{vehicleService}/send-to-maintenance', [\App\Http\Controllers\Api\VehicleServiceController::class, 'sendToMaintenance'])->middleware('permission:vehicles.manage|company.manage');
    Route::post('/vehicle-services/{vehicleService}/complete', [\App\Http\Controllers\Api\VehicleServiceController::class, 'complete'])->middleware('permission:vehicles.manage|company.manage');
    Route::get('/vehicle-services/{vehicleService}', [\App\Http\Controllers\Api\VehicleServiceController::class, 'show'])->middleware('permission:vehicles.view|company.manage');
    Route::put('/vehicle-services/{vehicleService}', [\App\Http\Controllers\Api\VehicleServiceController::class, 'update'])->middleware('permission:vehicles.manage|company.manage');
    Route::delete('/vehicle-services/{vehicleService}', [\App\Http\Controllers\Api\VehicleServiceController::class, 'destroy'])->middleware('permission:vehicles.manage|company.manage');

    // ========================
    // REGISTROS MÉDICOS
    // ========================
    Route::get('/medical-records', [MedicalRecordController::class, 'index'])->middleware('permission:medical_records.view|pets.view|company.manage');
    Route::get('/medical-records/{medical_record}', [MedicalRecordController::class, 'show'])->middleware('permission:medical_records.view|pets.view|company.manage');
    Route::post('/medical-records', [MedicalRecordController::class, 'store'])->middleware('permission:medical_records.create|company.manage');
    Route::put('/medical-records/{medical_record}', [MedicalRecordController::class, 'update'])->middleware('permission:medical_records.update|company.manage');
    Route::delete('/medical-records/{medical_record}', [MedicalRecordController::class, 'destroy'])->middleware('permission:medical_records.delete|company.manage');
    Route::get('/pets/{petId}/medical-records', [MedicalRecordController::class, 'index'])->middleware('permission:medical_records.view|pets.view|company.manage');
    Route::get('/clients/{clientId}/medical-records', [MedicalRecordController::class, 'index'])->middleware('permission:medical_records.view|pets.view|company.manage');

    // ========================
    // NOTIFICACIONES
    // ========================
    Route::prefix('notifications')->group(function () {
        Route::get('/', [NotificationController::class, 'index']);
        Route::post('/mark-all-read', [NotificationController::class, 'markAllAsRead']);
        Route::post('/{id}/read', [NotificationController::class, 'markAsRead']);
        Route::delete('/{id}', [NotificationController::class, 'destroy']);
    });
});

// Rutas adicionales de consulta CPE mejorada (v2)
require __DIR__ . '/api_consulta_mejorada.php';

// API v2 (contrato camelCase para integración con React)
require __DIR__ . '/api_v2.php';
