<?php

namespace App\Http\Controllers\Convenio;

use App\Http\Controllers\Controller;
use App\Models\Convenio;
use App\Models\ConvenioAdenda;
use App\Models\ConvenioCompromiso;
use App\Models\ConvenioContacto;
use App\Models\ConvenioGestion;
use App\Services\ConvenioCortes;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class ConvenioController extends Controller
{
    public function index(Request $request)
    {
        $perPage = min((int) $request->input('pageSize', 12), 100);
        $search = trim((string) $request->input('search', ''));
        $estado = trim((string) $request->input('estado', ''));

        $query = Convenio::withCount([
            'contactos',
            'compromisos',
            'adendas',
            'archivos',
            'compromisos as realizados_count' => fn ($q) => $q->where('realizado', 'SI'),
        ])
            ->with(['gestion.responsableProduce'])
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($w) use ($search) {
                    $w->where('institucion', 'LIKE', "%{$search}%")
                        ->orWhere('nombre_convenio', 'LIKE', "%{$search}%")
                        ->orWhere('objeto', 'LIKE', "%{$search}%");
                });
            })
            ->when($estado !== '', fn ($q) => $q->where('estado', $estado))
            ->orderByDesc('id');

        $data = $query->paginate($perPage);

        $hoy = now()->startOfDay();
        $data->getCollection()->transform(function ($c) use ($hoy) {
            $venc = $c->vencimiento ? \Carbon\Carbon::parse($c->vencimiento)->startOfDay() : null;
            $resp = $c->gestion?->responsableProduce;

            return [
                'id' => $c->id,
                'institucion' => $c->institucion,
                'nombre_convenio' => $c->nombre_convenio,
                'objeto' => $c->objeto,
                'fecha_emision' => $c->fecha_emision?->format('Y-m-d'),
                'inicio_vigencia' => $c->inicio_vigencia?->format('Y-m-d'),
                'vencimiento' => $c->vencimiento?->format('Y-m-d'),
                'tipo_renovacion' => $c->tipo_renovacion,
                'plazo_renovacion_anios' => $c->plazo_renovacion_anios,
                'estado' => $c->estado,
                'dias_restantes' => $venc ? $hoy->diffInDays($venc, false) : null,
                'responsable_produce_nombre' => $resp
                    ? trim("{$resp->lastname} {$resp->middlename} {$resp->name}")
                    : null,
                'contactos_count' => $c->contactos_count,
                'compromisos_count' => $c->compromisos_count,
                'archivos_count' => $c->archivos_count,
                'realizados_count' => $c->realizados_count,
                'avance_pct' => $c->compromisos_count > 0
                    ? (int) round($c->realizados_count * 100 / $c->compromisos_count)
                    : 0,
                'adendas_count' => $c->adendas_count,
                'created_at' => $c->created_at?->format('Y-m-d H:i'),
            ];
        });

        $resumen = Convenio::selectRaw('estado, COUNT(*) as total')
            ->groupBy('estado')
            ->pluck('total', 'estado');

        return response()->json([
            'status' => 200,
            'data' => $data,
            'resumen' => [
                'total' => (int) Convenio::count(),
                'vigente' => (int) ($resumen['VIGENTE'] ?? 0),
                'por_vencer' => (int) ($resumen['POR VENCER'] ?? 0),
                'vencido' => (int) ($resumen['VENCIDO'] ?? 0),
                'resuelto' => (int) ($resumen['RESUELTO'] ?? 0),
            ],
        ]);
    }

    public function datosInforme(Request $request): JsonResponse
    {
        $validados = $request->validate([
            'desde' => 'nullable|date_format:Y-m-d',
            'hasta' => 'nullable|date_format:Y-m-d',
            'estado' => 'nullable|string',
            'convenio_id' => 'nullable|integer',
        ]);

        $desde = ! empty($validados['desde']) ? Carbon::parse($validados['desde'])->startOfDay() : null;
        $hasta = ! empty($validados['hasta']) ? Carbon::parse($validados['hasta'])->endOfDay() : null;

        if ($desde && $hasta && $desde->greaterThan($hasta)) {
            throw ValidationException::withMessages(['hasta' => 'La fecha Hasta debe ser igual o posterior a Desde.']);
        }

        $convenios = Convenio::with([
            'contactos',
            'adendas',
            'gestion.responsableProduce',
            'archivos',
            'compromisos' => fn ($q) => $q->orderBy('tipo')->orderBy('orden')->orderBy('id'),
            'compromisos.avances.medios',
            'compromisos.medios',
            'compromisos.planesTrabajo.evidencias',
            'compromisos.planesTrabajo.actividad:id,tema,slug,fechas,tipo_actividad_id,nombre_actividad_id',
            'compromisos.planesTrabajo.actividad.tipoActividad:id,name',
            'compromisos.planesTrabajo.actividad.nombreActividad:id,name',
        ])
            ->when(! empty($validados['estado']), fn ($q) => $q->where('estado', $validados['estado']))
            ->when(! empty($validados['convenio_id']), fn ($q) => $q->where('id', $validados['convenio_id']))
            ->orderBy('institucion')
            ->orderBy('id')
            ->get();

        $hoy = now()->startOfDay();
        $resumenGeneral = [
            'convenios' => $convenios->count(),
            'compromisos_en_periodo' => 0,
            'realizados_en_periodo' => 0,
            'planes_por_tipo' => ['capacitacion' => 0, 'reunion' => 0, 'difusion' => 0],
            'evidencias_en_periodo' => 0,
            'estados' => [],
        ];

        $salida = $convenios->map(function (Convenio $c) use ($desde, $hasta, $hoy, &$resumenGeneral) {
            $resumenCortes = ConvenioCortes::resumen($c);
            $venc = $c->vencimiento ? Carbon::parse($c->vencimiento)->startOfDay() : null;
            $resp = $c->gestion?->responsableProduce;

            $cortesEnRango = collect($resumenCortes['cortes'])->filter(function ($corte) use ($desde, $hasta) {
                if (! $desde || ! $hasta) {
                    return true;
                }
                $cd = $corte['desde'] ? Carbon::parse($corte['desde'])->startOfDay() : null;
                $ch = $corte['hasta'] ? Carbon::parse($corte['hasta'])->endOfDay() : null;

                return ($cd && $ch) ? ($cd->lte($hasta) && $ch->gte($desde)) : true;
            })->pluck('numero')->all();

            $compromisosSalida = [];
            $planesTotales = ['capacitacion' => 0, 'reunion' => 0, 'difusion' => 0];
            $evidenciasTotales = 0;
            $realizados = 0;
            $compromisosEnPeriodo = 0;

            foreach ($c->compromisos as $comp) {
                $planesModelos = $comp->planesTrabajo->map(function ($plan) {
                    $fecha = $plan->fecha ?? collect($plan->actividad ? $plan->actividad->fechas : [])
                        ->filter(fn ($valor) => is_string($valor) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $valor))
                        ->sort()->first() ?? $plan->created_at?->toDateString();
                    $plan->setAttribute('fecha_seguimiento', $fecha);

                    return $plan;
                });

                $planesEnRango = $planesModelos->filter(function ($plan) use ($desde, $hasta) {
                    $fecha = $plan->fecha_seguimiento;
                    if (! $fecha) {
                        return false;
                    }
                    if (! $desde || ! $hasta) {
                        return true;
                    }

                    return Carbon::parse($fecha)->startOfDay()->between($desde, $hasta);
                })->values();

                $avancesEnRango = $comp->avances->filter(function ($avance) use ($desde, $hasta, $cortesEnRango) {
                    if (! $desde || ! $hasta) {
                        return true;
                    }
                    $ad = $avance->desde ? Carbon::parse($avance->desde)->startOfDay() : null;
                    $ah = $avance->hasta ? Carbon::parse($avance->hasta)->endOfDay() : null;
                    if ($ad && $ah) {
                        return $ad->lte($hasta) && $ah->gte($desde);
                    }

                    return in_array($avance->corte, $cortesEnRango, true);
                })->values();

                $avancePrincipal = $avancesEnRango->last();
                $realizado = $planesEnRango->isNotEmpty()
                    ? 'SI'
                    : ($avancePrincipal?->realizado ?? $comp->realizado ?? '');
                $actividadTexto = $avancePrincipal?->actividad ?? $comp->actividad ?? '';

                if ($desde && $hasta && $planesEnRango->isEmpty() && $avancesEnRango->isEmpty()
                    && trim((string) $actividadTexto) === '') {
                    continue;
                }

                $medios = $planesEnRango->isNotEmpty()
                    ? $planesEnRango->flatMap(fn ($plan) => $plan->evidencias)
                    : $avancesEnRango->flatMap(fn ($avance) => $avance->medios)
                        ->concat($comp->medios->filter(fn ($m) => is_null($m->avance_id)))
                        ->unique('id')
                        ->values();

                $evidenciasSalida = $medios->map(fn ($m) => [
                    'nombre_original' => $m->nombre_original,
                    'tamano' => $m->tamano,
                    'fecha' => $m->created_at?->format('d/m/Y'),
                ])->values()->all();

                $planesSalida = $planesEnRango->map(fn ($plan) => [
                    'tipo' => $plan->tipo,
                    'fecha' => $plan->fecha_seguimiento,
                    'hora' => $plan->hora ? substr((string) $plan->hora, 0, 5) : null,
                    'tema' => $plan->tipo === 'capacitacion'
                        ? ($plan->actividad?->tema ?: $plan->tipo_capacitacion)
                        : ($plan->tema ?: $plan->descripcion),
                    'tema_actividad' => $plan->actividad?->tema,
                    'tipo_actividad' => $plan->actividad?->tipoActividad?->name,
                    'nombre_actividad' => $plan->actividad?->nombreActividad?->name,
                    'pautas' => $plan->pautas,
                    'modalidad' => $plan->modalidad,
                    'direccion' => $plan->direccion,
                    'medio' => $plan->medio,
                    'enlace' => $plan->enlace,
                    'descripcion' => $plan->descripcion,
                    'evidencias' => $plan->evidencias->map(fn ($e) => [
                        'nombre_original' => $e->nombre_original,
                        'tamano' => $e->tamano,
                        'fecha' => $e->created_at?->format('d/m/Y'),
                    ])->values()->all(),
                ])->values()->all();

                $compromisosEnPeriodo++;
                if ($realizado === 'SI') {
                    $realizados++;
                }
                foreach ($planesSalida as $planSalida) {
                    if (isset($planesTotales[$planSalida['tipo']])) {
                        $planesTotales[$planSalida['tipo']]++;
                    }
                    $evidenciasTotales += count($planSalida['evidencias']);
                }
                if ($planesEnRango->isEmpty()) {
                    $evidenciasTotales += count($evidenciasSalida);
                }

                $compromisosSalida[] = [
                    'id' => $comp->id,
                    'tipo' => $comp->tipo,
                    'orden' => $comp->orden,
                    'compromiso' => $comp->compromiso,
                    'realizado' => $realizado,
                    'actividad' => $actividadTexto,
                    'avances_en_periodo' => $avancesEnRango->map(fn ($a) => [
                        'corte' => $a->corte,
                        'desde' => $a->desde,
                        'hasta' => $a->hasta,
                        'realizado' => $a->realizado,
                        'actividad' => $a->actividad,
                    ])->values()->all(),
                    'planes_en_periodo' => $planesSalida,
                    'evidencias' => $evidenciasSalida,
                ];
            }

            $resumenGeneral['compromisos_en_periodo'] += $compromisosEnPeriodo;
            $resumenGeneral['realizados_en_periodo'] += $realizados;
            foreach ($planesTotales as $tipo => $cantidad) {
                $resumenGeneral['planes_por_tipo'][$tipo] += $cantidad;
            }
            $resumenGeneral['evidencias_en_periodo'] += $evidenciasTotales;
            $estado = $c->estado ?: 'SIN ESTADO';
            $resumenGeneral['estados'][$estado] = ($resumenGeneral['estados'][$estado] ?? 0) + 1;

            return [
                'id' => $c->id,
                'institucion' => $c->institucion,
                'nombre_convenio' => $c->nombre_convenio,
                'objeto' => $c->objeto,
                'fecha_emision' => $c->fecha_emision?->format('Y-m-d'),
                'inicio_vigencia' => $c->inicio_vigencia?->format('Y-m-d'),
                'vencimiento' => $c->vencimiento?->format('Y-m-d'),
                'fin_efectivo' => $resumenCortes['fin_efectivo'],
                'tipo_renovacion' => $c->tipo_renovacion,
                'plazo_renovacion_anios' => $c->plazo_renovacion_anios,
                'estado' => $c->estado,
                'dias_restantes' => $venc ? $hoy->diffInDays($venc, false) : null,
                'responsable_produce_nombre' => $resp
                    ? trim("{$resp->lastname} {$resp->middlename} {$resp->name}")
                    : null,
                'contactos' => $c->contactos->map(fn ($ct) => [
                    'tipo' => $ct->tipo,
                    'nombre' => $ct->nombre,
                    'correo' => $ct->correo,
                    'celular' => $ct->celular,
                ])->values()->all(),
                'adendas' => $c->adendas->map(fn ($a) => [
                    'numero' => $a->numero,
                    'anios' => $a->anios,
                    'desde' => $a->desde ? Carbon::parse($a->desde)->format('Y-m-d') : null,
                    'hasta' => $a->hasta ? Carbon::parse($a->hasta)->format('Y-m-d') : null,
                ])->values()->all(),
                'gestion' => $c->gestion ? [
                    'meta' => $c->gestion->meta,
                    'financiamiento' => $c->gestion->financiamiento,
                    'plan_actividades' => $c->gestion->plan_actividades,
                    'plan_validado' => $c->gestion->plan_validado,
                    'plazo_reportes' => $c->gestion->plazo_reportes,
                    'para_resolucion' => $c->gestion->para_resolucion,
                    'avances' => $c->gestion->avances,
                    'observaciones' => $c->gestion->observaciones,
                ] : null,
                'cortes' => $resumenCortes['cortes'],
                'corte_actual' => $resumenCortes['corte_actual'],
                'bloqueado' => $resumenCortes['bloqueado'],
                'archivos_count' => $c->archivos->count(),
                'total_compromisos' => $c->compromisos->count(),
                'compromisos_en_periodo' => $compromisosEnPeriodo,
                'realizados_en_periodo' => $realizados,
                'avance_pct_periodo' => $compromisosEnPeriodo > 0
                    ? (int) round($realizados * 100 / $compromisosEnPeriodo)
                    : 0,
                'planes_por_tipo' => $planesTotales,
                'evidencias_en_periodo' => $evidenciasTotales,
                'tiene_actividad_en_periodo' => $compromisosEnPeriodo > 0,
                'compromisos' => $compromisosSalida,
            ];
        })->values()->all();

        return response()->json([
            'status' => 200,
            'data' => [
                'periodo' => [
                    'desde' => $desde?->format('Y-m-d'),
                    'hasta' => $hasta?->format('Y-m-d'),
                ],
                'generado_en' => now()->toIso8601String(),
                'resumen_general' => $resumenGeneral,
                'convenios' => $salida,
            ],
        ]);
    }

    public function store(Request $request)
    {
        $request->validate($this->reglas());

        try {
            $convenio = DB::transaction(function () use ($request) {
                $convenio = Convenio::create($this->datosConvenio($request));
                $this->sincronizarHijos($convenio, $request);

                return $convenio;
            });

            return response()->json([
                'status' => 200,
                'message' => 'Convenio registrado correctamente.',
                'data' => $convenio->load(['contactos', 'compromisos', 'adendas', 'gestion']),
            ], 201);
        } catch (\Exception $e) {
            Log::error('Error al registrar convenio: '.$e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status' => 500,
                'message' => 'Ocurrió un error al registrar el convenio.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function show($id)
    {
        $convenio = Convenio::with(['contactos', 'compromisos', 'adendas', 'gestion'])->find($id);

        if (! $convenio) {
            return response()->json([
                'status' => 404,
                'message' => 'Convenio no encontrado.',
            ], 404);
        }

        return response()->json([
            'status' => 200,
            'data' => $convenio,
        ]);
    }

    public function update(Request $request, $id)
    {
        $convenio = Convenio::find($id);

        if (! $convenio) {
            return response()->json([
                'status' => 404,
                'message' => 'Convenio no encontrado.',
            ], 404);
        }

        $request->validate($this->reglas());

        try {
            DB::transaction(function () use ($request, $convenio) {
                $convenio->update($this->datosConvenio($request));

                $convenio->contactos()->delete();
                $convenio->adendas()->delete();

                $this->sincronizarHijos($convenio, $request, true);
            });

            return response()->json([
                'status' => 200,
                'message' => 'Convenio actualizado correctamente.',
                'data' => $convenio->fresh()->load(['contactos', 'compromisos', 'adendas', 'gestion']),
            ]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error al actualizar convenio: '.$e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status' => 500,
                'message' => 'Ocurrió un error al actualizar el convenio.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    private function reglas(): array
    {
        return [
            'institucion' => 'required|string|max:255',
            'nombreConvenio' => 'required|string|max:255',
            'objeto' => 'required|string',
            'contactos' => 'nullable|array',
            'contactos.*.nombre' => 'nullable|string|max:255',
            'contactos.*.correo' => 'nullable|email|max:255',
            'contactos.*.celular' => 'nullable|string|max:20',
            'compromisos' => 'nullable|array',
            'compromisos.*' => 'nullable|array',
            'compromisos.*.*' => ['nullable', function ($atributo, $valor, $fallar) {
                if (is_string($valor)) {
                    return;
                }
                if (! is_array($valor) || ! is_string($valor['texto'] ?? null)
                    || (isset($valor['id']) && filter_var($valor['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false)) {
                    $fallar('El compromiso no tiene un formato válido.');
                }
            }],
            'fechaEmision' => 'required|date',
            'inicioVigencia' => 'required|date',
            'tipoRenovacion' => 'required|in:automatico,coordinada',
            'plazoRenovacionAnios' => 'required|integer|min:1|max:99',
            'adendas' => 'nullable|array',
            'adendas.*.numero' => 'nullable|integer|min:1',
            'adendas.*.anios' => 'nullable|integer|min:0|max:99',
            'adendas.*.desde' => 'nullable|date',
            'adendas.*.hasta' => 'nullable|date',
            'vencimiento' => 'required|date|after_or_equal:inicioVigencia',
            'status' => 'nullable|string|max:50',
            'meta' => 'nullable|string',
            'financiamiento' => 'nullable|string',
            'planActividades' => 'nullable|string',
            'planValidado' => 'nullable|boolean',
            'plazoReportes' => 'nullable|string',
            'paraResolucion' => 'nullable|string',
            'responsableProduce' => 'nullable|integer|exists:users,id',
            'responsableContraparte' => 'nullable|string|max:255',
            'responsableContraparteCargo' => 'nullable|string|max:255',
            'responsableContraparteCorreo' => 'nullable|email|max:255',
            'responsableContraparteCelular' => 'nullable|string|max:20',
            'responsableContraparte2' => 'nullable|string|max:255',
            'responsableContraparteCargo2' => 'nullable|string|max:255',
            'responsableContraparteCorreo2' => 'nullable|email|max:255',
            'responsableContraparteCelular2' => 'nullable|string|max:20',
            'responsableContraparte3' => 'nullable|string|max:255',
            'responsableContraparteCargo3' => 'nullable|string|max:255',
            'responsableContraparteCorreo3' => 'nullable|email|max:255',
            'responsableContraparteCelular3' => 'nullable|string|max:20',
            'avances' => 'nullable|string',
            'observaciones' => 'nullable|string',
        ];
    }

    private function sincronizarCompromisos(Convenio $convenio, Request $request, bool $esActualizacion): void
    {
        if ($esActualizacion && ! $request->has('compromisos')) {
            return;
        }

        $existentes = $esActualizacion ? $convenio->compromisos()->lockForUpdate()->get()->keyBy('id') : collect();
        foreach (ConvenioCompromiso::TIPOS as $tipo) {
            $orden = 1;
            foreach ((array) $request->input("compromisos.{$tipo}", []) as $item) {
                $texto = trim((string) (is_array($item) ? $item['texto'] : $item));
                if ($texto === '') {
                    continue;
                }

                $id = is_array($item) ? ($item['id'] ?? null) : null;
                $registro = $id !== null ? $existentes->get((int) $id) : null;
                if ($id !== null && ! $registro) {
                    throw ValidationException::withMessages(['compromisos' => 'El compromiso no pertenece al convenio o está repetido.']);
                }
                if (is_string($item)) {
                    $registro = $existentes->first(fn ($c) => $c->tipo === $tipo && $c->compromiso === $texto);
                }
                $datos = ['tipo' => $tipo, 'compromiso' => $texto, 'orden' => $orden++];
                if ($registro) {
                    $registro->update($datos);
                    $existentes->forget($registro->id);
                } else {
                    $convenio->compromisos()->create($datos);
                }
            }
        }

        foreach ($existentes as $registro) {
            if ($registro->planesTrabajo()->withTrashed()->exists() || $registro->medios()->exists()
                || $registro->avances()->where(fn ($q) => $q->whereNotNull('realizado')->orWhereNotNull('actividad'))->exists()) {
                throw ValidationException::withMessages(['compromisos' => 'No se puede quitar un compromiso con planes, evidencias o avances registrados.']);
            }
            $registro->delete();
        }
    }

    private function datosConvenio(Request $request): array
    {
        // El front maneja 'automatico'/'coordinada'; la BD solo admite 'manual'/'automatico'
        return [
            'institucion' => $request->input('institucion'),
            'nombre_convenio' => $request->input('nombreConvenio'),
            'objeto' => $request->input('objeto'),
            'fecha_emision' => $request->input('fechaEmision'),
            'inicio_vigencia' => $request->input('inicioVigencia'),
            'tipo_renovacion' => $request->input('tipoRenovacion') === 'automatico' ? 'automatico' : 'manual',
            'plazo_renovacion_anios' => $request->input('plazoRenovacionAnios'),
            'vencimiento' => $request->input('vencimiento'),
            'estado' => $request->input('status'),
        ];
    }

    private function sincronizarHijos(Convenio $convenio, Request $request, bool $esActualizacion = false): void
    {
        // Contactos (solo los que traigan algún dato)
        foreach ((array) $request->input('contactos', []) as $tipo => $c) {
            if (! in_array($tipo, ConvenioContacto::TIPOS, true)) {
                continue;
            }
            $nombre = trim($c['nombre'] ?? '');
            $correo = trim($c['correo'] ?? '');
            $celular = trim($c['celular'] ?? '');
            if ($nombre === '' && $correo === '' && $celular === '') {
                continue;
            }
            ConvenioContacto::create([
                'convenio_id' => $convenio->id,
                'tipo' => $tipo,
                'nombre' => $nombre !== '' ? $nombre : null,
                'correo' => $correo !== '' ? $correo : null,
                'celular' => $celular !== '' ? $celular : null,
            ]);
        }

        $this->sincronizarCompromisos($convenio, $request, $esActualizacion);

        // Adendas (solo con rango de fechas)
        foreach ((array) $request->input('adendas', []) as $i => $a) {
            if (empty($a['desde']) || empty($a['hasta'])) {
                continue;
            }
            ConvenioAdenda::create([
                'convenio_id' => $convenio->id,
                'numero' => $a['numero'] ?? ($i + 1),
                'anios' => $a['anios'] ?? 0,
                'desde' => $a['desde'],
                'hasta' => $a['hasta'],
            ]);
        }

        // Gestión (solo si trae algún dato del paso 5; si se vació todo, se elimina)
        $tieneGestion = ! is_null($request->input('planValidado'))
            || trim((string) $request->input('meta', '')) !== ''
            || trim((string) $request->input('financiamiento', '')) !== ''
            || trim((string) $request->input('planActividades', '')) !== ''
            || trim((string) $request->input('plazoReportes', '')) !== ''
            || trim((string) $request->input('paraResolucion', '')) !== ''
            || trim((string) $request->input('responsableContraparte', '')) !== ''
            || trim((string) $request->input('responsableContraparteCargo', '')) !== ''
            || trim((string) $request->input('responsableContraparteCorreo', '')) !== ''
            || trim((string) $request->input('responsableContraparteCelular', '')) !== ''
            || trim((string) $request->input('responsableContraparte2', '')) !== ''
            || trim((string) $request->input('responsableContraparteCargo2', '')) !== ''
            || trim((string) $request->input('responsableContraparteCorreo2', '')) !== ''
            || trim((string) $request->input('responsableContraparteCelular2', '')) !== ''
            || trim((string) $request->input('responsableContraparte3', '')) !== ''
            || trim((string) $request->input('responsableContraparteCargo3', '')) !== ''
            || trim((string) $request->input('responsableContraparteCorreo3', '')) !== ''
            || trim((string) $request->input('responsableContraparteCelular3', '')) !== ''
            || trim((string) $request->input('avances', '')) !== ''
            || trim((string) $request->input('observaciones', '')) !== ''
            || ! empty($request->input('responsableProduce'));

        if ($tieneGestion) {
            $responsableProduce = $request->input('responsableProduce');
            ConvenioGestion::updateOrCreate(
                ['convenio_id' => $convenio->id],
                [
                    'meta' => $request->input('meta'),
                    'financiamiento' => $request->input('financiamiento'),
                    'plan_actividades' => $request->input('planActividades'),
                    'plan_validado' => (bool) $request->input('planValidado', false),
                    'plazo_reportes' => $request->input('plazoReportes'),
                    'para_resolucion' => $request->input('paraResolucion'),
                    'responsable_produce' => $responsableProduce !== '' ? $responsableProduce : null,
                    'responsable_contraparte' => $request->input('responsableContraparte'),
                    'responsable_contraparte_cargo' => $request->input('responsableContraparteCargo'),
                    'responsable_contraparte_correo' => $request->input('responsableContraparteCorreo'),
                    'responsable_contraparte_celular' => $request->input('responsableContraparteCelular'),
                    'responsable_contraparte2' => $request->input('responsableContraparte2'),
                    'responsable_contraparte_cargo2' => $request->input('responsableContraparteCargo2'),
                    'responsable_contraparte_correo2' => $request->input('responsableContraparteCorreo2'),
                    'responsable_contraparte_celular2' => $request->input('responsableContraparteCelular2'),
                    'responsable_contraparte3' => $request->input('responsableContraparte3'),
                    'responsable_contraparte_cargo3' => $request->input('responsableContraparteCargo3'),
                    'responsable_contraparte_correo3' => $request->input('responsableContraparteCorreo3'),
                    'responsable_contraparte_celular3' => $request->input('responsableContraparteCelular3'),
                    'avances' => $request->input('avances'),
                    'observaciones' => $request->input('observaciones'),
                ]
            );
        } elseif ($esActualizacion) {
            $convenio->gestion()?->delete();
        }
    }
}
