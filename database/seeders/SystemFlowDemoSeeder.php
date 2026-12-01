<?php

namespace Database\Seeders;

use App\Models\Appointment;
use App\Models\Area;
use App\Models\Branch;
use App\Models\CashMovement;
use App\Models\CashSession;
use App\Models\Client;
use App\Models\Company;
use App\Models\MedicalRecord;
use App\Models\Payment;
use App\Models\Pet;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Datos de flujo para probar caja, citas, cobros, compras e historial médico.
 *
 * php artisan db:seed --class=SystemFlowDemoSeeder
 */
class SystemFlowDemoSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::first();
        if (! $company) {
            $this->command?->error('SystemFlowDemoSeeder: no hay empresa. Corre DemoDataSeeder primero.');

            return;
        }

        $branch = Branch::where('company_id', $company->id)->first();
        $user = User::where('company_id', $company->id)->orderBy('id')->first()
            ?? User::orderBy('id')->first();
        $vehicle = Vehicle::where('company_id', $company->id)->where('activo', true)->first();
        $clients = Client::where('company_id', $company->id)->with('pets')->limit(6)->get();
        $serviceId = null;
        if (class_exists(\App\Models\Service::class) && Schema::hasTable('services')) {
            $serviceId = \App\Models\Service::query()
                ->when(Schema::hasColumn('services', 'company_id'), fn ($q) => $q->where('company_id', $company->id))
                ->value('id');
        }
        $product = Product::where('company_id', $company->id)
            ->where(function ($q) {
                $q->where('item_type', 'PRODUCTO')->orWhereNull('item_type');
            })
            ->first();
        $supplier = Supplier::where('company_id', $company->id)->first() ?? Supplier::first();
        $area = Area::where('company_id', $company->id)->first() ?? Area::first();

        if (! $branch || ! $user || $clients->isEmpty()) {
            $this->command?->warn('SystemFlowDemoSeeder: faltan sucursal/usuario/clientes.');

            return;
        }

        $today = now()->toDateString();
        $marker = 'system_flow_demo';

        // 1) Limpiar sesiones OPEN zombies y dejar UNA sesión abierta de hoy
        CashSession::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('status', 'OPEN')
            ->whereNull('vehicle_id')
            ->get()
            ->each(function (CashSession $s) {
                $s->update([
                    'status' => 'CLOSED',
                    'closed_at' => now(),
                    'closing_amount' => $s->opening_amount,
                    'expected_cash' => $s->opening_amount,
                    'difference' => 0,
                    'notes' => trim(($s->notes ? $s->notes.' | ' : '').'Cerrada por SystemFlowDemoSeeder'),
                ]);
            });

        $session = CashSession::create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'vehicle_id' => null,
            'user_id' => $user->id,
            'opening_amount' => 200,
            'opened_at' => now()->startOfDay()->addHours(8),
            'status' => 'OPEN',
            'notes' => $marker.' — caja del día',
        ]);

        // 2) Citas del día en distintos estados para probar cobro/facturación
        $scenarios = [
            ['status' => 'Completada', 'payment_status' => 'Pendiente', 'method' => null, 'total' => 80, 'time' => '09:00', 'name' => 'Baño Completo', 'category' => 'Peluquería'],
            ['status' => 'Completada', 'payment_status' => 'Parcial', 'method' => 'Efectivo', 'total' => 120, 'paid' => 50, 'time' => '10:30', 'name' => 'Consulta + Vacuna', 'category' => 'MovilVet'],
            ['status' => 'Completada', 'payment_status' => 'Pagado', 'method' => 'Yape', 'total' => 65, 'paid' => 65, 'time' => '12:00', 'name' => 'Corte Estética', 'category' => 'Peluquería'],
            ['status' => 'Completada', 'payment_status' => 'Pagado', 'method' => 'Efectivo', 'total' => 90, 'paid' => 90, 'time' => '13:30', 'name' => 'Baño Premium', 'category' => 'Peluquería'],
            ['status' => 'En Proceso', 'payment_status' => 'Pendiente', 'method' => null, 'total' => 70, 'time' => '15:00', 'name' => 'Consulta Domiciliaria', 'category' => 'MovilVet'],
            ['status' => 'Confirmada', 'payment_status' => 'Pendiente', 'method' => null, 'total' => 55, 'time' => '16:30', 'name' => 'Baño Express', 'category' => 'Peluquería'],
        ];

        $createdAppts = 0;
        $createdPayments = 0;

        foreach ($scenarios as $i => $scenario) {
            $client = $clients[$i % $clients->count()];
            $pet = $client->pets->first() ?? Pet::where('client_id', $client->id)->first();
            if (! $pet) {
                continue;
            }

            $apt = Appointment::updateOrCreate(
                [
                    'company_id' => $company->id,
                    'client_id' => $client->id,
                    'pet_id' => $pet->id,
                    'date' => $today,
                    'time' => $scenario['time'],
                    'booking_source' => $marker,
                ],
                [
                    'tracking_code' => 'FLOW-'.Str::upper(Str::random(6)),
                    'branch_id' => $branch->id,
                    'vehicle_id' => $vehicle?->id,
                    'user_id' => $user->id,
                    'service_id' => $serviceId,
                    'service_name' => $scenario['name'],
                    'service_category' => $scenario['category'],
                    'service_type' => $scenario['category'] === 'MovilVet' ? 'Consulta' : 'Peluquería',
                    'duration' => 60,
                    'address' => $client->direccion ?: 'Av. Demo 123',
                    'district' => $client->distrito ?: 'Miraflores',
                    'province' => $client->provincia ?: 'Lima',
                    'department' => $client->departamento ?: 'Lima',
                    'status' => $scenario['status'],
                    'price' => $scenario['total'],
                    'total' => $scenario['total'],
                    'payment_status' => $scenario['payment_status'],
                    'payment_method' => $scenario['method'],
                    'notes' => $marker,
                    'completed_at' => in_array($scenario['status'], ['Completada'], true) ? now() : null,
                ]
            );
            $createdAppts++;

            $paid = (float) ($scenario['paid'] ?? 0);
            if ($paid > 0) {
                Payment::updateOrCreate(
                    [
                        'company_id' => $company->id,
                        'appointment_id' => $apt->id,
                        'reference' => $marker.'-pay-'.$apt->id,
                    ],
                    [
                        'branch_id' => $branch->id,
                        'user_id' => $user->id,
                        'cash_session_id' => $session->id,
                        'amount' => $paid,
                        'fee' => 0,
                        'net_amount' => $paid,
                        'currency' => 'PEN',
                        'method' => $scenario['method'] ?? 'Efectivo',
                        'gateway' => 'manual',
                        'status' => 'completed',
                        'paid_at' => now()->subHours(3 - $i),
                        'notes' => $marker,
                    ]
                );
                $createdPayments++;

                if (($scenario['method'] ?? '') === 'Efectivo') {
                    CashMovement::updateOrCreate(
                        [
                            'company_id' => $company->id,
                            'cash_session_id' => $session->id,
                            'appointment_id' => $apt->id,
                            'type' => 'INCOME',
                            'reference' => $marker.'-in-'.$apt->id,
                        ],
                        [
                            'branch_id' => $branch->id,
                            'vehicle_id' => $vehicle?->id,
                            'user_id' => $user->id,
                            'amount' => $paid,
                            'description' => 'Cobro cita #'.$apt->id.' — '.$scenario['name'],
                            'payment_method' => 'Efectivo',
                            'movement_date' => now()->subHours(3 - $i),
                        ]
                    );
                }
            }

            // Historial médico en 2 citas completadas
            if ($scenario['status'] === 'Completada' && $i < 2) {
                MedicalRecord::updateOrCreate(
                    [
                        'company_id' => $company->id,
                        'pet_id' => $pet->id,
                        'appointment_id' => $apt->id,
                        'title' => 'Control demo '.$scenario['name'],
                    ],
                    [
                        'client_id' => $client->id,
                        'user_id' => $user->id,
                        'date' => $today,
                        'type' => 'Consulta',
                        'description' => 'Registro de prueba para flujo clínico',
                        'diagnosis' => 'Saludable (demo)',
                        'treatment' => 'Observación',
                        'weight' => 12.5 + $i,
                        'temperature' => 38.5,
                        'notes' => $marker,
                    ]
                );
            }
        }

        // 3) Gasto de caja para probar egresos en cierre
        CashMovement::updateOrCreate(
            [
                'company_id' => $company->id,
                'cash_session_id' => $session->id,
                'type' => 'EXPENSE',
                'reference' => $marker.'-fuel',
            ],
            [
                'branch_id' => $branch->id,
                'vehicle_id' => $vehicle?->id,
                'user_id' => $user->id,
                'amount' => 25.50,
                'description' => 'Combustible móvil (demo)',
                'payment_method' => 'Efectivo',
                'movement_date' => now()->subHours(1),
            ]
        );

        // 4) Orden de compra demo (si hay proveedor/producto)
        $poCreated = false;
        if ($supplier && $product && class_exists(PurchaseOrder::class)) {
            $attrs = [
                'company_id' => $company->id,
                'supplier_id' => $supplier->id,
                'order_number' => 'OC-DEMO-'.now()->format('Ymd'),
                'order_date' => $today,
                'delivery_date' => now()->addDays(3)->toDateString(),
                'status' => 'pending',
                'approval_status' => 'approved',
                'approved_by' => $user->id,
                'approved_at' => now(),
                'subtotal' => 100,
                'igv_rate' => 18,
                'igv_amount' => 18,
                'total' => 118,
                'prices_include_igv' => false,
                'payment_status' => 'pending',
                'notes' => $marker,
                'created_by' => $user->id,
            ];
            if ($area && Schema::hasColumn('purchase_orders', 'default_area_id')) {
                $attrs['default_area_id'] = $area->id;
            }

            $po = PurchaseOrder::updateOrCreate(
                [
                    'company_id' => $company->id,
                    'order_number' => $attrs['order_number'],
                ],
                $attrs
            );

            if (class_exists(PurchaseOrderItem::class) && Schema::hasTable('purchase_order_items')) {
                PurchaseOrderItem::updateOrCreate(
                    [
                        'purchase_order_id' => $po->id,
                        'product_id' => $product->id,
                    ],
                    [
                        'quantity' => 10,
                        'quantity_received' => 0,
                        'unit_cost' => 10,
                        'total_cost' => 100,
                    ]
                );
            }
            $poCreated = true;
        }

        $this->command?->info('SystemFlowDemoSeeder OK');
        $this->command?->info("- Caja OPEN #{$session->id} (fondo S/ 200)");
        $this->command?->info("- Citas hoy: {$createdAppts} | Pagos: {$createdPayments}");
        $this->command?->info('- Gasto demo: S/ 25.50 combustible');
        $this->command?->info('- OC demo: '.($poCreated ? 'sí' : 'no'));
        $this->command?->info('Login sugerido: admin@sunatapi.com / admin123456');
        $this->command?->info('Prueba: Caja → cobros pendientes → cerrar turno con monto contado');
    }
}
