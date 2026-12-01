<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ConsentTemplate extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'name',
        'category',
        'description',
        'content',
        'is_active',
        'requires_procedure',
        'sort_order',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'requires_procedure' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function signedConsents(): HasMany
    {
        return $this->hasMany(SignedConsent::class, 'consent_template_id');
    }

    public static function seedDefaultsForCompany(int $companyId): void
    {
        $exists = static::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->exists();

        if ($exists) {
            return;
        }

        $defaults = [
            [
                'name' => 'Consentimiento de Grooming Estándar',
                'category' => 'grooming',
                'description' => 'Autorización general para baño, corte, deslanado y estética móvil.',
                'requires_procedure' => false,
                'sort_order' => 1,
                'content' => "Yo, {{cliente.nombre}}, identificado(a) con documento {{cliente.documento}}, en calidad de propietario(a) o responsable de la mascota {{mascota.nombre}} ({{mascota.especie}} - {{mascota.raza}}), autorizo a {{empresa.nombre}} a realizar los servicios de baño, corte y estética solicitados el día {{fecha}} a las {{hora}}.\n\nDeclaro que:\n1. Mi mascota cuenta con sus vacunas y desparasitaciones al día.\n2. He informado sobre cualquier condición médica, alergia, sensibilidad en la piel o comportamiento nervioso/agresivo.\n3. En caso de nudos severos (manto apelmazado), autorizo el rasurado sanitario para evitar dolor o lesiones en la piel.\n4. Comprendo que el equipo trabaja con protocolos de bienestar animal y puede detener el servicio si la mascota presenta estrés extremo.\n\nProfesional a cargo: {{profesional}}.",
            ],
            [
                'name' => 'Autorización de Manejo Especial / Uso de Bozal',
                'category' => 'behavior',
                'description' => 'Para mascotas nerviosas, reactivas o con historial de mordida.',
                'requires_procedure' => false,
                'sort_order' => 2,
                'content' => "Yo, {{cliente.nombre}} (Doc. {{cliente.documento}}), autorizo expresamente al personal de {{empresa.nombre}} a utilizar medidas de seguridad preventiva (como bozal suave, sujeción asistida y pausas de descanso) durante la atención de mi mascota {{mascota.nombre}} ({{mascota.raza}}) el día {{fecha}}.\n\nEntiendo que estas medidas tienen como único objetivo proteger la integridad física tanto de mi mascota como del equipo de grooming.\n\nAtiende: {{profesional}}.",
            ],
            [
                'name' => 'Consentimiento de Baño Medicado / Tratamiento Dermatológico',
                'category' => 'medical',
                'description' => 'Autorización para uso de shampoos medicados o productos recetados.',
                'requires_procedure' => true,
                'sort_order' => 3,
                'content' => "Yo, {{cliente.nombre}} (Doc. {{cliente.documento}}), autorizo a {{empresa.nombre}} a aplicar el procedimiento «{{procedimiento}}» en mi mascota {{mascota.nombre}} ({{mascota.especie}} - {{mascota.raza}}) el día {{fecha}}.\n\nDeclaro que el producto/tratamiento fue indicado o aprobado por un médico veterinario y libero al equipo de grooming de reacciones adversas propias de la condición dermatológica preexistente.\n\nResponsable de atención: {{profesional}}.",
            ],
            [
                'name' => 'Consentimiento de Sedación / Procedimiento Clínico',
                'category' => 'anesthesia',
                'description' => 'Autorización informada para procedimientos que requieran sedación o anestesia.',
                'requires_procedure' => true,
                'sort_order' => 4,
                'content' => "Yo, {{cliente.nombre}} (Doc. {{cliente.documento}}), tutor(a) de {{mascota.nombre}} ({{mascota.especie}}, {{mascota.raza}}), autorizo al equipo veterinario de {{empresa.nombre}} a realizar el procedimiento: {{procedimiento}}, el día {{fecha}}.\n\nDeclaro que se me han explicado los beneficios, cuidados previos y riesgos inherentes a la sedación/anestesia, y autorizo las maniobras de emergencia que el médico considere necesarias para salvaguardar la vida de mi mascota.\n\nMédico / Profesional: {{profesional}}.",
            ],
            [
                'name' => 'Autorización de Entrega / Atención a Terceros',
                'category' => 'third_party',
                'description' => 'Cuando otra persona entrega o recibe la mascota en nombre del propietario.',
                'requires_procedure' => false,
                'sort_order' => 5,
                'content' => "Yo, {{cliente.nombre}} (Doc. {{cliente.documento}}, Tel. {{cliente.telefono}}), autorizo a {{empresa.nombre}} a recibir, atender y entregar a mi mascota {{mascota.nombre}} ({{mascota.raza}}) en el domicilio registrado el día {{fecha}}, a través de la persona autorizada presente en el lugar.\n\nAcepto los términos del servicio solicitado y el monto acordado.",
            ],
        ];

        foreach ($defaults as $row) {
            static::withoutGlobalScopes()->create(array_merge($row, [
                'company_id' => $companyId,
                'is_active' => true,
            ]));
        }
    }
}
