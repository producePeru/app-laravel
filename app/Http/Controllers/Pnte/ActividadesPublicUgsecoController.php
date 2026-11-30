<?php

namespace App\Http\Controllers\Pnte;

use App\Http\Controllers\Controller;
use App\Models\ActividadPnte;
use Carbon\Carbon;

class ActividadesPublicUgsecoController extends Controller
{
    public function detalleCursosCooperativasUgseco(string $slug)
    {
        $hoy = Carbon::today();

        $actividad = ActividadPnte::with([
            'tipoActividad:id,name',
            'nombreActividad:id,name',
            'regionRel:id,name',
            'provinciaRel:id,name',
            'distritoRel:id,name',
            'representante:id,name,lastname',
            'modalidad:id,name',
            'whatsapp:id,url,slug_actividad_pnte',
        ])
            ->where('unidad', 3)
            ->where('slug', $slug)
            ->first();

        if (! $actividad) {
            return response()->json([
                'status' => 404,
                'message' => 'Evento no encontrado.',
                'data' => null,
            ], 404);
        }

        $fechasRaw = $actividad->fechas;
        if (is_string($fechasRaw)) {
            $decoded = json_decode($fechasRaw, true);
            $fechasRaw = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($fechasRaw)) {
            $fechasRaw = [];
        }

        $fechasDesdeCampo = collect($fechasRaw)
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

        $horarioRawForDates = $actividad->horario;
        if (is_string($horarioRawForDates)) {
            $decodedHorario = json_decode($horarioRawForDates, true);
            $horarioRawForDates = is_array($decodedHorario) ? $decodedHorario : [];
        }

        $fechasDesdeHorario = collect($horarioRawForDates ?? [])
            ->when(is_array($horarioRawForDates), function ($c) {
                return $c->map(function ($item) {
                    if (! is_array($item)) {
                        return null;
                    }
                    $f = $item['fecha'] ?? null;
                    if (! $f) {
                        return null;
                    }
                    try {
                        return Carbon::parse($f)->toDateString();
                    } catch (\Throwable $e) {
                        return null;
                    }
                })->filter();
            });

        $todasFechas = $fechasDesdeCampo->merge($fechasDesdeHorario)->unique()->sort()->values();

        $fechasProximas = $todasFechas
            ->filter(function ($fecha) use ($hoy) {
                try {
                    return Carbon::parse($fecha)->gte($hoy);
                } catch (\Throwable $e) {
                    return false;
                }
            })
            ->values();

        // Formatear horario
        $horarioRaw = $actividad->horario;
        $horarioFormateado = '';
        if (is_array($horarioRaw)) {
            $partes = [];
            foreach ($horarioRaw as $item) {
                if (is_string($item)) {
                    $partes[] = trim($item);

                    continue;
                }
                if (! is_array($item)) {
                    continue;
                }
                $inicio = $item['horaInicio'] ?? $item['hora_inicio'] ?? null;
                $fin = $item['horaFin'] ?? $item['hora_fin'] ?? null;
                $parte = trim(implode(' - ', array_filter([$inicio, $fin])));
                if ($parte !== '') {
                    $partes[] = $parte;
                }
            }
            $horarioFormateado = implode(' / ', $partes);
        } elseif (is_string($horarioRaw)) {
            $horarioFormateado = $horarioRaw;
        }

        $data = [
            'id' => $actividad->id,
            'slug' => $actividad->slug,
            'activo' => (int) $actividad->activo,
            'switch_institucion' => $actividad->switch_institucion,
            'fechas' => $todasFechas->all(),
            'cantidad_dias' => $actividad->cantidad_dias,
            'tipo_actividad' => $actividad->tipoActividad->name ?? null,
            'nombre_actividad' => $actividad->nombreActividad->name ?? null,
            'title' => $actividad->tema,
            'tema' => $actividad->tema,
            'modalidad' => $actividad->modalidad->name ?? null,
            'descripcion' => $actividad->descripcion,
            'region' => $actividad->regionRel->name ?? $actividad->region,
            'provincia' => $actividad->provinciaRel->name ?? $actividad->provincia,
            'distrito' => $actividad->distritoRel->name ?? $actividad->distrito,
            'direccion' => $actividad->lugar,
            'horario' => $horarioFormateado,
            'entidad_organizadora' => $actividad->entidad_organizadora,
            'entidad_aliada' => $actividad->entidad_aliada,
            'mypes_beneficiadas' => $actividad->mypes_beneficiadas,
            'total_participantes' => $actividad->total_participantes,
            'link' => $actividad->link,
            'url' => $actividad->whatsapp?->url,
            'asesor' => $actividad->representante
                ? mb_strtoupper(trim("{$actividad->representante->name} {$actividad->representante->lastname}"), 'UTF-8')
                : null,
        ];

        return response()->json([
            'status' => 200,
            'message' => 'Detalle de Compras MYPErú obtenido correctamente.',
            'data' => $data,
        ]);
    }
}
