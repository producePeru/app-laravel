<?php

namespace App\Http\Controllers\Pnte;

use App\Http\Controllers\Controller;
use App\Models\ActividadPnte;
use App\Models\ActividadPnteWhatsapp;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ActividadesUgsecoController extends Controller
{
    public function storeUgseco(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'unidad' => 'required|integer|in:1,2,3,4,5',
            'fechas' => 'required|array|min:1',
            'fechas.*' => 'required|date_format:Y-m-d',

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

            'horario' => 'nullable|string',

            'link' => 'nullable|string|max:255',

            'url' => 'nullable|url|max:2048',

            'componente_id' => 'nullable',
            'trainer_id' => 'nullable|exists:pp_capacitadores,id',

            'tipo_mercado' => 'nullable',
            'tipo_gestion' => 'nullable',

            'activo' => 'nullable|boolean',

            'especial' => 'nullable',

            'switch_institucion' => 'nullable',
        ]);

        if ((int) $validated['unidad'] === 3) {
            $validated['activo'] = (int) ($validated['activo'] ?? 0);
        } else {
            unset($validated['activo']);
        }

        $validated['representante_id'] =
            $validated['representante_id'] ?? Auth::id();

        $fechaMinima = collect($validated['fechas'])
            ->map(fn ($f) => Carbon::parse($f))
            ->sortBy(fn ($d) => $d->timestamp)
            ->first();

        $validated['mes'] = (int) $fechaMinima->format('n');

        $validated['cantidad_dias'] = count($validated['fechas']);

        $validated['prendido'] = 1;

        try {

            $actividad = DB::transaction(function () use ($validated) {

                $url = $validated['url'] ?? null;
                unset($validated['url']);

                $validated['slug'] = $this->generateUniqueSlug($validated);

                $validated['registrado_por_id'] = Auth::id();

                $actividad = ActividadPnte::create($validated);

                if (! empty($url)) {
                    ActividadPnteWhatsapp::create([
                        'url' => $url,
                        'slug_actividad_pnte' => $actividad->slug,
                    ]);
                }

                return $actividad;
            });

            return response()->json([
                'status' => 200,
                'message' => 'Actividad registrada correctamente.',
                'data' => $actividad->load([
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

    public function indexUgseco(Request $request): JsonResponse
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
            'whatsapp:id,url,slug_actividad_pnte',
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

        // Convertir eliminar y prendido: 1/0 → true/false
        $actividades->getCollection()->transform(function ($actividad) {
            $actividad->eliminar = $actividad->eliminar === 1;
            $actividad->formulario_registro = $actividad->prendido == 1;
            $actividad->url = $actividad->whatsapp?->url;
            $actividad->makeHidden('whatsapp');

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

    public function updateUgseco(Request $request, int $id): JsonResponse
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

        // 🛠️ VALIDACIÓN CORREGIDA Y ACTUALIZADA
        $validated = $request->validate([
            'unidad' => 'required|integer|in:1,2,3,4,5',
            'fechas' => 'required|array|min:1',
            'fechas.*' => 'required|date_format:Y-m-d',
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

            // ✨ Cambiado de string a array para soportar tu estructura estructurada
            'horario' => 'nullable',
            'link' => 'nullable|string|max:255',
            'url' => 'nullable|url|max:2048',
            'componente_id' => 'nullable|integer',
            'trainer_id' => 'nullable|exists:pp_capacitadores,id',

            'activo' => 'nullable',

            'switch_institucion' => 'nullable',
        ]);

        if ((int) $validated['unidad'] === 3) {
            $validated['activo'] = (int) ($validated['activo'] ?? $actividad->activo);
        } else {
            unset($validated['activo']);
        }

        // ✅ Obtener mes de la fecha mínima de forma segura
        $fechaMinima = collect($validated['fechas'])
            ->map(fn ($f) => Carbon::parse($f))
            ->sortBy(fn ($d) => $d->timestamp)
            ->first();

        $validated['mes'] = (int) $fechaMinima->format('n');
        $validated['cantidad_dias'] = count($validated['fechas']);

        // Cronograma previo para sincronizar Google Calendar después de guardar
        $horarioAnterior = is_array($actividad->horario) ? $actividad->horario : [];
        $sincronizarGoogle = is_array($validated['horario'] ?? null);

        try {
            DB::transaction(function () use ($actividad, $validated) {
                $url = $validated['url'] ?? null;
                unset($validated['url']);

                $validated['actualizado_por_id'] = Auth::id();

                // 🌟 CONTROL EXTRA: Si el modelo ActividadPnte NO tiene 'horario' en el $casts como array/json,
                // lo convertimos a string JSON manualmente antes de persistir para no romper la BD.
                if (isset($validated['horario']) && is_array($validated['horario'])) {
                    // Solo activa esta línea si tu modelo ActividadPnte no tiene protegido el cast: protected $casts = ['horario' => 'array'];
                    // $validated['horario'] = json_encode($validated['horario']);
                }

                $actividad->update($validated);

                if (! empty($url)) {
                    ActividadPnteWhatsapp::updateOrCreate(
                        ['slug_actividad_pnte' => $actividad->slug],
                        ['url' => $url]
                    );
                } else {
                    ActividadPnteWhatsapp::where('slug_actividad_pnte', $actividad->slug)->delete();
                }
            });

            $data = $actividad->fresh()->load([
                'tipoActividad',
                'nombreActividad',
                'regionRel',
                'provinciaRel',
                'distritoRel',
                'representante',
                'modalidad',
                'whatsapp',
            ]);
            $data->url = $data->whatsapp?->url;
            $data->makeHidden('whatsapp');

            return response()->json([
                'status' => 200,
                'message' => 'Actividad actualizada correctamente.',
                'data' => $data,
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
}
