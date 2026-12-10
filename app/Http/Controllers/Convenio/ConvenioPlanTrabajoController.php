<?php

namespace App\Http\Controllers\Convenio;

use App\Http\Controllers\Controller;
use App\Models\ActividadPnte;
use App\Models\Convenio;
use App\Models\ConvenioCompromiso;
use App\Models\ConvenioPlanTrabajo;
use App\Services\ConvenioCortes;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ConvenioPlanTrabajoController extends Controller
{
    public function contexto(Convenio $convenio): JsonResponse
    {
        return response()->json(['data' => [
            'nombre_convenio' => $convenio->nombre_convenio,
            'institucion' => $convenio->institucion,
            'compromisos' => $convenio->compromisos()
                ->orderBy('tipo')->orderBy('orden')->orderBy('id')
                ->get(['id', 'tipo', 'compromiso']),
        ]]);
    }

    public function actividades(Request $request): JsonResponse
    {
        $busqueda = $request->validate(['q' => 'nullable|string|max:100'])['q'] ?? '';

        return response()->json(['data' => ActividadPnte::query()
            ->when($busqueda !== '', function ($query) use ($busqueda) {
                $query->where(function ($query) use ($busqueda) {
                    $query->where('tema', 'like', "%{$busqueda}%")
                        ->orWhere('slug', 'like', "%{$busqueda}%");
                    if (ctype_digit($busqueda)) {
                        $query->orWhere('id', $busqueda);
                    }
                });
            })
            ->latest('id')->limit(30)->get(['id', 'tema', 'slug'])]);
    }

    public function index(Convenio $convenio, int $compromiso): JsonResponse
    {
        $registro = $convenio->compromisos()->findOrFail($compromiso);

        return response()->json(['data' => $registro->planesTrabajo()
            ->with(['actividad:id,tema,slug', 'evidencias'])->latest('id')->get()]);
    }

    public function store(Request $request, Convenio $convenio, int $compromiso): JsonResponse
    {
        $registro = $convenio->compromisos()->findOrFail($compromiso);
        $parte = $request->validate([
            'parte' => ['required', Rule::in(ConvenioCompromiso::TIPOS)],
        ])['parte'];
        $planes = $this->registrarPlanes($request, [$registro], $parte);

        return response()->json(['data' => $planes->first(), 'message' => 'Plan de trabajo registrado.'], 201);
    }

    public function listarSeleccion(Request $request, Convenio $convenio): JsonResponse
    {
        $compromisos = $this->compromisosSeleccionados($request, $convenio);
        $planes = ConvenioPlanTrabajo::whereIn('compromiso_id', $compromisos->modelKeys())
            ->with(['actividad:id,tema,slug', 'evidencias'])->latest('id')->get();

        return response()->json(['data' => $planes]);
    }

    public function seguimiento(Convenio $convenio): JsonResponse
    {
        $periodos = ConvenioCortes::resumen($convenio);
        $compromisos = $convenio->compromisos()
            ->with(['planesTrabajo' => fn ($query) => $query
                ->with([
                    'actividad:id,tema,slug,fechas,tipo_actividad_id,nombre_actividad_id',
                    'actividad.tipoActividad:id,name',
                    'actividad.nombreActividad:id,name',
                    'evidencias',
                ])->orderByDesc('id')])
            ->orderBy('orden')->orderBy('id')
            ->get(['id', 'convenio_id', 'tipo', 'compromiso']);

        foreach ($compromisos as $compromiso) {
            foreach ($compromiso->planesTrabajo as $plan) {
                $fecha = $plan->fecha ?? collect($plan->actividad?->fechas)
                    ->filter(fn ($valor) => is_string($valor) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $valor))
                    ->sort()->first() ?? $plan->created_at?->toDateString();
                $corte = $fecha ? collect($periodos['cortes'])->first(fn ($periodo) =>
                    (! $periodo['desde'] || $fecha >= $periodo['desde'])
                    && (! $periodo['hasta'] || $fecha <= $periodo['hasta'])) : null;

                $plan->setAttribute('fecha_seguimiento', $fecha);
                $plan->setAttribute('corte', $corte['numero'] ?? null);
            }
        }

        return response()->json(['data' => [
            'convenio' => $convenio->only(['id', 'nombre_convenio', 'institucion', 'estado', 'inicio_vigencia', 'vencimiento', 'tipo_renovacion']),
            'compromisos' => $compromisos,
            'cortes' => $periodos['cortes'],
            'corte_actual' => $periodos['corte_actual'],
        ]]);
    }

    public function guardarSeleccion(Request $request, Convenio $convenio): JsonResponse
    {
        $compromisos = $this->compromisosSeleccionados($request, $convenio);
        $planes = $this->registrarPlanes($request, $compromisos);
        $cantidad = $planes->count();

        return response()->json([
            'data' => $planes,
            'message' => $cantidad === 1 ? 'Plan de trabajo registrado.' : "Plan de trabajo registrado en {$cantidad} compromisos.",
        ], 201);
    }

    private function compromisosSeleccionados(Request $request, Convenio $convenio): Collection
    {
        $ids = $request->validate([
            'compromisos' => 'required|array|min:1',
            'compromisos.*' => 'required|integer|min:1|distinct',
        ])['compromisos'];
        $compromisos = $convenio->compromisos()->whereIn('id', $ids)->orderBy('id')->get();
        if ($compromisos->count() !== count($ids)) {
            throw ValidationException::withMessages(['compromisos' => 'Todos los compromisos seleccionados deben pertenecer a este convenio.']);
        }

        return $compromisos;
    }

    private function registrarPlanes(Request $request, iterable $compromisos, ?string $parte = null): Collection
    {
        $tipo = $request->validate(['tipo' => 'required|in:capacitacion,reunion,difusion'])['tipo'];
        $esDifusion = $tipo === 'difusion';
        $reglas = match ($tipo) {
            'capacitacion' => [
                'tipo_capacitacion' => 'required|string|max:120',
                'actividad_id' => ['required', 'integer', Rule::exists('actividades_pnte', 'id')->whereNull('deleted_at')],
            ],
            'reunion' => [
                'fecha' => 'required|date_format:Y-m-d',
                'hora' => 'required|date_format:H:i',
                'tema' => 'required|string|max:255',
                'pautas' => 'required|string|max:10000',
                'modalidad' => 'required|in:presencial,virtual',
                'direccion' => 'exclude_unless:modalidad,presencial|required|string|max:255',
                'enlace' => 'exclude_unless:modalidad,virtual|required|url:http,https|max:2048',
            ],
            'difusion' => [
                'fecha' => 'required|date_format:Y-m-d',
                'hora' => 'required|date_format:H:i',
                'descripcion' => 'required|string|max:10000',
                'medio' => 'required|in:facebook,instagram,tiktok',
                'enlace' => 'required|url:http,https|max:2048',
            ],
        };
        $datos = $request->validate($reglas + [
            'evidencias' => $esDifusion ? 'required|array|size:1' : 'required|array|min:1|max:5',
            'evidencias.*' => $esDifusion
                ? 'required|image|mimes:jpg,jpeg,png,gif,webp,bmp|max:10240'
                : 'required|file|mimes:jpg,jpeg,png,gif,webp,bmp,pdf,xls,xlsx|max:10240',
        ]);

        $userId = $request->user()->getAuthIdentifier();
        $rutas = [];
        try {
            return DB::transaction(function () use ($compromisos, $tipo, $parte, $datos, $userId, &$rutas) {
                $planes = new Collection;
                foreach ($compromisos as $registro) {
                    $plan = $registro->planesTrabajo()->create([
                        'tipo' => $tipo,
                        'parte' => $parte ?? $registro->tipo,
                        'user_id' => $userId,
                    ] + Arr::except($datos, ['evidencias']));

                    foreach ($datos['evidencias'] as $archivo) {
                        $ruta = $archivo->store("convenios/planes-trabajo/{$plan->id}", 'local');
                        if (! $ruta) {
                            throw new RuntimeException('No se pudo guardar una evidencia del plan de trabajo.');
                        }
                        $rutas[] = $ruta;
                        $plan->evidencias()->create([
                            'nombre_original' => mb_substr($archivo->getClientOriginalName(), 0, 255),
                            'ruta' => $ruta,
                            'mime' => $archivo->getMimeType(),
                            'tamano' => $archivo->getSize(),
                            'user_id' => $userId,
                        ]);
                    }
                    $planes->push($plan);
                }

                return $planes->load(['actividad:id,tema,slug', 'evidencias']);
            });
        } catch (Throwable $error) {
            Storage::disk('local')->delete($rutas);
            throw $error;
        }
    }

    public function eliminar(Convenio $convenio, int $compromiso, int $plan): JsonResponse
    {
        $registro = $convenio->compromisos()->findOrFail($compromiso);

        DB::transaction(function () use ($registro, $plan) {
            $registroPlan = $registro->planesTrabajo()->lockForUpdate()->findOrFail($plan);
            $registroPlan->evidencias()->delete();
            $registroPlan->delete();
        });

        return response()->json(['message' => 'Plan de trabajo eliminado.']);
    }

    public function descargar(Convenio $convenio, int $compromiso, int $plan, int $evidencia): StreamedResponse
    {
        $registro = $convenio->compromisos()->findOrFail($compromiso);
        $archivo = $registro->planesTrabajo()->findOrFail($plan)->evidencias()->findOrFail($evidencia);
        $disco = Storage::disk('local');
        abort_unless($disco->exists($archivo->ruta), 404);

        return $disco->download($archivo->ruta, $archivo->nombre_original);
    }
}
