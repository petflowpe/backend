<?php

/**
 * Suite de regresión de endurecimiento de seguridad e integridad (Auditoría Olas 1–6).
 *
 * Verifica sobre SQLite in-memory:
 *  1. AuthController: forgot-password sin enumeración de usuarios + bloqueo HTTP 423 tras 5 intentos fallidos.
 *  2. PaymentWebhookController: rechazo 401 en Niubiz sin secreto HMAC y sin LIKE parcial.
 *  3. SetupController: bloqueo 403 a usuarios no super_admin en POST /api/v1/setup/complete.
 *  4. IDOR multi-tenant: ZoneController y AccountingEntryController rechazan acceso a registros de otra empresa.
 *  5. RBAC por middleware permission: roles read_only bloqueados con 403 en endpoints de escritura críticos.
 *  6. Integridad de caja: CashSessionController::close recalcula expected_cash en servidor ignorando el valor enviado,
 *     y CashMovementController::store bloquea registrar movimientos en sesiones CLOSED.
 */

use App\Models\AccountingEntry;
use App\Models\Branch;
use App\Models\CashMovement;
use App\Models\Company;
use App\Models\Payment;
use App\Models\Role;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

function createRoleWithPermissions(string $name, array $permissions): Role
{
    return Role::firstOrCreate(
        ['name' => $name],
        [
            'display_name' => ucfirst(str_replace('_', ' ', $name)),
            'permissions' => $permissions,
            'is_system' => true,
            'active' => true,
        ]
    );
}

function createCompanyBranch(Company $company): Branch
{
    return Branch::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'codigo' => '0001',
        'nombre' => 'Sede Principal',
        'direccion' => 'Av. Principal 123',
        'ubigeo' => '150101',
        'distrito' => 'LIMA',
        'provincia' => 'LIMA',
        'departamento' => 'LIMA',
        'activo' => true,
    ]);
}

test('forgot-password devuelve respuesta genérica sin enumerar si el correo existe o no', function () {
    $company = Company::factory()->create(['activo' => true]);
    $role = createRoleWithPermissions('company_admin', ['*']);

    User::factory()->create([
        'email' => 'existente@petflow.test',
        'password' => Hash::make('Secret123!'),
        'company_id' => $company->id,
        'role_id' => $role->id,
        'active' => true,
    ]);

    $respExisting = $this->postJson('/api/auth/forgot-password', [
        'email' => 'existente@petflow.test',
    ]);
    $respMissing = $this->postJson('/api/auth/forgot-password', [
        'email' => 'no-existe@petflow.test',
    ]);

    expect($respExisting->getStatusCode())->toBe(200);
    expect($respMissing->getStatusCode())->toBe(200);
    expect($respExisting->json('message'))->toBe($respMissing->json('message'));
});

test('login bloquea la cuenta con HTTP 423 tras 5 intentos fallidos consecutivos', function () {
    $company = Company::factory()->create(['activo' => true]);
    $role = createRoleWithPermissions('company_admin', ['*']);

    $user = User::factory()->create([
        'email' => 'lockout@petflow.test',
        'password' => Hash::make('CorrectPass123!'),
        'company_id' => $company->id,
        'role_id' => $role->id,
        'active' => true,
    ]);

    for ($i = 1; $i <= 5; $i++) {
        $resp = $this->postJson('/api/auth/login', [
            'email' => 'lockout@petflow.test',
            'password' => 'WrongPassword' . $i,
        ]);
        expect($resp->getStatusCode())->toBeIn([401, 423]);
    }

    $user->refresh();
    expect($user->isLocked())->toBeTrue();

    // Incluso con la contraseña correcta debe responder 423 mientras esté bloqueado
    $lockedResp = $this->postJson('/api/auth/login', [
        'email' => 'lockout@petflow.test',
        'password' => 'CorrectPass123!',
    ]);
    expect($lockedResp->getStatusCode())->toBe(423);
});

test('webhook de Niubiz rechaza peticiones sin secreto o firma válida con HTTP 401', function () {
    $company = Company::factory()->create(['activo' => true]);
    $branch = createCompanyBranch($company);

    Payment::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'amount' => 150.00,
        'currency' => 'PEN',
        'method' => 'tarjeta',
        'gateway' => 'niubiz',
        'external_id' => 'ORD-TEST-001',
        'status' => 'pending',
        'paid_at' => now(),
    ]);

    $resp = $this->postJson('/api/public/webhooks/niubiz', [
        'purchaseNumber' => 'ORD-TEST-001',
        'status' => 'AUTHORIZED',
    ]);

    expect($resp->getStatusCode())->toBe(401);
});

test('webhook de Niubiz no permite coincidencias parciales por LIKE', function () {
    $company = Company::factory()->create(['activo' => true]);
    $branch = createCompanyBranch($company);

    Payment::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'amount' => 150.00,
        'currency' => 'PEN',
        'method' => 'tarjeta',
        'gateway' => 'niubiz',
        'external_id' => 'ORD-COMPLETO-99999',
        'status' => 'pending',
        'paid_at' => now(),
    ]);

    $resp = $this->postJson('/api/public/webhooks/niubiz', [
        'purchaseNumber' => 'COMPLETO',
    ]);

    expect($resp->getStatusCode())->toBe(404);
});

test('setup complete rechaza con 403 a usuarios que no son super_admin', function () {
    $company = Company::factory()->create(['activo' => true]);
    $role = createRoleWithPermissions('company_admin', ['*']);

    $user = User::factory()->create([
        'email' => 'not-super@petflow.test',
        'company_id' => $company->id,
        'role_id' => $role->id,
        'active' => true,
    ]);

    Sanctum::actingAs($user, ['*']);

    $resp = $this->postJson('/api/v1/setup/complete', []);
    expect($resp->getStatusCode())->toBe(403);
});

test('IDOR bloqueado en ZoneController y AccountingEntryController entre empresas distintas', function () {
    $companyA = Company::factory()->create(['activo' => true]);
    $companyB = Company::factory()->create(['activo' => true]);
    $role = createRoleWithPermissions('company_admin', ['*']);

    $userA = User::factory()->create([
        'email' => 'idor-a@petflow.test',
        'company_id' => $companyA->id,
        'role_id' => $role->id,
        'active' => true,
    ]);

    $zoneB = Zone::withoutGlobalScopes()->create([
        'company_id' => $companyB->id,
        'name' => 'Zona Privada B',
        'active' => true,
    ]);

    $entryB = AccountingEntry::withoutGlobalScopes()->create([
        'company_id' => $companyB->id,
        'number' => 'ASI-B-001',
        'date' => now()->toDateString(),
        'type' => 'MANUAL',
        'description' => 'Asiento privado empresa B',
        'total_debit' => 100,
        'total_credit' => 100,
    ]);

    Sanctum::actingAs($userA, ['*']);

    expect($this->getJson("/api/v1/zones/{$zoneB->id}")->getStatusCode())->toBeIn([403, 404]);
    expect($this->putJson("/api/v1/zones/{$zoneB->id}", ['name' => 'Hackeada'])->getStatusCode())->toBeIn([403, 404]);
    expect($this->deleteJson("/api/v1/zones/{$zoneB->id}")->getStatusCode())->toBeIn([403, 404]);
    expect($this->getJson("/api/v1/accounting-entries/{$entryB->id}")->getStatusCode())->toBeIn([403, 404]);

    expect(Zone::withoutGlobalScopes()->find($zoneB->id)?->name)->toBe('Zona Privada B');
});

test('RBAC bloquea con 403 a rol read_only en endpoints de escritura de facturación, caja y etiquetas', function () {
    $company = Company::factory()->create(['activo' => true]);
    $readOnlyRole = createRoleWithPermissions('read_only', [
        'clients.read',
        'appointments.read',
        'invoices.read',
        'reports.read',
    ]);

    $readOnlyUser = User::factory()->create([
        'email' => 'readonly@petflow.test',
        'company_id' => $company->id,
        'role_id' => $readOnlyRole->id,
        'active' => true,
    ]);

    Sanctum::actingAs($readOnlyUser, ['clients.read', 'appointments.read', 'invoices.read', 'reports.read']);

    expect($this->postJson('/api/v1/invoices', ['company_id' => $company->id])->getStatusCode())->toBe(403);
    expect($this->postJson('/api/v1/cash-sessions/open', ['company_id' => $company->id, 'opening_amount' => 100])->getStatusCode())->toBe(403);
    expect($this->postJson('/api/v1/entity-tags', ['name' => 'VIP', 'entity_type' => 'client'])->getStatusCode())->toBe(403);
});

test('CashSessionController::close recalcula expected_cash en servidor y CashMovementController bloquea sesiones cerradas', function () {
    $company = Company::factory()->create(['activo' => true]);
    $branch = createCompanyBranch($company);
    $role = createRoleWithPermissions('company_admin', ['*']);

    $user = User::factory()->create([
        'email' => 'cashier@petflow.test',
        'company_id' => $company->id,
        'role_id' => $role->id,
        'active' => true,
    ]);

    Sanctum::actingAs($user, ['*']);

    // 1. Abrir caja con S/ 100
    $openResp = $this->postJson('/api/v1/cash-sessions/open', [
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'opening_amount' => 100.00,
    ]);
    expect($openResp->getStatusCode())->toBe(201);
    $sessionId = (int) $openResp->json('data.id');

    // 2. Registrar ingreso S/ 80 y egreso S/ 30 -> esperado real = 100 + 80 - 30 = 150
    CashMovement::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'cash_session_id' => $sessionId,
        'user_id' => $user->id,
        'type' => 'INCOME',
        'amount' => 80.00,
        'payment_method' => 'efectivo',
        'description' => 'Cobro baño',
        'movement_date' => now(),
    ]);
    CashMovement::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'cash_session_id' => $sessionId,
        'user_id' => $user->id,
        'type' => 'EXPENSE',
        'amount' => 30.00,
        'payment_method' => 'efectivo',
        'description' => 'Compra insumos',
        'movement_date' => now(),
    ]);

    // 3. Intentar cerrar manipulando expected_cash = 9999 en el payload -> el servidor debe ignorarlo y calcular 150
    $closeResp = $this->postJson("/api/v1/cash-sessions/{$sessionId}/close", [
        'closing_amount' => 145.00,
        'expected_cash' => 9999.00,
    ]);
    expect($closeResp->getStatusCode())->toBe(200);
    expect((float) $closeResp->json('data.expected_cash'))->toBe(150.0);
    expect((float) $closeResp->json('data.difference'))->toBe(-5.0);

    // 4. Intentar insertar un nuevo movimiento sobre la sesión ya CLOSED -> debe rechazarse (422)
    $afterCloseResp = $this->postJson('/api/v1/cash-movements', [
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'cash_session_id' => $sessionId,
        'type' => 'INCOME',
        'amount' => 25.00,
        'payment_method' => 'efectivo',
        'description' => 'Movimiento extemporáneo',
    ]);
    expect($afterCloseResp->getStatusCode())->toBe(422);
});
