<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Convierte company_configurations.config_type de ENUM cerrado a VARCHAR(80)
 * para soportar secciones adicionales (accounting_settings, notification_settings,
 * calendar_settings, service_endpoints, etc.) tanto en MySQL como en SQLite.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('company_configurations')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'mysql') {
            DB::statement('ALTER TABLE company_configurations MODIFY COLUMN config_type VARCHAR(80) NOT NULL');
            return;
        }

        // En SQLite, change() reconstruye la tabla removiendo el CHECK del ENUM original.
        Schema::table('company_configurations', function (Blueprint $table) {
            $table->string('config_type', 80)->change();
        });
    }

    public function down(): void
    {
        // Reversible de forma no destructiva: mantener VARCHAR(80) para no truncar secciones nuevas.
    }
};
