<?php

namespace App\Http\Controllers\ComprasMyPeru;

use App\Http\Controllers\Controller;
use App\Models\ActividadPnte;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class ReactivaSectorTextilController extends Controller
{
    public function eventsCalendarReactivaSectores(Request $request): JsonResponse
    {
        $user = auth()->user();

        $start = $request->input('start');
        $end = $request->input('end');

        $query = ActividadPnte::with([
            'tipoActividad:id,name',
            'nombreActividad:id,name',
            'regionRel:id,name',
            'provinciaRel:id,name',
            'distritoRel:id,name',
            'representante:id,name,lastname,middlename',
            'modalidad:id,name',
            'tainnerPp093:id,nombres_apellidos',
        ])
            ->select([
                'id',
                'unidad',
                'mes',
                'fechas',
                'cantidad_dias',
                'tipo_actividad_id',
                'nombre_actividad_id',
                'tema',
                'region',
                'provincia',
                'distrito',
                'lugar',
                'descripcion',
                'entidad_organizadora',
                'entidad_aliada',
                'representante_id',
                'requiere_pasaje',
                'monto_gasto',
                'mypes_beneficiadas',
                'modalidad_id',
                'total_participantes',
                'total_asesorias',
                'total_formalizaciones',
                'slug',
                'cancelado',
                'cancelado_por_id',
                'reprogramado',
                'reprogramado_por_id',
                'registrado_por_id',
                'actualizado_por_id',
                'horario',
                'activo',
                'link',
                'componente_id',
                'trainer_id',
                'tipo_mercado',
                'tipo_gestion',
                'eliminar',
                'prendido',
                'created_at',
            ])

            // ✅ FILTRO POR ROL
            ->when(in_array($user->rol, [1, 3]), function ($q) {
                // sin restricción
            })
            ->when($user->rol == 2, function ($q) use ($user) {
                $q->where('representante_id', $user->id);
            })
            ->when(! in_array($user->rol, [1, 2, 3]), function ($q) {
                $q->whereRaw('1 = 0');
            })

            // ✅ FILTROS FIJOS PARA CALENDARIO COMPRAS MYPERÚ
            ->where('unidad', 1)
            ->where('tipo_actividad_id', 1)
            ->whereIn('nombre_actividad_id', [25, 26, 27, 28, 29]);

        // ✅ OBTENER TODOS Y FILTRAR POR RANGO EN PHP
        $startDate = $start ? \Carbon\Carbon::parse($start)->startOfDay() : null;
        $endDate = $end ? \Carbon\Carbon::parse($end)->endOfDay() : null;

        $actividades = $query->get()->filter(function ($actividad) use ($startDate, $endDate) {
            if (! $startDate || ! $endDate) {
                return true;
            }

            $fechasRaw = $actividad->fechas;
            $fechas = is_string($fechasRaw) ? (json_decode($fechasRaw, true) ?? []) : (is_array($fechasRaw) ? $fechasRaw : []);

            foreach ($fechas as $f) {
                try {
                    $fecha = \Carbon\Carbon::parse($f);
                    if ($fecha->gte($startDate) && $fecha->lte($endDate)) {
                        return true;
                    }
                } catch (\Exception $e) {
                    continue;
                }
            }

            return false;
        })->values();

        // Convertir eliminar y prendido: 1/0 → true/false
        $actividades->each(function ($actividad) {
            $actividad->eliminar = $actividad->eliminar === 1;
            $actividad->formulario_registro = $actividad->prendido == 1;
        });

        return response()->json([
            'status' => 200,
            'message' => 'Eventos de calendario Compras MYPERÚ obtenidos correctamente.',
            'data' => $actividades,
        ]);
    }

    public function eventsCalendarReactivaSectoresPublic(Request $request): JsonResponse
    {
        $actividades = ActividadPnte::with([
            'tipoActividad:id,name',
            'nombreActividad:id,name',
            'regionRel:id,name',
            'provinciaRel:id,name',
            'distritoRel:id,name',
            'representante:id,name,lastname',
            'modalidad:id,name',
        ])
            ->where('unidad', 1)
            ->where('tipo_actividad_id', 1)
            ->whereIn('nombre_actividad_id', [25, 26, 27, 28, 29])
            ->get();

        $today = Carbon::today();

        $formatted = $actividades
            ->map(function ($actividad) use ($today) {
                $fechas = collect($actividad->fechas ?? [])
                    ->map(function ($fecha) {
                        if (is_array($fecha)) {
                            $fecha = $fecha['fecha'] ?? $fecha['date'] ?? null;
                        }

                        if (! is_string($fecha) || trim($fecha) === '') {
                            return null;
                        }

                        try {
                            return Carbon::parse($fecha)->toDateString();
                        } catch (\Throwable $e) {
                            return null;
                        }
                    })
                    ->filter();

                $horarioRaw = $actividad->horario;
                $horarios = collect(is_array($horarioRaw) ? $horarioRaw : [])
                    ->filter(fn ($sesion) => is_array($sesion));

                $fechasHorario = $horarios
                    ->map(function ($sesion) {
                        $fecha = $sesion['fecha'] ?? null;
                        if (! $fecha) {
                            return null;
                        }

                        try {
                            return Carbon::parse($fecha)->toDateString();
                        } catch (\Throwable $e) {
                            return null;
                        }
                    })
                    ->filter();

                $fechasProximas = $fechas
                    ->merge($fechasHorario)
                    ->unique()
                    ->filter(fn ($fecha) => Carbon::parse($fecha)->gte($today))
                    ->sort()
                    ->values();

                if ($fechasProximas->isEmpty()) {
                    return null;
                }

                if (is_array($horarioRaw)) {
                    $partesHorario = collect($horarioRaw)
                        ->map(function ($sesion) {
                            if (is_string($sesion)) {
                                return trim($sesion);
                            }

                            if (! is_array($sesion)) {
                                return null;
                            }

                            $inicio = $sesion['horaInicio'] ?? $sesion['hora_inicio'] ?? null;
                            $fin = $sesion['horaFin'] ?? $sesion['hora_fin'] ?? null;

                            return trim(implode(' - ', array_filter([$inicio, $fin])));
                        })
                        ->filter()
                        ->values();
                    $horario = $partesHorario->implode(' / ');
                } else {
                    $horario = is_string($horarioRaw) ? $horarioRaw : '';
                }

                return [
                    'id' => $actividad->id,
                    'slug' => $actividad->slug,
                    'activo' => (int) $actividad->activo,
                    'fechas' => $fechasProximas->all(),
                    'cantidad_dias' => $actividad->cantidad_dias,
                    'tipo_actividad' => $actividad->tipoActividad?->name,
                    'nombre_actividad' => $actividad->nombreActividad?->name,
                    'title' => $actividad->tema,
                    'tema' => $actividad->tema,
                    'modalidad' => $actividad->modalidad?->name,
                    'descripcion' => $actividad->descripcion,
                    'region' => $actividad->regionRel?->name ?? $actividad->region,
                    'provincia' => $actividad->provinciaRel?->name ?? $actividad->provincia,
                    'distrito' => $actividad->distritoRel?->name ?? $actividad->distrito,
                    'direccion' => $actividad->lugar,
                    'horario' => $horario,
                    'entidad_organizadora' => $actividad->entidad_organizadora,
                    'entidad_aliada' => $actividad->entidad_aliada,
                    'mypes_beneficiadas' => $actividad->mypes_beneficiadas,
                    'total_participantes' => $actividad->total_participantes,
                    'link' => $actividad->link,
                    'asesor' => $actividad->representante
                        ? mb_strtoupper(
                            trim("{$actividad->representante->name} {$actividad->representante->lastname}"),
                            'UTF-8'
                        )
                        : null,
                ];
            })
            ->filter()
            ->sortBy(fn ($actividad) => $actividad['fechas'][0] ?? '')
            ->values();

        return response()->json([
            'status' => 200,
            'message' => 'Eventos de calendario Reactiva Sectores obtenidos correctamente.',
            'data' => $formatted,
        ]);
    }

    public function storeReactiva(Request $request)
    {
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

    private function generateUniqueSlug(array $data): string
    {
        // Base: tipo_actividad_id + primera fecha + random
        $base = implode('-', [
            'act',
            $data['tipo_actividad_id'],
            $data['fechas'][0],        // primera fecha del array
            Str::random(6),
        ]);

        $slug = Str::slug($base);

        // Garantizar unicidad
        $count = 0;
        $original = $slug;

        while (ActividadPnte::where('slug', $slug)->exists()) {
            $count++;
            $slug = $original.'-'.$count;
        }

        return $slug;
    }
}
