<?php

namespace App\Http\Controllers\Pnte;

use App\Http\Controllers\Controller;
use App\Models\ActividadPnte;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Throwable;

class ActividadesUgoComprasMyPeruController extends Controller
{
    public function storeUgoCompras(Request $request)
    {
        return 'hiiiii';
        $validated = $request->validate([
            'unidad' => 'required|integer|in:1,2,3,4,5',

            'horario' => 'required|array|min:1',
            'horario.*.id' => 'required',
            'horario.*.fecha' => 'required|date_format:Y-m-d',
            'horario.*.horaInicio' => 'required|string',
            'horario.*.horaFin' => 'required|string',

            'tipo_actividad_id' => 'required|exists:tipo_actividad,id',
            'nombre_actividad_id' => 'required|exists:nombre_actividad,id',

            'tema' => 'nullable|string',

            'region' => 'required|exists:cities,id',
            'provincia' => 'required|exists:provinces,id',
            'distrito' => 'required|exists:districts,id',

            'lugar' => 'nullable|string|max:255',

            'entidad_organizadora' => 'nullable|string|max:255',
            'entidad_aliada' => 'nullable|string|max:255',

            'representante_id' => 'nullable|exists:users,id',

            'requiere_pasaje' => 'required|boolean',
            'monto_gasto' => 'nullable|max:255',

            'mypes_beneficiadas' => 'nullable|integer|min:0',

            'modalidad_id' => 'nullable|exists:modalities,id',
            'link' => 'nullable|string',

            'componente_id' => 'nullable',
            'trainer_id' => 'nullable|exists:pp_capacitadores,id',
        ]);

        $validated['representante_id'] = $validated['representante_id'] ?? Auth::id();

        $fechasExtraidas = collect($validated['horario'])->pluck('fecha')->unique()->toArray();
        $validated['fechas'] = array_values($fechasExtraidas);

        $fechaMinima = collect($validated['fechas'])
            ->map(fn ($f) => Carbon::parse($f))
            ->sortBy(fn ($d) => $d->timestamp)
            ->first();

        $validated['mes'] = (int) $fechaMinima->format('n');
        $validated['cantidad_dias'] = count($validated['fechas']);

        try {
            $actividad = DB::transaction(function () use ($validated) {
                $validated['slug'] = $this->generateUniqueSlug($validated);
                $validated['registrado_por_id'] = Auth::id();

                return ActividadPnte::create($validated);
            });

            $actividad->load('representante');

            return response()->json([
                'status' => 200,
                'message' => 'Actividad registrada correctamente.',
                'data' => $actividad->fresh()->load([
                    'tipoActividad',
                    'nombreActividad',
                    'regionRel',
                    'provinciaRel',
                    'distritoRel',
                    'representante',
                    'modalidad',
                ]),
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al registrar la actividad.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
