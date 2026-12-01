<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EntityTag extends Model
{
    use BelongsToCompany;

    public const ALLOWED_ENTITY_TYPES = [
        'pet',
        'client',
        'appointment',
        'service',
        'internal',
    ];

    public const ALL_VISIBILITY = [
        'record',
        'agenda',
        'queue',
        'attention',
        'sale',
        'search',
        'lists',
        'whatsapp',
    ];

    protected $fillable = [
        'company_id',
        'name',
        'entity_type',
        'color',
        'icon',
        'behavior',
        'visibility',
        'instruction',
        'assign_permission',
        'sort_order',
    ];

    protected $casts = [
        'visibility' => 'array',
        'sort_order' => 'integer',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(EntityTagAssignment::class, 'entity_tag_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(EntityTagLog::class, 'entity_tag_id');
    }

    /**
     * Lista sugerida inicial por clínica (crea defaults por cada tipo que aún no tenga etiquetas).
     */
    public static function seedDefaultsForCompany(int $companyId): void
    {
        $existingTypes = static::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->distinct()
            ->pluck('entity_type')
            ->all();

        $allVis = self::ALL_VISIBILITY;

        $defaults = [
            // Mascotas (8)
            [
                'entity_type' => 'pet',
                'name' => 'Muerde',
                'color' => 'red',
                'icon' => 'zap',
                'behavior' => 'alert_on_open',
                'instruction' => 'Ponerle bozal antes de sacarlo de la jaula.',
                'assign_permission' => 'all',
                'sort_order' => 1,
            ],
            [
                'entity_type' => 'pet',
                'name' => 'Bozal obligatorio',
                'color' => 'red',
                'icon' => 'shield',
                'behavior' => 'alert_on_open',
                'instruction' => 'Bozal durante todo el baño y el corte.',
                'assign_permission' => 'all',
                'sort_order' => 2,
            ],
            [
                'entity_type' => 'pet',
                'name' => 'Agresivo con perros',
                'color' => 'orange',
                'icon' => 'alert-triangle',
                'behavior' => 'show_only',
                'instruction' => 'No dejarlo en jaula compartida ni en la sala con otros perros.',
                'assign_permission' => 'all',
                'sort_order' => 3,
            ],
            [
                'entity_type' => 'pet',
                'name' => 'Nervioso',
                'color' => 'amber',
                'icon' => 'heart-pulse',
                'behavior' => 'show_only',
                'instruction' => 'Trabajar despacio, con pausas si jadea.',
                'assign_permission' => 'all',
                'sort_order' => 4,
            ],
            [
                'entity_type' => 'pet',
                'name' => 'No tocar patas',
                'color' => 'blue',
                'icon' => 'hand',
                'behavior' => 'show_only',
                'instruction' => null,
                'assign_permission' => 'all',
                'sort_order' => 5,
            ],
            [
                'entity_type' => 'pet',
                'name' => 'Piel sensible',
                'color' => 'teal',
                'icon' => 'bath',
                'behavior' => 'show_only',
                'instruction' => 'Champú hipoalergénico y agua tibia.',
                'assign_permission' => 'all',
                'sort_order' => 6,
            ],
            [
                'entity_type' => 'pet',
                'name' => 'Requiere 2 personas',
                'color' => 'indigo',
                'icon' => 'users',
                'behavior' => 'show_only',
                'instruction' => 'Agendar cuando haya dos groomers libres.',
                'assign_permission' => 'all',
                'sort_order' => 7,
            ],
            [
                'entity_type' => 'pet',
                'name' => 'Senior',
                'color' => 'slate',
                'icon' => 'clock',
                'behavior' => 'show_only',
                'instruction' => null,
                'assign_permission' => 'all',
                'sort_order' => 8,
            ],

            // Clientes (9)
            [
                'entity_type' => 'client',
                'name' => 'No agendar',
                'color' => 'slate',
                'icon' => 'ban',
                'behavior' => 'block_booking',
                'instruction' => 'Vetado por la clínica. Hablar con administración.',
                'assign_permission' => 'all',
                'sort_order' => 1,
            ],
            [
                'entity_type' => 'client',
                'name' => 'Moroso',
                'color' => 'red',
                'icon' => 'banknote',
                'behavior' => 'alert_on_open',
                'instruction' => 'Cobrar antes de entregar la mascota.',
                'assign_permission' => 'all',
                'sort_order' => 2,
            ],
            [
                'entity_type' => 'client',
                'name' => 'Problemático',
                'color' => 'orange',
                'icon' => 'frown',
                'behavior' => 'alert_on_open',
                'instruction' => 'Ha tenido reclamos: que lo atienda la administradora.',
                'assign_permission' => 'all',
                'sort_order' => 3,
            ],
            [
                'entity_type' => 'client',
                'name' => 'Pago adelantado',
                'color' => 'amber',
                'icon' => 'credit-card',
                'behavior' => 'alert_on_open',
                'instruction' => 'Pedir el pago al dejar la mascota.',
                'assign_permission' => 'all',
                'sort_order' => 4,
            ],
            [
                'entity_type' => 'client',
                'name' => 'Influencer',
                'color' => 'pink',
                'icon' => 'megaphone',
                'behavior' => 'alert_on_open',
                'instruction' => 'Influencer, revisar términos y condiciones por MKT',
                'assign_permission' => 'config_only',
                'sort_order' => 5,
            ],
            [
                'entity_type' => 'client',
                'name' => 'VIP',
                'color' => 'purple',
                'icon' => 'star',
                'behavior' => 'show_only',
                'instruction' => 'Trato preferente; ofrecerle recojo.',
                'assign_permission' => 'config_only',
                'sort_order' => 6,
            ],
            [
                'entity_type' => 'client',
                'name' => 'Prefiere WhatsApp',
                'color' => 'green',
                'icon' => 'message-circle',
                'behavior' => 'show_only',
                'instruction' => 'No llamar; escribirle por WhatsApp.',
                'assign_permission' => 'all',
                'sort_order' => 7,
            ],
            [
                'entity_type' => 'client',
                'name' => 'Amigos y Familiares',
                'color' => 'blue',
                'icon' => 'users',
                'behavior' => 'show_only',
                'instruction' => 'Amigos y Familiares. Confirmación previa por Auditoría.',
                'assign_permission' => 'config_only',
                'sort_order' => 8,
            ],
            [
                'entity_type' => 'client',
                'name' => 'Colaboradores',
                'color' => 'teal',
                'icon' => 'gem',
                'behavior' => 'show_only',
                'instruction' => 'Exclusivos para empleados. Confirmación previa por Auditoría.',
                'assign_permission' => 'config_only',
                'sort_order' => 9,
            ],
            // Citas (4)
            [
                'entity_type' => 'appointment',
                'name' => 'Urgente',
                'color' => 'red',
                'icon' => 'zap',
                'behavior' => 'alert_on_open',
                'instruction' => 'Priorizar atención y llegada puntual.',
                'assign_permission' => 'all',
                'sort_order' => 1,
            ],
            [
                'entity_type' => 'appointment',
                'name' => 'Primera visita',
                'color' => 'blue',
                'icon' => 'star',
                'behavior' => 'show_only',
                'instruction' => 'Dar bienvenida, explicar el servicio y confirmar ficha completa.',
                'assign_permission' => 'all',
                'sort_order' => 2,
            ],
            [
                'entity_type' => 'appointment',
                'name' => 'Seguimiento',
                'color' => 'teal',
                'icon' => 'clock',
                'behavior' => 'show_only',
                'instruction' => 'Verificar evolución o satisfacción del servicio anterior.',
                'assign_permission' => 'all',
                'sort_order' => 3,
            ],
            [
                'entity_type' => 'appointment',
                'name' => 'Reprogramada',
                'color' => 'amber',
                'icon' => 'flag',
                'behavior' => 'show_only',
                'instruction' => 'Confirmar horario definitivo 2 horas antes.',
                'assign_permission' => 'all',
                'sort_order' => 4,
            ],
            // Servicios (4)
            [
                'entity_type' => 'service',
                'name' => 'Premium',
                'color' => 'purple',
                'icon' => 'gem',
                'behavior' => 'show_only',
                'instruction' => 'Incluye productos hipoalergénicos y acabado especial.',
                'assign_permission' => 'config_only',
                'sort_order' => 1,
            ],
            [
                'entity_type' => 'service',
                'name' => 'Paquete',
                'color' => 'indigo',
                'icon' => 'scissors',
                'behavior' => 'show_only',
                'instruction' => 'Servicio incluido en combo o paquete mensual.',
                'assign_permission' => 'all',
                'sort_order' => 2,
            ],
            [
                'entity_type' => 'service',
                'name' => 'Promoción',
                'color' => 'green',
                'icon' => 'megaphone',
                'behavior' => 'show_only',
                'instruction' => 'Aplica tarifa promocional vigente.',
                'assign_permission' => 'config_only',
                'sort_order' => 3,
            ],
            [
                'entity_type' => 'service',
                'name' => 'Baño medicado',
                'color' => 'teal',
                'icon' => 'bath',
                'behavior' => 'alert_on_open',
                'instruction' => 'Verificar shampoo recetado y tiempo de reposo.',
                'assign_permission' => 'all',
                'sort_order' => 4,
            ],
            // Internas (4)
            [
                'entity_type' => 'internal',
                'name' => 'Revisión pendiente',
                'color' => 'amber',
                'icon' => 'clock',
                'behavior' => 'show_only',
                'instruction' => 'Pendiente de validación por supervisión o administración.',
                'assign_permission' => 'all',
                'sort_order' => 1,
            ],
            [
                'entity_type' => 'internal',
                'name' => 'Escalar a gerencia',
                'color' => 'red',
                'icon' => 'alert-triangle',
                'behavior' => 'alert_on_open',
                'instruction' => 'Requiere atención directa del administrador o jefe de operaciones.',
                'assign_permission' => 'all',
                'sort_order' => 2,
            ],
            [
                'entity_type' => 'internal',
                'name' => 'Documentación incompleta',
                'color' => 'orange',
                'icon' => 'flag',
                'behavior' => 'show_only',
                'instruction' => 'Falta DNI, consentimiento firmado o carnet de vacunas.',
                'assign_permission' => 'all',
                'sort_order' => 3,
            ],
            [
                'entity_type' => 'internal',
                'name' => 'Solo uso interno',
                'color' => 'slate',
                'icon' => 'eye-off',
                'behavior' => 'show_only',
                'instruction' => 'Nota interna del equipo, no compartir con el cliente.',
                'assign_permission' => 'all',
                'sort_order' => 4,
            ],
        ];

        foreach ($defaults as $row) {
            if (in_array($row['entity_type'], $existingTypes, true)) {
                continue;
            }
            static::withoutGlobalScopes()->create(array_merge($row, [
                'company_id' => $companyId,
                'visibility' => $allVis,
            ]));
        }
    }
}
