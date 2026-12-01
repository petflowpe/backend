<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SignedConsent extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'consent_template_id',
        'folio',
        'public_token',
        'client_id',
        'pet_id',
        'appointment_id',
        'issued_by',
        'professional_name',
        'title',
        'procedure_name',
        'rendered_content',
        'status',
        'signer_name',
        'signer_document',
        'signature_data',
        'signed_at',
        'signed_ip',
        'signed_user_agent',
        'signed_channel',
    ];

    protected $casts = [
        'signed_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(ConsentTemplate::class, 'consent_template_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function pet(): BelongsTo
    {
        return $this->belongsTo(Pet::class);
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }
}
