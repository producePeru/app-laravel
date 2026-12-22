<?php

namespace App\Http\Controllers\Download;

use App\Http\Controllers\Controller;
use App\Models\Convenio;
use App\Services\ConvenioCortes;
use Carbon\Carbon;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Style\Color;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DownloadConvenioController extends Controller
{
    /**
     * Reporte de seguimiento y evaluación del convenio en el formato de la
     * plantilla template-convenio-compromisos.xlsx.
     *
     * - B3: nombre del convenio.
     * - Compromisos dinámicos por tipo (produce / contraparte / partes):
     *   se agregan las filas necesarias copiando el estilo de la plantilla.
     * - Columna G: un link por evidencia (PhpSpreadsheet solo admite un
     *   hyperlink por celda: se enlaza el primer archivo y los demás van
     *   como texto en líneas separadas).
     */
    public function exportReporte(Request $request, $id)
    {
        $filtroPeriodo = $request->get('periodo', []);
        if (! is_array($filtroPeriodo)) {
            $filtroPeriodo = [];
        }
        $filtroCrudo = $request->get('filtro', 'todos');
        $filtroRealizados = match (strtolower((string) (is_array($filtroCrudo) ? ($filtroCrudo['filtro'] ?? 'todos') : $filtroCrudo))) {
            'si', 'sí', 's' => 'si',
            'no', 'n' => 'no',
            default => 'todos',
        };

        $convenio = Convenio::with([
            'contactos',
            'compromisos.avances.medios',
            'compromisos.medios',
            'compromisos.planesTrabajo.evidencias',
            'compromisos.planesTrabajo.actividad:id,tema,slug,fechas,tipo_actividad_id,nombre_actividad_id',
            'compromisos.planesTrabajo.actividad.tipoActividad:id,name',
            'compromisos.planesTrabajo.actividad.nombreActividad:id,name',
            'adendas',
            'gestion',
        ])->find($id);

        if (! $convenio) {
            return response()->json([
                'status' => 404,
                'message' => 'Convenio no encontrado.',
            ], 404);
        }

        $templatePath = storage_path('app/plantillas/template-convenio-compromisos.xlsx');

        if (! file_exists($templatePath)) {
            return response()->json([
                'status' => 404,
                'message' => 'Plantilla no encontrada.',
            ], 404);
        }

        $reader = IOFactory::createReader('Xlsx');
        $reader->setIncludeCharts(true);
        $spreadsheet = $reader->load($templatePath);
        $sheet = $spreadsheet->getSheetByName('Convenio INDECOPI') ?? $spreadsheet->getActiveSheet();

        $fmtFecha = fn ($v) => $v ? Carbon::parse($v)->format('d/m/Y') : '';

        $sheet->setCellValue('B3', $convenio->nombre_convenio);
        $sheet->setCellValue('B4', $fmtFecha($convenio->fecha_emision));

        $culminacion = $fmtFecha($convenio->vencimiento);
        $maxAdenda = collect($convenio->adendas)->map(fn ($a) => $a->hasta)->filter()->max();
        if ($maxAdenda) {
            $culminacion .= "\nAmpliación de adenda hasta ".Carbon::parse($maxAdenda)->format('d/m/Y').'.';
        }
        $sheet->setCellValue('F4', $culminacion);

        if ($convenio->plazo_renovacion_anios) {
            $sheet->setCellValue(
                'B5',
                $convenio->plazo_renovacion_anios.' AÑOS contados a partir de la fecha de la última firma'
            );
        }

        $sheet->setCellValue('B6', 'UNIDAD DE GESTIÓN DE SERVICIOS EMPRESARIALES - UGSE');

        $sheet->setCellValue('B7', $this->textoContactos($convenio, ['repProduce', 'coordProduce']));
        $sheet->setCellValue('B8', $this->textoContactos($convenio, ['repContraparte', 'repContraparte2', 'coordContraparte', 'coordContraparte2']));
        $sheet->setCellValue('B9', $convenio->estado);

        $tienePlan = $convenio->gestion && ($convenio->gestion->plan_validado || $convenio->gestion->plan_actividades);
        $sheet->setCellValue('C10', $tienePlan ? 'X' : '');
        $sheet->setCellValue('E10', $tienePlan ? '' : 'X');

        $corteFiltro = null;
        $rangoFiltro = null;

        if (($filtroPeriodo['tipo'] ?? null) === 'corte' && isset($filtroPeriodo['corte'])) {
            $corteFiltro = $filtroPeriodo['corte'];
        } elseif (($filtroPeriodo['tipo'] ?? null) === 'rango') {
            $rangoFiltro = [
                'desde' => $filtroPeriodo['desde'] ?? null,
                'hasta' => $filtroPeriodo['hasta'] ?? null,
            ];
        }

        $resumenCortes = ConvenioCortes::resumen($convenio);

        if ($corteFiltro !== null) {
            $corteSeleccionado = collect($resumenCortes['cortes'])->firstWhere('numero', $corteFiltro);
            $rangoFiltro = [
                'desde' => $filtroPeriodo['desde'] ?? $corteSeleccionado['desde'] ?? null,
                'hasta' => $filtroPeriodo['hasta'] ?? $corteSeleccionado['hasta'] ?? null,
            ];
        }

        $corteActual = $resumenCortes['corte_actual'] ?? null;
        $desdeFiltro = $rangoFiltro['desde'] ? Carbon::parse($rangoFiltro['desde'])->startOfDay() : null;
        $hastaFiltro = $rangoFiltro['hasta'] ? Carbon::parse($rangoFiltro['hasta'])->endOfDay() : null;

        foreach ($convenio->compromisos as $compromiso) {
            foreach ($compromiso->planesTrabajo as $plan) {
                $fecha = $plan->fecha ?? collect($plan->actividad ? $plan->actividad->fechas : [])
                    ->filter(fn ($valor) => is_string($valor) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $valor))
                    ->sort()->first() ?? $plan->created_at?->toDateString();
                $corte = $fecha ? collect($resumenCortes['cortes'])->first(fn ($periodo) =>
                    (! $periodo['desde'] || $fecha >= $periodo['desde'])
                    && (! $periodo['hasta'] || $fecha <= $periodo['hasta'])) : null;

                $plan->setAttribute('fecha_seguimiento', $fecha);
                $plan->setAttribute('corte', $corte ? $corte['numero'] : null);
            }
        }

        $institucion = mb_strtoupper(trim((string) $convenio->institucion), 'UTF-8') ?: 'CONTRAPARTE';
        $secciones = [
            ['tipo' => 'produce', 'header' => 11, 'primera' => 12, 'titulo' => '9. COMPROMISOS PNTE'],
            ['tipo' => 'contraparte', 'header' => 13, 'primera' => 14, 'titulo' => "10. COMPROMISOS {$institucion}"],
            ['tipo' => 'partes', 'header' => 15, 'primera' => 16, 'titulo' => '11. COMPROMISOS DE LAS PARTES'],
        ];

        $porTipo = collect($convenio->compromisos)->groupBy('tipo');
        $desplazamiento = 0;

        foreach ($secciones as $sec) {
            $items = ($porTipo[$sec['tipo']] ?? collect())->sortBy('orden')->values();

            $headerRow = $sec['header'] + $desplazamiento;
            $primeraRow = $sec['primera'] + $desplazamiento;

            $sheet->setCellValue("A{$headerRow}", $sec['titulo']);

            $total = max($items->count(), 1);
            $extras = $total - 1;
            if ($extras > 0) {
                $sheet->insertNewRowBefore($primeraRow + 1, $extras);
                for ($r = $primeraRow; $r < $primeraRow + $total; $r++) {
                    $sheet->mergeCells("A{$r}:D{$r}");
                    $sheet->duplicateStyle($sheet->getStyle("A{$primeraRow}:G{$primeraRow}"), "A{$r}:G{$r}");
                }
                $desplazamiento += $extras;
            } else {
                $sheet->mergeCells("A{$primeraRow}:D{$primeraRow}");
            }

            if ($items->isEmpty()) {
                $this->pintarFilaCompromiso($sheet, $primeraRow, '', '', '', collect());

                continue;
            }

            $filaActual = $primeraRow;
            foreach ($items as $i => $item) {
                $letra = chr(97 + ($item->orden > 0 ? $item->orden - 1 : $i) % 26).') ';

                $avance = null;
                if ($corteFiltro !== null) {
                    $avance = $item->avances->firstWhere('corte', $corteFiltro);
                }
                if (! $avance && $desdeFiltro && $hastaFiltro) {
                    $avance = $item->avances->first(function ($a) use ($desdeFiltro, $hastaFiltro) {
                        $aDesde = $a->desde ? Carbon::parse($a->desde)->startOfDay() : null;
                        $aHasta = $a->hasta ? Carbon::parse($a->hasta)->endOfDay() : null;

                        if ($aDesde && $aHasta) {
                            return $aDesde->lessThanOrEqualTo($hastaFiltro)
                                && $aHasta->greaterThanOrEqualTo($desdeFiltro);
                        }

                        return $a->fecha ? Carbon::parse($a->fecha)->between($desdeFiltro, $hastaFiltro) : false;
                    });
                }
                if (! $avance && $corteFiltro === null && ! $desdeFiltro && $corteActual !== null) {
                    $avance = $item->avances->firstWhere('corte', $corteActual);
                }

                if ($desdeFiltro && $hastaFiltro) {
                    $planesDelCorte = collect($item->planesTrabajo)->filter(function ($plan) use ($desdeFiltro, $hastaFiltro) {
                        $fechaStr = $plan->fecha_seguimiento;
                        if (! $fechaStr) return false;
                        return Carbon::parse($fechaStr)->between($desdeFiltro, $hastaFiltro);
                    });
                } elseif ($corteFiltro !== null) {
                    $planesDelCorte = collect($item->planesTrabajo)->where('corte', $corteFiltro);
                } else {
                    $planesDelCorte = collect($item->planesTrabajo);
                }

                $realizado = $planesDelCorte->isNotEmpty()
                    ? 'SÍ'
                    : ($avance ? ($avance->realizado ?? ($item->realizado ?? '')) : '');

                $esRealizado = $realizado === 'SÍ';

                if ($filtroRealizados !== 'todos' && $filtroRealizados !== ($esRealizado ? 'si' : 'no')) {
                    continue;
                }

                $actividad = $this->generarActividadTexto($planesDelCorte);

                $medios = $avance
                    ? collect($avance->medios)
                    : collect();

                if ($planesDelCorte->isNotEmpty()) {
                    $medios = $planesDelCorte->flatMap(fn ($plan) => collect($plan->evidencias));
                } else {
                    $medios = $medios->concat(
                        collect($item->medios)->filter(fn ($m) => is_null($m->avance_id))->values()
                    )->values();
                }

                $this->pintarFilaCompromiso(
                    $sheet,
                    $filaActual,
                    $letra.$item->compromiso,
                    $realizado,
                    $actividad,
                    $medios
                );
                $filaActual++;
            }
        }

        $writer = new Xlsx($spreadsheet);
        $writer->setIncludeCharts(true);
        $writer->setPreCalculateFormulas(false);

        $nombre = 'reporte-convenio-'.$convenio->id.'-'.now()->format('Ymd_His').'.xlsx';

        return new StreamedResponse(
            function () use ($writer) {
                $writer->save('php://output');
            },
            200,
            [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.$nombre.'"',
                'Cache-Control' => 'max-age=0',
            ]
        );
    }

    private function generarActividadTexto($planesDelCorte)
    {
        $planes = $planesDelCorte->values();
        if ($planes->isEmpty()) {
            return '';
        }

        $rt = new RichText();
        $primer = true;
        foreach ($planes as $plan) {
            if (! $primer) {
                $rt->createTextRun("\n");
            }
            $primer = false;

            $tipo = $plan->tipo === 'capacitacion' ? 'Capacitación' : ($plan->tipo === 'reunion' ? 'Reunión' : ($plan->tipo === 'difusion' ? 'Difusión' : $plan->tipo));
            $run = $rt->createTextRun($tipo);
            $run->getFont()->setBold(true)->setColor(new Color(Color::COLOR_RED));

            $texto = $this->formatearPlanTexto($plan);
            $rt->createTextRun($texto);
        }

        return $rt;
    }

    private function formatearPlanTexto($plan): string
    {
        if ($plan->tipo === 'capacitacion') {
            $tema = $plan->actividad ? $plan->actividad->tema : '';
            $tema = $tema ?: $plan->tipo_capacitacion ?: $plan->tema ?: '';
            $tipoAct = $plan->actividad ? $plan->actividad->tipoActividad->name : '';
            $nombreAct = $plan->actividad ? $plan->actividad->nombreActividad->name : '';
            $detalles = trim(implode(' ', array_filter([$tipoAct, $nombreAct])));
            if ($detalles) {
                $tema = $tema . ' (' . $detalles . ')';
            }
            return ": " . $tema;
        }

        if ($plan->tipo === 'reunion') {
            $detalles = [];
            if ($plan->fecha_seguimiento) {
                $detalles[] = Carbon::parse($plan->fecha_seguimiento)->format('d/m/Y');
            }
            if ($plan->hora) {
                $detalles[] = substr($plan->hora, 0, 5);
            }
            if ($plan->modalidad === 'presencial') {
                $detalles[] = 'Presencial';
            } elseif ($plan->modalidad === 'virtual') {
                $detalles[] = 'Virtual';
            } elseif ($plan->modalidad) {
                $detalles[] = ucfirst($plan->modalidad);
            }
            if ($plan->tema) {
                $detalles[] = $plan->tema;
            }
            if ($plan->pautas) {
                $detalles[] = $plan->pautas;
            }

            $detalleStr = implode(' · ', $detalles);

            return ': ' . ($plan->tema ?: '') . ($detalleStr ? "\n" . $detalleStr : '');
        }

        if ($plan->tipo === 'difusion') {
            $detalles = [];
            if ($plan->fecha_seguimiento) {
                $detalles[] = Carbon::parse($plan->fecha_seguimiento)->format('d/m/Y');
            }
            if ($plan->hora) {
                $detalles[] = substr($plan->hora, 0, 5);
            }

            $medioMap = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'tiktok' => 'TikTok'];
            $medio = $medioMap[$plan->medio] ?? $plan->medio;
            $detalles[] = $medio;

            if ($plan->enlace) {
                $detalles[] = $plan->enlace;
            }

            $descripcion = $plan->descripcion ?: $plan->tema ?: '';
            if ($descripcion) {
                $detalles[] = $descripcion;
            }

            return ': ' . implode(' · ', $detalles);
        }

        return '';
    }

    private function textoContactos(Convenio $convenio, array $tipos): string
    {
        $lineas = [];
        foreach ($tipos as $tipo) {
            foreach ($convenio->contactos->where('tipo', $tipo) as $c) {
                $dato = trim(implode(' ', array_filter([$c->nombre, $c->celular])));
                if ($c->correo) {
                    $dato .= ($dato !== '' ? ' - ' : '').$c->correo;
                }
                if ($dato !== '') {
                    $lineas[] = $dato;
                }
            }
        }

        return $lineas !== [] ? implode("\n", $lineas) : 'No registrado';
    }

    private function pintarFilaCompromiso($sheet, int $r, string $texto, $realizado, $actividad, $medios): void
    {
        $sheet->setCellValue("A{$r}", $texto);
        $sheet->setCellValue("E{$r}", $realizado);

        $cellF = $sheet->getCell("F{$r}");
        if ($actividad instanceof RichText) {
            $cellF->setValue($actividad);
        } else {
            $cellF->setValue($actividad);
        }

        $cellG = $sheet->getCell("G{$r}");
        if ($medios->isNotEmpty()) {
            $rt = $this->richTextMedios($medios, $cellG);
            $cellG->setValue($rt);
        } else {
            $cellG->setValue('');
        }

        foreach (["A{$r}", "E{$r}", "F{$r}", "G{$r}"] as $coord) {
            $sheet->getStyle($coord)->getAlignment()->setWrapText(true)->setVertical('top');
        }

        $lineasA = max(1, (int) ceil(mb_strlen($texto) / 85));
        $lineasF = max(1, (int) ceil(mb_strlen((string) $actividad) / 45));
        $lineasG = max(1, $medios->count() + 1);
        $sheet->getRowDimension($r)->setRowHeight(max(30, max($lineasA, $lineasF, $lineasG) * 15));
    }

    private function richTextMedios($medios, $cellG = null): RichText
    {
        $rt = new RichText();
        $mediosArray = $medios->values()->toArray();
        $primero = $medios->first();

        foreach ($mediosArray as $i => $m) {
            $run = $rt->createTextRun(($i > 0 ? "\n" : '').($i + 1).') '.($m['nombre_original'] ?? $m->nombre_original ?? ''));
            $run->getFont()->setColor(new Color(Color::COLOR_BLUE))->setUnderline(true)->setSize(10);
        }

        if ($primero && $cellG) {
            $cellG->getHyperlink()->setUrl(asset($primero->ruta));
        }

        return $rt;
    }
}