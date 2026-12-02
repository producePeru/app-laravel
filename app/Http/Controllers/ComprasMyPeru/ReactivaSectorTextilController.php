<?php

namespace App\Http\Controllers\ComprasMyPeru;

use App\Http\Controllers\Controller;
use App\Models\ActividadPnte;
use App\Models\EmpresarioActividad;
use App\Models\PntTest;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
        $base = implode('-', [
            'act',
            $data['tipo_actividad_id'],
            $data['fechas'][0],
            Str::random(6),
        ]);

        $slug = Str::slug($base);

        $count = 0;
        $original = $slug;

        while (ActividadPnte::where('slug', $slug)->exists()) {
            $count++;
            $slug = $original.'-'.$count;
        }

        return $slug;
    }

    public function updateReactiva(Request $request, int $id): JsonResponse
    {
        $actividad = ActividadPnte::findOrFail($id);
        $user = Auth::user();

        // ✅ SOLO EL ROL 1 PUEDE EDITAR EN CUALQUIER MOMENTO
        if ($user->rol != 1) {
            // límite hasta las 23:59 del día de creación
            $limiteEdicion = Carbon::parse($actividad->created_at)->endOfDay();

            if (Carbon::now()->gt($limiteEdicion)) {
                return response()->json([
                    'status' => 403,
                    'message' => 'No es posible editar esta actividad. El plazo de edición venció el '.
                        Carbon::parse($actividad->created_at)->format('d/m/Y').
                        ' a las 23:59. Por favor, contacte con su supervisor.',
                ], 403);
            }
        }

        // 🛠️ VALIDACIÓN CORREGIDA Y ACTUALIZADA - similar a Store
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
            'total_participantes' => 'nullable|integer|min:0',
            'total_asesorias' => 'nullable|integer|min:0',
            'total_formalizaciones' => 'nullable|integer|min:0',
            'link' => 'nullable|string|max:255',
            'componente_id' => 'nullable|integer',
            'trainer_id' => 'nullable|exists:pp_capacitadores,id',
            'tipo_mercado' => 'nullable',
            'tipo_gestion' => 'nullable',
            'activo' => 'nullable|boolean',
        ]);

        if ((int) $validated['unidad'] === 3) {
            $validated['activo'] = (int) ($validated['activo'] ?? $actividad->activo);
        } else {
            unset($validated['activo']);
        }

        // Extraer fechas únicas desde horario
        $fechasExtraidas = collect($validated['horario'])->pluck('fecha')->unique()->toArray();
        $validated['fechas'] = array_values($fechasExtraidas);

        // ✅ Obtener mes de la fecha mínima de forma segura
        $fechaMinima = collect($validated['fechas'])
            ->map(fn ($f) => Carbon::parse($f))
            ->sortBy(fn ($d) => $d->timestamp)
            ->first();

        $validated['mes'] = (int) $fechaMinima->format('n');
        $validated['cantidad_dias'] = count($validated['fechas']);

        try {
            DB::transaction(function () use ($actividad, $validated) {
                $validated['actualizado_por_id'] = Auth::id();

                $actividad->update($validated);
            });

            return response()->json([
                'status' => 200,
                'message' => 'Actividad actualizada correctamente.',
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
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 500, // Homologado con tu estándar de respuestas
                'success' => false,
                'message' => 'Error al actualizar la actividad.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function inscritosReactiva(Request $request, $slug)
    {
        try {

            $perPage = $request->input('pageSize', 10);
            $search = trim($request->input('name', ''));
            $asistencia = $request->input('asistencia');

            $event = ActividadPnte::select(
                'id',
                'slug',
                'tema',
                'fechas',
                'horario',
                'nombre_actividad_id',
                'descripcion',
                'switch_asistencias',
                'especial'
            )
                ->where('slug', $slug)
                ->first();

            $query = EmpresarioActividad::with([
                'empresario',
                'empresario.pais',
                'empresario.region',
                'empresario.provincia',
                'empresario.distrito',
                'empresario.actividadComercial',
                'empresario.sectorEconomico',
                'empresario.rubro',
                'empresario.tipoDocumento',
                'empresario.genero',
                'empresario.cargoEmpresa',
                'empresario.feriasPapa.image1',
                'empresario.feriasPapa.image2',
                'asistencias',
            ])

                ->where('slug', $slug)

                ->when($request->filled('dateEvent'), function ($q) use ($request) {
                    $q->whereDate('fecha_seleccionada', $request->input('dateEvent'));
                })

                // 🔥 BUSCADOR
                ->when($search, function ($q) use ($search) {

                    $q->whereHas('empresario', function ($emp) use ($search) {

                        $emp->where('ruc', 'LIKE', "%{$search}%")

                            ->orWhere('numero_dni', 'LIKE', "%{$search}%")

                            ->orWhereRaw("
                            CONCAT(
                                COALESCE(apellido_paterno, ''),
                                ' ',
                                COALESCE(apellido_materno, ''),
                                ' ',
                                COALESCE(nombres, '')
                            ) LIKE ?
                        ", ["%{$search}%"]);
                    });
                })

                ->when($asistencia === 'asistieron', function ($q) {
                    $q->whereNotNull('fecha_asistencia');
                })

                ->when($asistencia === 'faltaron', function ($q) {
                    $q->whereNull('fecha_asistencia');
                })

                ->orderBy('created_at', 'desc');

            $data = $query->paginate($perPage);
            $pntTest = PntTest::where('slug', $slug)->first(['test_entrada', 'test_salida']);

            // 🔥 TRANSFORMAR
            $data->getCollection()->transform(function ($item) use ($pntTest) {

                $e = $item->empresario;

                $testSalida = [];

                if (! empty($item->test_salida) && ! empty($pntTest?->test_entrada)) {
                    foreach ($item->test_salida as $preguntaKey => $respuestaId) {
                        $numero = (int) str_replace('pregunta_', '', $preguntaKey);
                        $preguntaBD = $pntTest->test_entrada[$numero - 1] ?? null;

                        if (! $preguntaBD) {
                            continue;
                        }

                        $respuestaTexto = null;

                        foreach ($preguntaBD['opciones'] as $opcion) {
                            if ($opcion['id'] == $respuestaId) {
                                $respuestaTexto = $opcion['texto'];
                                break;
                            }
                        }

                        $testSalida[] = [
                            'pregunta' => $preguntaBD['texto'],
                            'respuesta' => $respuestaTexto,
                            'respuesta_id' => $respuestaId,
                            'correcta' => $preguntaBD['correctaId'] == $respuestaId,
                        ];
                    }
                }

                $totalSalida = count($testSalida);
                $correctasSalida = count(array_filter(
                    $testSalida,
                    fn ($respuesta) => $respuesta['correcta']
                ));
                $notaSalida = $totalSalida > 0
                    ? round(($correctasSalida / $totalSalida) * 20, 2)
                    : null;

                $ratings = [];

                if (! empty($item->ratings) && ! empty($pntTest?->test_salida)) {
                    foreach ($item->ratings as $key => $value) {
                        $ratingId = str_replace('rating_', '', $key);
                        $preguntaBD = collect($pntTest->test_salida)->firstWhere('id', $ratingId);

                        // rating_1 corresponde a la primera pregunta del banco.
                        if (! $preguntaBD && preg_match('/(\d+)$/', $ratingId, $matches)) {
                            $preguntaBD = $pntTest->test_salida[(int) $matches[1] - 1] ?? null;
                        }

                        $textoPregunta = $preguntaBD['texto'] ?? $key;
                        $respuestaLabel = null;

                        // El valor es la posición de la opción, comenzando en 1.
                        if ($preguntaBD && isset($preguntaBD['opciones'][$value - 1])) {
                            $opcion = $preguntaBD['opciones'][$value - 1];
                            $respuestaLabel = $opcion['texto'] ?? $opcion['label'] ?? null;
                        }

                        $ratings[] = [
                            'pregunta' => $textoPregunta,
                            'valor' => $value,
                            'respuesta' => $respuestaLabel !== null
                                ? $value.' - '.$respuestaLabel
                                : $value,
                        ];
                    }
                }

                return [
                    'id' => $item->id,
                    'actividad_id' => $item->actividad_id,
                    'slug' => $item->slug,
                    'fecha_seleccionada' => $item->fecha_seleccionada,
                    'fecha_asistencia' => $item->fecha_asistencia ? true : false,
                    'asistire' => $item->asistire,
                    'created_at' => $item->created_at?->format('Y-m-d H:i:s'),
                    'numero_dni' => $item->numero_dni,

                    // 🔥 DATOS EMPRESARIO
                    'ruc' => $e?->ruc,

                    'razon_social' => ! empty($e?->razon_social)
                        ? mb_strtoupper($e->razon_social, 'UTF-8')
                        : null,

                    'nombre_comercial' => ! empty($e?->nombre_comercial)
                        ? mb_strtoupper($e->nombre_comercial, 'UTF-8')
                        : null,

                    'sector_economico_id' => $e?->sector_economico_id,

                    'sector_economico_nombre' => ! empty($e?->sectorEconomico?->name)
                        ? mb_strtoupper($e->sectorEconomico->name, 'UTF-8')
                        : null,

                    'rubro_id' => $e?->rubro_id,

                    'rubro_nombre' => ! empty($e?->rubro?->name)
                        ? mb_strtoupper($e->rubro->name, 'UTF-8')
                        : null,

                    'actividad_comercial_id' => $e?->actividad_comercial_id,

                    'actividad_comercial_nombre' => ! empty($e?->actividadComercial?->name)
                        ? mb_strtoupper($e->actividadComercial->name, 'UTF-8')
                        : (
                            ! empty($e?->actividad_comercial_nombre)
                            ? mb_strtoupper($e->actividad_comercial_nombre, 'UTF-8')
                            : null
                        ),

                    'region_id' => $e?->region_id,
                    'region_nombre' => $e?->region?->name,

                    'provincia_id' => $e?->provincia_id,
                    'provincia_nombre' => $e?->provincia?->name,

                    'distrito_id' => $e?->distrito_id,
                    'distrito_nombre' => $e?->distrito?->name,

                    'direccion' => ! empty($e?->direccion)
                        ? mb_strtoupper($e->direccion, 'UTF-8')
                        : null,

                    'pais_id' => $e?->pais_id,
                    'pais_nombre' => $e?->pais?->name,

                    'tipo_documento_id' => $e?->tipo_documento_id,

                    'tipo_documento_nombre' => $e?->tipoDocumento?->avr,

                    'numero_dni_empresario' => $e?->numero_dni,

                    'apellido_paterno' => ! empty($e?->apellido_paterno)
                        ? mb_strtoupper($e->apellido_paterno, 'UTF-8')
                        : null,

                    'apellido_materno' => ! empty($e?->apellido_materno)
                        ? mb_strtoupper($e->apellido_materno, 'UTF-8')
                        : null,

                    'nombres' => ! empty($e?->nombres)
                        ? mb_strtoupper($e->nombres, 'UTF-8')
                        : null,

                    'nombre_completo' => ! empty(trim(
                        ($e?->apellido_paterno ?? '').' '.
                            ($e?->apellido_materno ?? '').' '.
                            ($e?->nombres ?? '')
                    ))
                        ? mb_strtoupper(
                            trim(
                                ($e?->apellido_paterno ?? '').' '.
                                    ($e?->apellido_materno ?? '').' '.
                                    ($e?->nombres ?? '')
                            ),
                            'UTF-8'
                        )
                        : null,

                    'genero_id' => $e?->genero_id,
                    'genero_avr' => $e?->genero?->avr,

                    'discapacidad' => $e?->discapacidad,

                    'discapacidad_nombre' => isset($e?->discapacidad)
                        ? ($e->discapacidad ? 'SI' : 'NO')
                        : null,

                    'celular' => $e?->celular,

                    'correo_electronico' => $e?->correo_electronico,

                    'agregar_logo' => $e?->logo,

                    'cargo_empresa_id' => $e?->cargo_empresa_id,

                    'cargo_empresa_nombre' => $e?->cargoEmpresa?->name,

                    'fecha_nacimiento' => $e?->fecha_nacimiento,

                    'edad' => $e?->edad,

                    'como_entero' => $e?->como_entero,

                    'personal_asesoria' => $item->personal_asesoria,

                    'personal_formalizacion' => $item->personal_formalizacion,

                    'test_salida' => $testSalida,
                    'nota_salida' => $notaSalida,
                    'ratings' => $ratings,

                    'coop_ruc' => $e?->coop_ruc,
                    'coop_razon_social' => $e?->coop_razon_social,
                    'coop_rol' => $e?->coop_rol,

                    'coop_nombre_institucion' => $e?->coop_nombre_institucion,

                    'nombre_mercado' => $e?->nombre_mercado,

                    'asistencias' => (object) $item->asistencias
                        ->filter(fn ($asistencia) => $asistencia->fecha)
                        ->mapWithKeys(fn ($asistencia) => [
                            $asistencia->fecha->format('Y-m-d') => $asistencia->fecha_hora
                                ? $asistencia->fecha_hora->format('Y-m-d H:i:s')
                                : null,
                        ])
                        ->all(),
                ];
            });

            return response()->json([
                'status' => 200,
                'data' => $data,
                'event' => $event,
            ]);
        } catch (\Throwable $e) {

            return response()->json([
                'status' => 500,
                'message' => 'Error al obtener inscritos',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    // PUBLICO REACT *

    public function estaInscritoEventoReactiva(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'slug' => 'required|string',
            'tipo_documento_id' => 'required|integer',
            'numero_dni' => 'required|string|max:12',
            'fecha_seleccionada' => 'required|date_format:Y-m-d',
        ]);

        try {
            $actividad = ActividadPnte::where('slug', $validated['slug'])
                ->first(['id', 'slug', 'tema', 'fechas', 'horario']);

            if (! $actividad) {
                return response()->json([
                    'status' => 404,
                    'reason' => 'event_not_found',
                    'message' => 'No se encontró la capacitación.',
                ], 404);
            }

            $fechas = $actividad->fechas;
            if (is_string($fechas)) {
                $fechas = json_decode($fechas, true);
            }
            $fechas = is_array($fechas) ? array_values($fechas) : [];

            $hoy = Carbon::today()->toDateString();

            if (! in_array($hoy, $fechas, true)) {
                return response()->json([
                    'status' => 422,
                    'reason' => 'fecha_no_disponible',
                    'message' => 'La prueba de salida solo está disponible en las fechas programadas del evento.',
                    'data' => [
                        'fecha_hoy' => $hoy,
                        'fechas' => $fechas,
                    ],
                ], 422);
            }

            $inscripcion = EmpresarioActividad::with([
                'empresario:id,tipo_documento_id,numero_dni,nombres,apellido_paterno,apellido_materno',
            ])
                ->where('slug', $validated['slug'])
                ->where('numero_dni', $validated['numero_dni'])
                ->whereDate('fecha_seleccionada', $validated['fecha_seleccionada'])
                ->whereHas('empresario', function ($query) use ($validated) {
                    $query->where('tipo_documento_id', $validated['tipo_documento_id']);
                })
                ->first(['id', 'slug', 'empresario_id', 'numero_dni', 'test_salida']);

            if (! $inscripcion) {
                return response()->json([
                    'status' => 404,
                    'reason' => 'not_registered',
                    'message' => 'No encontramos tu inscripción a esta capacitación para la fecha seleccionada.',
                ], 404);
            }

            if (! empty($inscripcion->test_salida)) {
                return response()->json([
                    'status' => 409,
                    'reason' => 'test_ya_realizado',
                    'message' => 'Ya has realizado tu prueba de salida para la fecha seleccionada.',
                ], 409);
            }

            return response()->json([
                'status' => 200,
                'message' => 'Inscripción confirmada.',
                'data' => [
                    'slug' => $actividad->slug,
                    'tema' => $actividad->tema,
                    'fechas' => $fechas,
                    'horario' => $actividad->horario,
                    'participante' => [
                        'nombres' => $inscripcion->empresario?->nombres,
                        'apellido_paterno' => $inscripcion->empresario?->apellido_paterno,
                        'apellido_materno' => $inscripcion->empresario?->apellido_materno,
                    ],
                ],
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'status' => 500,
                'message' => 'Error al validar la inscripción.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function respuestasReactivaPruebaSalida(Request $request)
    {
        $validated = $request->validate([
            'slug' => 'required|string',
            'numero_dni' => 'required|string|max:12',
            'fecha_seleccionada' => 'required|date_format:Y-m-d',

            'test_salida' => 'nullable|array',
            'ratings' => 'nullable|array',
        ]);

        try {
            $actividad = ActividadPnte::where('slug', $validated['slug'])->first();

            if (! $actividad) {
                return response()->json([
                    'status' => 404,
                    'message' => 'No se encontró la capacitación.',
                ], 404);
            }

            if ((int) $actividad->switch_test !== 1) {
                return response()->json([
                    'status' => 403,
                    'reason' => 'test_desactivado',
                    'message' => 'El registro de la prueba de salida está desactivado. Espera a que el asesor lo habilite.',
                ], 403);
            }

            $registro = EmpresarioActividad::where('slug', $validated['slug'])
                ->whereDate('fecha_seleccionada', $validated['fecha_seleccionada'])
                ->where('numero_dni', $validated['numero_dni'])
                ->first();

            if (! $registro) {
                return response()->json([
                    'status' => 404,
                    'message' => 'No se encontró el registro del participante para la fecha seleccionada.',
                ], 404);
            }

            if (! empty($registro->test_salida)) {
                return response()->json([
                    'status' => 409,
                    'message' => 'El test de salida ya fue registrado anteriormente.',
                ], 409);
            }

            $pntTest = PntTest::where('slug', $validated['slug'])->first(['test_entrada']);
            $detalleTestSalida = [];

            foreach ($validated['test_salida'] ?? [] as $preguntaKey => $respuestaId) {
                $numero = (int) str_replace('pregunta_', '', $preguntaKey);
                $preguntaBD = $pntTest?->test_entrada[$numero - 1] ?? null;

                if (! $preguntaBD) {
                    continue;
                }

                $respuestaTexto = null;
                $respuestaCorrectaTexto = null;

                foreach ($preguntaBD['opciones'] as $opcion) {
                    if ($opcion['id'] == $respuestaId) {
                        $respuestaTexto = $opcion['texto'];
                    }

                    if ($opcion['id'] == $preguntaBD['correctaId']) {
                        $respuestaCorrectaTexto = $opcion['texto'];
                    }
                }

                $detalleTestSalida[] = [
                    'numero' => $numero,
                    'pregunta' => $preguntaBD['texto'],
                    'respuesta' => $respuestaTexto,
                    'respuesta_id' => $respuestaId,
                    'respuesta_correcta' => $respuestaCorrectaTexto,
                    'respuesta_correcta_id' => $preguntaBD['correctaId'],
                    'correcta' => $preguntaBD['correctaId'] == $respuestaId,
                ];
            }

            $totalSalida = count($detalleTestSalida);
            $correctasSalida = count(array_filter(
                $detalleTestSalida,
                fn ($respuesta) => $respuesta['correcta']
            ));
            $notaSalida = $totalSalida > 0
                ? round(($correctasSalida / $totalSalida) * 20, 2)
                : null;

            $registro->update([
                'test_salida' => $validated['test_salida'] ?? null,
                'ratings' => $validated['ratings'] ?? null,
                'fecha_ts' => now(),
            ]);

            $realizoTestEntrada = ! empty($registro->test_entrada);

            return response()->json([
                'status' => 200,
                'message' => 'Test de salida registrado correctamente.',
                'nota_salida' => $notaSalida,
                'total_preguntas' => $totalSalida,
                'correctas' => $correctasSalida,
                'incorrectas' => $totalSalida - $correctasSalida,
                'detalle_test_salida' => $detalleTestSalida,
                'test_entrada_realizado' => $realizoTestEntrada,
                'mensaje_test_entrada' => $realizoTestEntrada ? 'si_realizo' : 'no_realizo',
            ]);
        } catch (Throwable $e) {
            Log::error('respuestasReactivaPruebaSalida: '.$e->getMessage());

            return response()->json([
                'status' => 500,
                'message' => 'Ocurrió un error inesperado.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
