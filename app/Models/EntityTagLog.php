<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EntityTagLog extends Model
{
    use BelongsToCompany;

    public $timestamps = false;

    protected $fillable = [
        'company_id',
        'entity_tag_id',
        'tag_name',
        'tag_color',
        'tag_icon',
        'entity_type',
        'entity_id',
        'action',
        'user_id',
        'user_name',
        'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    public function tag(): BelongsTo
    {
        return $this->belongsTo(EntityTag::class, 'entity_tag_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
