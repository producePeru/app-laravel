<?php

namespace App\Http\Controllers\PP03;

use App\Http\Controllers\Controller;
use App\Models\ActividadPnte;
use App\Models\City;
use App\Models\Eventspp03;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class Pp03Controller extends Controller
{
    public function store(Request $request)
    {
        try {
            $data = $request->all();

            // Verificar existencia de ciudad
            $city = City::find($data['city_id']);
            if (! $city) {
                return response()->json(['error' => 'Ciudad no encontrada'], 404);
            }

            // Crear código de fechas si existe dateEnd
            $codigoFechas = $data['dateStart'].$data['dateEnd'];

            // Crear slug
            $slugParts = [
                Str::slug($city->name),
                Str::slug($data['nameEvent']),
            ];

            if ($codigoFechas) {
                $slugParts[] = $codigoFechas;
            }

            $slug = implode('-', $slugParts);

            // Agregar slug al array de datos
            $data['slug'] = $slug;

            // Crear evento
            Eventspp03::create($data);

            return response()->json(['message' => 'Evento creado correctamente', 'status' => 200]);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => 'Error al procesar la solicitud',
                'error' => $th->getMessage(),
                'status' => 500,
            ], 500);
        }
    }

    public function index(Request $request)
    {
        $filters = [
            'year' => $request->input('year'),
            'dateStart' => $request->input('dateStart'),
            'dateEnd' => $request->input('dateEnd'),
            'name' => $request->input('name'),
            'orderby' => $request->input('orderby'),
        ];

        $query = Eventspp03::query();

        $query->withItems($filters);

        $items = $query->paginate(150)->through(function ($item) {
            return $this->mapItems($item);
        });

        return response()->json([
            'data' => $items,
            'status' => 200,
        ]);
    }

    private function mapItems($item)
    {
        return [
            'id' => $item->id,
            'nameEvent' => $item->nameEvent,
            'slug' => $item->slug,
            'city_id' => $item->city->id,
            'city_name' => $item->city->name,
            'place' => $item->place,
            'modality_id' => $item->modality->id,
            'modality_name' => $item->modality->name,
            'dateStartFormat' => $item->dateStart ? Carbon::parse($item->dateStart)->format('d/m/Y') : null,
            'dateEndFormat' => $item->dateEnd ? Carbon::parse($item->dateEnd)->format('d/m/Y') : null,
            'dateStart' => $item->dateStart ? $item->dateStart : null,
            'dateEnd' => $item->dateEnd ? $item->dateEnd : null,
            'hours' => $item->hours,
            'description' => $item->description,
            'created_at' => Carbon::parse($item->created_at)->format('d/m/Y'),
        ];
    }

    public function update(Request $request, $id)
    {
        try {
            $data = $request->all();

            // Verificar existencia de ciudad
            $city = City::find($data['city_id']);
            if (! $city) {
                return response()->json(['error' => 'Ciudad no encontrada'], 404);
            }

            // Crear código de fechas si existe dateEnd
            $codigoFechas = $data['dateStart'].$data['dateEnd'];

            // Crear slug
            $slugParts = [
                Str::slug($city->name),
                Str::slug($data['nameEvent']),
            ];

            if ($codigoFechas) {
                $slugParts[] = $codigoFechas;
            }

            $slug = implode('-', $slugParts);

            // Agregar slug al array de datos
            $data['slug'] = $slug;

            // Actualizar evento
            Eventspp03::where('id', $id)->update($data);

            return response()->json(['message' => 'Evento actualizado correctamente', 'status' => 200]);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => 'Error al procesar la solicitud',
                'error' => $th->getMessage(),
                'status' => 500,
            ], 500);
        }
    }

    // admin listado
    public function eventosPP093List(Request $request): JsonResponse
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
                'especial',
                'created_at',
            ])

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

        // Resolver los capacitadores de todos los horarios de la página en una sola consulta.
        $capacitadorIds = $actividades->getCollection()->flatMap(function ($actividad) {
            return collect(is_array($actividad->horario) ? $actividad->horario : [])
                ->map(fn ($sesion) => $sesion['representante_id'] ?? $actividad->representante_id);
        })->filter()->unique()->values();

        $capacitadores = User::whereIn('id', $capacitadorIds)
            ->get(['id', 'name', 'lastname', 'middlename'])
            ->keyBy('id');

        // Convertir eliminar y prendido: 1/0 → true/false
        $actividades->getCollection()->transform(function ($actividad) use ($capacitadores) {
            if (is_array($actividad->horario)) {
                $actividad->horario = array_map(function ($sesion) use ($actividad, $capacitadores) {
                    $representanteId = $sesion['representante_id'] ?? $actividad->representante_id;
                    $capacitador = $capacitadores->get($representanteId);
                    $sesion['capacitador_nombre'] = $capacitador
                        ? implode(' ', array_filter([$capacitador->name, $capacitador->lastname, $capacitador->middlename]))
                        : null;

                    return $sesion;
                }, $actividad->horario);
            }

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
}
