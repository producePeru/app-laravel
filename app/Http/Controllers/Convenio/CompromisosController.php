<?php

namespace App\Http\Controllers\Convenio;

use App\Http\Controllers\Controller;
use App\Models\ActividadPnte;
use App\Models\ConvenioPlanTrabajo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CompromisosController extends Controller
{
    public function actividades(Request $request): JsonResponse
    {
        $request->validate([
            'page' => 'nullable|integer|min:1',
            'pageSize' => 'nullable|integer|min:1|max:100',
            'year' => 'nullable|integer|digits:4',
            'rangeDate' => 'nullable|array|size:2',
            'rangeDate.*' => 'required|date_format:Y-m-d',
            'city' => 'nullable|integer|exists:cities,id',

            // ✅ FILTROS
            'tipo_actividad_id' => 'nullable|integer|exists:tipo_actividad,id',
            'asesor' => 'nullable|integer',
            'pnte' => 'nullable|integer',
            'convenio' => 'nullable|integer|exists:convenios,id',

            // ✅ NUEVO
            'unidad' => 'nullable|integer',
            'name' => 'nullable|string',
            'aprobar' => 'nullable|in:0,1',
            'nombre_actividad_id' => 'nullable|integer|exists:nombre_actividad,id',
            'nombre_actividades' => 'nullable|array',
            'nombre_actividades.*' => 'integer|exists:nombre_actividad,id',
        ]);

        $pageSize = $request->input('pageSize', 10);

        // Registrar filtros recibidos para depuración
        Log::info('ActividadPnteController@index filtros recibidos', [
            'page' => $request->input('page'),
            'pageSize' => $pageSize,
            'year' => $request->input('year'),
            'unidad' => $request->input('unidad'),
            'nombre_actividad_id' => $request->input('nombre_actividad_id'),
            'nombre_actividades' => $request->input('nombre_actividades'),
        ]);

        $filtersReceived = [
            'page' => $request->input('page'),
            'pageSize' => $pageSize,
            'year' => $request->input('year'),
            'unidad' => $request->input('unidad'),
            'nombre_actividad_id' => $request->input('nombre_actividad_id'),
            'nombre_actividades' => $request->input('nombre_actividades'),
        ];

        $user = auth()->user();

        $actividades = ActividadPnte::with([
            'tipoActividad:id,name',
            'nombreActividad:id,name',
            'regionRel:id,name',
            'provinciaRel:id,name',
            'distritoRel:id,name',
            'representante:id,name,lastname,middlename',
            'modalidad:id,name',
            'tainnerPp093:id,nombres_apellidos',
            'planesTrabajo:id,actividad_id,compromiso_id',
            'planesTrabajo.compromiso:id,convenio_id,compromiso',
            'planesTrabajo.compromiso.convenio:id,nombre_convenio,institucion',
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
                'switch_test',
                'switch_institucion',
                'es_convenio',
                'especial',
                'created_at',
            ])
            ->where('es_convenio', 1)

            // ✅ FILTRO POR ROL
            // rol 1 y 3 → ven todo
            // rol 2     → solo sus actividades
            // cualquier otro → no ve nada
            ->when(in_array($user->rol, [1, 3]), function ($q) {
                // sin restricción
            })
            ->when($user->rol == 2, function ($q) use ($user) {
                $q->where('representante_id', $user->id);
            })
            ->when(! in_array($user->rol, [1, 2, 3]), function ($q) {
                $q->whereRaw('1 = 0');
            })

            // ✅ FILTRO UNIDAD
            ->when($request->filled('unidad'), function ($q) use ($request) {
                $q->where('unidad', $request->input('unidad'));
            })

            // ✅ FILTRO: asesor — solo aplica si NO es rol 2
            ->when($request->filled('asesor') && $user->rol != 2, function ($q) use ($request) {
                $q->where('representante_id', $request->input('asesor'));
            })

            // ✅ FILTRO: pnte
            ->when($request->filled('pnte'), function ($q) use ($request) {
                $q->where('tipo_actividad_id', $request->input('pnte'));
            })

            // ✅ FILTRO: convenio (a través de los planes de trabajo)
            ->when($request->filled('convenio'), function ($q) use ($request) {
                $q->whereHas('planesTrabajo.compromiso', function ($q) use ($request) {
                    $q->where('convenio_id', $request->input('convenio'));
                });
            })

            // ✅ FILTRO: tipo_actividad_id
            ->when($request->filled('tipo_actividad_id'), function ($q) use ($request) {
                $q->where('tipo_actividad_id', $request->input('tipo_actividad_id'));
            })

            // ✅ FILTRO: nombre_actividad_id — solo se aplica cuando se envía
            ->when($request->filled('nombre_actividad_id'), function ($q) use ($request) {
                $q->where('nombre_actividad_id', $request->input('nombre_actividad_id'));
            })

            // ✅ FILTRO: nombre_actividades — array múltiple
            ->when($request->filled('nombre_actividades') && is_array($request->input('nombre_actividades')), function ($q) use ($request) {
                $q->whereIn('nombre_actividad_id', $request->input('nombre_actividades'));
            })

            // ✅ FILTRO: year
            ->when($request->filled('year'), function ($q) use ($request) {
                $year = $request->input('year');
                $q->where('fechas', 'LIKE', "%{$year}%");
            })

            // ✅ FILTRO: tema
            ->when($request->filled('name'), function ($q) use ($request) {
                $name = trim($request->input('name'));
                $q->where('tema', 'LIKE', "%{$name}%");
            })

            // ✅ FILTRO: rangeDate
            ->when($request->filled('rangeDate'), function ($q) use ($request) {
                [$from, $to] = $request->input('rangeDate');

                $current = \Carbon\Carbon::parse($from);
                $end = \Carbon\Carbon::parse($to);

                $q->where(function ($query) use ($current, $end) {
                    while ($current->lte($end)) {
                        $fecha = $current->format('Y-m-d');
                        $query->orWhereJsonContains('fechas', $fecha);
                        $current->addDay();
                    }
                });
            })

            // ✅ FILTRO: city → region
            ->when($request->filled('city'), function ($q) use ($request) {
                $q->where('region', $request->input('city'));
            })

            // ✅ FILTRO: aprobar → activo (0 = No aprobados, 1 = Aprobados)
            // NOTA: no usar filled() porque filled('aprobar') es false cuando vale 0
            ->when($request->has('aprobar') && $request->input('aprobar') !== null && $request->input('aprobar') !== '', function ($q) use ($request) {
                $q->where('activo', (int) $request->input('aprobar'));
            })

            // ✅ ORDENAR POR FECHA MÁS RECIENTE
            ->orderByRaw("
            JSON_UNQUOTE(
                JSON_EXTRACT(
                    fechas,
                    CONCAT('$[', JSON_LENGTH(fechas) - 1, ']')
                )
            ) DESC
        ")

            ->paginate(
                $pageSize,
                ['*'],
                'page',
                $request->input('page', 1)
            );

        // Convertir eliminar y prendido: 1/0 → true/false
        $actividades->getCollection()->transform(function ($actividad) {
            $actividad->eliminar = $actividad->eliminar === 1;
            $actividad->formulario_registro = $actividad->prendido == 1;

            $test = \App\Models\PntTest::where('slug', $actividad->slug)->first();
            $actividad->hasTest = ! empty($test?->test_salida);

            return $actividad;
        });

        return response()->json([
            'status' => 200,
            'message' => 'Actividades obtenidas correctamente.',
            'filters_received' => $filtersReceived,
            'data' => [
                'current_page' => $actividades->currentPage(),
                'data' => $actividades->items(),
                'first_page_url' => $actividades->url(1),
                'from' => $actividades->firstItem(),
                'last_page' => $actividades->lastPage(),
                'last_page_url' => $actividades->url($actividades->lastPage()),
                'links' => $actividades->linkCollection()->toArray(),
                'next_page_url' => $actividades->nextPageUrl(),
                'path' => $actividades->path(),
                'per_page' => $actividades->perPage(),
                'prev_page_url' => $actividades->previousPageUrl(),
                'to' => $actividades->lastItem(),
                'total' => $actividades->total(),
            ],
        ]);
    }

    public function reuniones(Request $request): JsonResponse
    {
        $request->validate([
            'page' => 'nullable|integer|min:1',
            'pageSize' => 'nullable|integer|min:1|max:100',
            'year' => 'nullable|integer|digits:4',
            'rangeDate' => 'nullable|array|size:2',
            'rangeDate.*' => 'required|date_format:Y-m-d',
            'name' => 'nullable|string',
            'convenio' => 'nullable|integer|exists:convenios,id',
        ]);

        $pageSize = $request->input('pageSize', 10);

        $reuniones = ConvenioPlanTrabajo::with([
            'actividad:id,tema,slug',
            'evidencias',
            'usuario:id,name,lastname,middlename',
            'compromiso:id,convenio_id,compromiso',
            'compromiso.convenio:id,nombre_convenio,institucion',
        ])
            ->where('tipo', 'reunion')

            // ✅ FILTRO: convenio (a través del compromiso)
            ->when($request->filled('convenio'), function ($q) use ($request) {
                $q->whereHas('compromiso', function ($q) use ($request) {
                    $q->where('convenio_id', $request->input('convenio'));
                });
            })

            // ✅ FILTRO: year
            ->when($request->filled('year'), function ($q) use ($request) {
                $q->whereYear('fecha', $request->input('year'));
            })

            // ✅ FILTRO: tema
            ->when($request->filled('name'), function ($q) use ($request) {
                $name = trim($request->input('name'));
                $q->where('tema', 'LIKE', "%{$name}%");
            })

            // ✅ FILTRO: rangeDate
            ->when($request->filled('rangeDate'), function ($q) use ($request) {
                [$from, $to] = $request->input('rangeDate');
                $q->whereBetween('fecha', [$from, $to]);
            })

            ->orderByRaw('fecha IS NULL, fecha DESC')
            ->orderByDesc('id')
            ->paginate(
                $pageSize,
                ['*'],
                'page',
                $request->input('page', 1)
            );

        return response()->json([
            'status' => 200,
            'message' => 'Reuniones obtenidas correctamente.',
            'data' => [
                'current_page' => $reuniones->currentPage(),
                'data' => $reuniones->items(),
                'first_page_url' => $reuniones->url(1),
                'from' => $reuniones->firstItem(),
                'last_page' => $reuniones->lastPage(),
                'last_page_url' => $reuniones->url($reuniones->lastPage()),
                'links' => $reuniones->linkCollection()->toArray(),
                'next_page_url' => $reuniones->nextPageUrl(),
                'path' => $reuniones->path(),
                'per_page' => $reuniones->perPage(),
                'prev_page_url' => $reuniones->previousPageUrl(),
                'to' => $reuniones->lastItem(),
                'total' => $reuniones->total(),
            ],
        ]);
    }

    public function difusiones(Request $request): JsonResponse
    {
        $request->validate([
            'page' => 'nullable|integer|min:1',
            'pageSize' => 'nullable|integer|min:1|max:100',
            'year' => 'nullable|integer|digits:4',
            'rangeDate' => 'nullable|array|size:2',
            'rangeDate.*' => 'required|date_format:Y-m-d',
            'name' => 'nullable|string',
            'convenio' => 'nullable|integer|exists:convenios,id',
        ]);

        $pageSize = $request->input('pageSize', 10);

        $difusiones = ConvenioPlanTrabajo::with([
            'actividad:id,tema,slug',
            'evidencias',
            'usuario:id,name,lastname,middlename',
            'compromiso:id,convenio_id,compromiso',
            'compromiso.convenio:id,nombre_convenio,institucion',
        ])
            ->where('tipo', 'difusion')

            // ✅ FILTRO: convenio (a través del compromiso)
            ->when($request->filled('convenio'), function ($q) use ($request) {
                $q->whereHas('compromiso', function ($q) use ($request) {
                    $q->where('convenio_id', $request->input('convenio'));
                });
            })

            // ✅ FILTRO: year
            ->when($request->filled('year'), function ($q) use ($request) {
                $q->whereYear('fecha', $request->input('year'));
            })

            // ✅ FILTRO: descripción
            ->when($request->filled('name'), function ($q) use ($request) {
                $name = trim($request->input('name'));
                $q->where('descripcion', 'LIKE', "%{$name}%");
            })

            // ✅ FILTRO: rangeDate
            ->when($request->filled('rangeDate'), function ($q) use ($request) {
                [$from, $to] = $request->input('rangeDate');
                $q->whereBetween('fecha', [$from, $to]);
            })

            ->orderByRaw('fecha IS NULL, fecha DESC')
            ->orderByDesc('id')
            ->paginate(
                $pageSize,
                ['*'],
                'page',
                $request->input('page', 1)
            );

        return response()->json([
            'status' => 200,
            'message' => 'Difusiones obtenidas correctamente.',
            'data' => [
                'current_page' => $difusiones->currentPage(),
                'data' => $difusiones->items(),
                'first_page_url' => $difusiones->url(1),
                'from' => $difusiones->firstItem(),
                'last_page' => $difusiones->lastPage(),
                'last_page_url' => $difusiones->url($difusiones->lastPage()),
                'links' => $difusiones->linkCollection()->toArray(),
                'next_page_url' => $difusiones->nextPageUrl(),
                'path' => $difusiones->path(),
                'per_page' => $difusiones->perPage(),
                'prev_page_url' => $difusiones->previousPageUrl(),
                'to' => $difusiones->lastItem(),
                'total' => $difusiones->total(),
            ],
        ]);
    }

    // aqui debajo crea la funcion de eliminar
    public function avanceDesvincular($id): JsonResponse
    {
        $plan = ConvenioPlanTrabajo::find($id);

        if (! $plan) {
            return response()->json([
                'status' => 404,
                'message' => 'Avance no encontrado.',
            ], 404);
        }

        DB::transaction(function () use ($plan) {
            $plan->evidencias()->delete();
            $plan->delete();
        });

        return response()->json([
            'status' => 200,
            'message' => 'Avance desvinculado correctamente.',
        ]);
    }
}
