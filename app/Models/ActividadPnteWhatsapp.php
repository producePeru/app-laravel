<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActividadPnteWhatsapp extends Model
{
    use HasFactory;

    public const CREATED_AT = 'created';

    public const UPDATED_AT = 'updated';

    protected $table = 'actividad_pnte_whatsapp';

    protected $fillable = [
        'url',
        'slug_actividad_pnte',
    ];

    public function actividad(): BelongsTo
    {
        return $this->belongsTo(ActividadPnte::class, 'slug_actividad_pnte', 'slug');
    }
}
