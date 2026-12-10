<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ConvenioPlanEvidencia extends Model
{
    use SoftDeletes;

    protected $table = 'convenios_plan_evidencias';

    protected $fillable = ['nombre_original', 'ruta', 'mime', 'tamano', 'user_id'];

    protected $hidden = ['ruta'];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(ConvenioPlanTrabajo::class, 'plan_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
