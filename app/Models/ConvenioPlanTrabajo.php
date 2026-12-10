<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ConvenioPlanTrabajo extends Model
{
    use SoftDeletes;

    protected $table = 'convenios_planes_trabajo';

    protected $fillable = [
        'tipo', 'parte', 'tipo_capacitacion', 'actividad_id', 'fecha', 'hora',
        'tema', 'pautas', 'modalidad', 'direccion', 'descripcion', 'medio', 'enlace', 'user_id',
    ];

    public function compromiso(): BelongsTo
    {
        return $this->belongsTo(ConvenioCompromiso::class, 'compromiso_id');
    }

    public function actividad(): BelongsTo
    {
        return $this->belongsTo(ActividadPnte::class, 'actividad_id')->withTrashed();
    }

    public function evidencias(): HasMany
    {
        return $this->hasMany(ConvenioPlanEvidencia::class, 'plan_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
