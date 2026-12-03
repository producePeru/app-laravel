<?php

namespace App\Http\Controllers\Download;

use App\Exports\AttendanceListSlugExport;
// use App\Exports\AttendanceListExport;
use App\Http\Controllers\Controller;
use App\Models\ActividadPnte;
use App\Models\Attendance;
use App\Models\AttendanceList;
use App\Models\City;
use App\Models\District;
use App\Models\EmpresarioActividad;
use App\Models\MPAttendance;
use App\Models\People;
use App\Models\PntTest;
use App\Models\Province;
use App\Models\Question;
use App\Models\SedQuestion;
use App\Models\sedQuestionAnswer;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Settings;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

Carbon::setLocale('es');

class DownloadAttendanceController extends Controller
{
    public function exportAttendance(Request $request)
    {
        try {
            ini_set('memory_limit', '2G');
            set_time_limit(300);

            $user = Auth::user();

            $actividades = ActividadPnte::with([
                'tipoActividad:id,name',
                'nombreActividad:id,name',
                'regionRel:id,name',
                'provinciaRel:id,name',
                'distritoRel:id,name',
                'representante:id,name,lastname,middlename',
                'modalidad:id,name',
                'registradoPor:id,name,lastname,middlename',
            ])
                ->select([
                    'id', 'unidad', 'mes', 'fechas', 'cantidad_dias',
                    'tipo_actividad_id', 'nombre_actividad_id', 'tema',
                    'region', 'provincia', 'distrito', 'lugar',
                    'entidad_organizadora', 'entidad_aliada', 'representante_id',
                    'requiere_pasaje', 'monto_gasto', 'mypes_beneficiadas',
                    'modalidad_id', 'total_participantes', 'total_asesorias',
                    'total_formalizaciones', 'slug', 'cancelado', 'reprogramado',
                    'registrado_por_id', 'tipo_mercado', 'tipo_gestion', 'especial', 'created_at',
                ])
                ->addSelect([
                    'inscritos' => EmpresarioActividad::selectRaw('COUNT(*)')
                        ->whereColumn('empresario_actividad.slug', 'actividades_pnte.slug'),
                ])
                ->when($request->filled('unidad'), function ($q) use ($request) {
                    $q->where('unidad', $request->input('unidad'));
                })
                ->when($user->rol == 2, function ($q) use ($user) {
                    $q->where('representante_id', $user->id);
                })
                ->when($request->filled('year'), function ($q) use ($request) {
                    $q->where('fechas', 'LIKE', "%{$request->input('year')}%");
                })
                ->when($request->filled('rangeDate'), function ($q) use ($request) {
                    [$from, $to] = $request->input('rangeDate');
                    $current = Carbon::parse($from);
                    $end = Carbon::parse($to);

                    $q->where(function ($query) use ($current, $end) {
                        while ($current->lte($end)) {
                            $query->orWhere('fechas', 'LIKE', "%{$current->format('Y-m-d')}%");
                            $current->addDay();
                        }
                    });
                })
                ->when($request->filled('city'), function ($q) use ($request) {
                    $q->where('region', $request->input('city'));
                })
                ->when($request->filled('tipo_actividad_id'), function ($q) use ($request) {
                    $q->where('tipo_actividad_id', $request->input('tipo_actividad_id'));
                })
                ->when($request->filled('pnte'), function ($q) use ($request) {
                    $q->where('tipo_actividad_id', $request->input('pnte'));
                })
                ->when($request->filled('nombre_actividad_id'), function ($q) use ($request) {
                    $q->where('nombre_actividad_id', $request->input('nombre_actividad_id'));
                })
                ->when($request->filled('nombre_actividades'), function ($q) use ($request) {
                    $nombreActividades = $request->input('nombre_actividades');

                    if (is_string($nombreActividades)) {
                        $nombreActividades = explode(',', $nombreActividades);
                    }

                    $nombreActividades = array_values(array_filter((array) $nombreActividades, static function ($id) {
                        return $id !== null && $id !== '';
                    }));

                    if ($nombreActividades) {
                        $q->whereIn('nombre_actividad_id', $nombreActividades);
                    }
                })
                ->when($request->filled('name'), function ($q) use ($request) {
                    $name = trim($request->input('name'));
                    $q->where('tema', 'LIKE', "%{$name}%");
                })
                ->when($request->filled('asesor') && $user->rol == 1, function ($q) use ($request) {
                    $q->where('representante_id', $request->input('asesor'));
                })
                // Ã¢Å“â€¦ FILTRO: aprobar Ã¢â€ â€™ activo (0 = No aprobados, 1 = Aprobados)
                // NOTA: no usar filled() porque es false cuando vale 0
                ->when($request->has('aprobar') && $request->input('aprobar') !== null && $request->input('aprobar') !== '', function ($q) use ($request) {
                    $q->where('activo', (int) $request->input('aprobar'));
                })
                ->get()
                ->sortByDesc(function ($actividad) {
                    $fechas = is_array($actividad->fechas)
                        ? $actividad->fechas
                        : json_decode($actividad->fechas, true);

                    return collect($fechas)->max();
                })
                ->values();

            $templatePath = storage_path('app/plantillas/attendance_template.xlsx');
            $spreadsheet = IOFactory::load($templatePath);
            $sheet = $spreadsheet->getActiveSheet();

            $startRow = 2;
            $rows = [];

            foreach ($actividades as $index => $item) {
                $fechas = is_array($item->fechas)
                    ? $item->fechas
                    : json_decode($item->fechas, true);

                $fechaMin = collect($fechas)->min();
                $fechaMax = collect($fechas)->max();
                $today = Carbon::today();

                // Ã°Å¸â€ºÂ¡Ã¯Â¸Â ProtecciÃƒÂ³n: evita Carbon::parse(null) si no hay fechas vÃƒÂ¡lidas
                $fechaMinFmt = $fechaMin ? Carbon::parse($fechaMin)->format('d/m/Y') : '-';
                $fechaMaxFmt = $fechaMax ? Carbon::parse($fechaMax)->format('d/m/Y') : '-';
                $mesFmt = $fechaMin ? strtoupper(Carbon::parse($fechaMin)->translatedFormat('F')) : '-';

                if ($item->inscritos > 0) {
                    $estado = '4. FINALIZADOS';
                } elseif ($fechaMax && Carbon::parse($fechaMax)->lt($today)) {
                    $estado = '3. PENDIENTE DE RESULTADOS';
                } elseif (Carbon::parse($item->created_at)->isToday()) {
                    $estado = '1. PROGRAMACION DIARIA';
                } else {
                    $estado = '2. PROGRAMACION CONSOLIDADA';
                }

                $estadoActividad = $item->cancelado
                    ? 'CANCELADO'
                    : ($item->reprogramado ? 'REPROGRAMADO' : 'EN CURSO');

                $representante = $item->representante
                    ? strtoupper($item->representante->lastname.' '.$item->representante->middlename.', '.$item->representante->name)
                    : null;

                $registradoPor = $item->registradoPor
                    ? strtoupper($item->registradoPor->name.' '.$item->registradoPor->lastname.' '.$item->registradoPor->middlename)
                    : null;

                $rows[] = [
                    $index + 1,
                    match ($item->unidad) {
                        1 => 'UGO', 2 => 'UGSE', 3 => 'UGSECO', default => '',
                    },
                    $mesFmt,
                    $fechaMinFmt,
                    $fechaMaxFmt,
                    $item->cantidad_dias,
                    $item->tipoActividad->name ?? '-',
                    $item->nombreActividad->name ?? '-',
                    strtoupper($item->tema ?? '-'),
                    $item->regionRel->name ?? null,
                    $item->provinciaRel->name ?? null,
                    $item->distritoRel->name ?? null,
                    $item->lugar ?? null,
                    strtoupper($item->entidad_organizadora ?? '-'),
                    strtoupper($item->entidad_aliada ?? '-'),
                    $representante,
                    $item->requiere_pasaje ? 'SI' : 'NO',
                    $item->monto_gasto ?? 0,
                    $item->mypes_beneficiadas ?? 0,
                    $item->modalidad->name ?? null,
                    $item->tipo_mercado === null ? null : ($item->tipo_mercado == 1 ? 'MAYORISTA' : 'MINORISTA'),
                    $item->tipo_gestion === null ? null : ($item->tipo_gestion == 1 ? 'MUNICIPAL' : 'PRIVADA'),
                    $item->inscritos > 0 ? 'CON LISTA' : 'SIN LISTA',
                    $item->inscritos ?? 0,
                    $item->total_asesorias ?? 0,
                    $item->total_formalizaciones ?? 0,
                    $estado,
                    Carbon::parse($item->created_at)->format('d/m/Y'),
                    'https://reporte.soportepnte.com/admin/actividades-ugo/eventos-inscritos/'.$item->slug,
                    'https://soportepnte.com/actividades-ugo/'.$item->slug,
                    $registradoPor,
                    $estadoActividad,
                    $item->especial === 'FEN SI' ? 'FEN SI' : null,
                ];
            }

            $sheet->setCellValue('AG1', 'FEN');
            $sheet->duplicateStyle($sheet->getStyle('AF1'), 'AG1');
            $sheet->fromArray($rows, null, 'A'.$startRow);

            unset($actividades, $rows);

            // Ã°Å¸â€ºÂ¡Ã¯Â¸Â Blindaje: recorre TODAS las fÃƒÂ³rmulas del template y neutraliza
            // cualquiera que falle al calcularse (evita "Formula Error" al guardar)
            foreach ($spreadsheet->getAllSheets() as $sheetIter) {
                foreach ($sheetIter->getRowIterator() as $row) {
                    $cellIterator = $row->getCellIterator();
                    $cellIterator->setIterateOnlyExistingCells(true);

                    foreach ($cellIterator as $cell) {
                        if ($cell->getDataType() === \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_FORMULA) {
                            try {
                                $cell->getCalculatedValue();
                            } catch (\Throwable $e) {
                                \Log::warning('FÃƒÂ³rmula invÃƒÂ¡lida neutralizada en export attendance', [
                                    'sheet' => $sheetIter->getTitle(),
                                    'cell' => $cell->getCoordinate(),
                                    'formula' => $cell->getValue(),
                                    'error' => $e->getMessage(),
                                ]);

                                $cell->setValueExplicit(
                                    '',
                                    \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING
                                );
                            }
                        }
                    }
                }
            }

            $writer = new Xlsx($spreadsheet);
            // Ya no recalcula fÃƒÂ³rmulas rotas: fueron neutralizadas arriba,
            // asÃƒÂ­ que aquÃƒÂ­ SÃƒÂ podemos desactivar el recÃƒÂ¡lculo con seguridad
            $writer->setPreCalculateFormulas(false);

            return new StreamedResponse(
                function () use ($writer) {
                    $writer->save('php://output');
                },
                200,
                [
                    'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'Content-Disposition' => 'attachment; filename="actividades_pnte_'.now()->format('Ymd_His').'.xlsx"',
                ]
            );
        } catch (\Throwable $e) {
            \Log::error('Error exportAttendance: '.$e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'message' => 'OcurriÃƒÂ³ un error al generar el reporte',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function exportInscritosPorSlug($slug)
    {
        set_time_limit(0);
        ini_set('memory_limit', '1024M');

        // EVENTO

        $actividad = ActividadPnte::with([
            'tipoActividad:id,name',
            'nombreActividad:id,name',
            'regionRel:id,name',
            'provinciaRel:id,name',
            'distritoRel:id,name',
            'representante:id,name,lastname,middlename',
        ])
            ->where('slug', $slug)
            ->first();

        if (! $actividad) {
            return response()->json([
                'status' => 404,
                'message' => 'Actividad no encontrada',
            ], 404);
        }

        // QUERY INSCRITOS

        $query = EmpresarioActividad::with([
            'empresario' => function ($q) {
                $q->select([
                    'id',
                    'ruc',
                    'razon_social',
                    'nombre_comercial',
                    'sector_economico_id',
                    'rubro_id',
                    'actividad_comercial_nombre',
                    'region_id',
                    'provincia_id',
                    'distrito_id',
                    'direccion',
                    'pais_id',
                    'tipo_documento_id',
                    'numero_dni',
                    'apellido_paterno',
                    'apellido_materno',
                    'nombres',
                    'genero_id',
                    'discapacidad',
                    'celular',
                    'correo_electronico',

                    'nombre_mercado',
                ]);
            },

            'empresario.tipoDocumento:id,avr',
            'empresario.pais:id,name',
            'empresario.genero:id,avr',
            'empresario.region:id,name',
            'empresario.provincia:id,name',
            'empresario.distrito:id,name',

            // Ã°Å¸â€Â¥ ESTOS FALTABAN
            'empresario.sectorEconomico:id,name',
            'empresario.rubro:id,name',

        ])
            ->where('slug', $slug)
            ->orderByDesc('created_at');

        // TEMPLATE

        $templatePath = storage_path('app/plantillas/ugo_eventos_lista_registrados_template.xlsx');

        if (! file_exists($templatePath)) {
            return response()->json([
                'status' => 404,
                'message' => 'Plantilla no encontrada',
            ], 404);
        }

        $spreadsheet = IOFactory::load($templatePath);
        $sheet = $spreadsheet->getActiveSheet();

        // START

        $row = 3;
        $index = 1;

        $query->chunk(1000, function ($items) use (
            &$row,
            &$index,
            $sheet,
            $actividad
        ) {

            foreach ($items as $item) {

                $e = $item->empresario;

                $col = 'D';

                // NRO
                $sheet->setCellValue("{$col}{$row}", $index++);
                $col++;

                // FECHAS
                $sheet->setCellValue(
                    "{$col}{$row}",
                    collect($actividad->fechas ?? [])
                        ->map(fn ($f) => Carbon::parse($f)->format('d/m/Y'))
                        ->implode(' - ')
                );
                $col++;

                // TIPO ACTIVIDAD
                $sheet->setCellValue("{$col}{$row}", $actividad->tipoActividad?->name);
                $col++;

                // NOMBRE ACTIVIDAD
                $sheet->setCellValue("{$col}{$row}", $actividad->nombreActividad?->name);
                $col++;

                // TEMA
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($actividad->tema ?? '', 'UTF-8'));
                $col++;

                // REGION
                $sheet->setCellValue("{$col}{$row}", $actividad->regionRel?->name);
                $col++;

                // PROVINCIA
                $sheet->setCellValue("{$col}{$row}", $actividad->provinciaRel?->name);
                $col++;

                // DISTRITO
                $sheet->setCellValue("{$col}{$row}", $actividad->distritoRel?->name);
                $col++;

                // LUGAR
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($actividad->lugar ?? '', 'UTF-8'));
                $col++;

                // REPRESENTANTE
                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper(
                        trim(
                            ($actividad->representante?->name ?? '').' '.
                                ($actividad->representante?->lastname ?? '').' '.
                                ($actividad->representante?->middlename ?? '')
                        ),
                        'UTF-8'
                    )
                );
                $col++;

                // RUC
                $sheet->setCellValue("{$col}{$row}", $e?->ruc ?? '');
                $col++;

                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->razon_social ?? '', 'UTF-8'));
                $col++;

                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->nombre_comercial ?? '', 'UTF-8'));
                $col++;

                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->sectorEconomico?->name ?? '', 'UTF-8'));
                $col++;

                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->rubro?->name ?? '', 'UTF-8'));
                $col++;

                // ACTIVIDAD COMERCIAL
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->actividad_comercial_nombre ?? '', 'UTF-8'));
                $col++;

                // REGION (empresario)
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->region?->name ?? '', 'UTF-8'));
                $col++;

                // PROVINCIA (empresario)
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->provincia?->name ?? '', 'UTF-8'));
                $col++;

                // DISTRITO (empresario)
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->distrito?->name ?? '', 'UTF-8'));
                $col++;

                // DIRECCIÃƒâ€œN
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->direccion ?? '', 'UTF-8'));
                $col++;

                // TIPO DOCUMENTO
                $sheet->setCellValue("{$col}{$row}", $e?->tipoDocumento?->avr ?? '');
                $col++;

                // NRO DOCUMENTO
                $sheet->setCellValue("{$col}{$row}", $e?->numero_dni ?? '');
                $col++;

                // APELLIDO PATERNO
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper(trim($e?->apellido_paterno ?? ''), 'UTF-8'));
                $col++;

                // APELLIDO MATERNO
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper(trim($e?->apellido_materno ?? ''), 'UTF-8'));
                $col++;

                // NOMBRES
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->nombres ?? '', 'UTF-8'));
                $col++;

                // GÃƒâ€°NERO
                $sheet->setCellValue("{$col}{$row}", $e?->genero?->avr ?? '');
                $col++;

                // DISCAPACIDAD
                $sheet->setCellValue("{$col}{$row}", ($e?->discapacidad) ? 'SI' : 'NO');
                $col++;

                // CELULAR
                $sheet->setCellValue("{$col}{$row}", $e?->celular ?? '');
                $col++;

                // CORREO
                $sheet->setCellValue("{$col}{$row}", $e?->correo_electronico ?? '');
                $col++;

                // PAIS
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->pais?->name ?? '', 'UTF-8'));
                $col++;

                // FECHA NACIMIENTO
                $sheet->setCellValue(
                    "{$col}{$row}",
                    $e?->fecha_nacimiento ? Carbon::parse($e->fecha_nacimiento)->format('d/m/Y') : ''
                );
                $col++;

                // Ã‚Â¿SE BRINDÃƒâ€œ ASESORÃƒÂA AL USUARIO DURANTE LA ACTIVIDAD?
                $sheet->setCellValue("{$col}{$row}", $item->personal_asesoria == 1 ? 'SI' : '');
                $col++;

                // Ã‚Â¿SE FORMALIZO AL USUARIO DURANTE LA ACTIVIDAD?
                $sheet->setCellValue("{$col}{$row}", $item->personal_formalizacion == 1 ? 'SI' : '');
                $col++;

                // MERCADO AL QUE PERTENECE
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->nombre_mercado ?? '', 'UTF-8'));
                $col++;

                $row++;
            }
        });

        // DOWNLOAD

        return new StreamedResponse(function () use ($spreadsheet) {

            $writer = new Xlsx($spreadsheet);

            // Ã°Å¸â€Â¥ mejora rendimiento
            $writer->setPreCalculateFormulas(false);

            $writer->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="lista-inscritos-ugo.xlsx"',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    public function exportFortaleceTuMercado($slug)
    {

        $attendance = Attendance::where('slug', $slug)->first();

        if (! $attendance) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $asesor = People::find($attendance->people_id);
        $region = City::find($attendance->city_id);
        $province = Province::find($attendance->province_id);
        $district = District::find($attendance->district_id);

        $query = AttendanceList::with([
            'typedocument:id,name',
            'gender:id,name,avr',
            'economicsector:id,name',
            // 'comercialactivity:id,name',
            'list',
        ])->where('attendancelist_id', $attendance->id)
            ->orderBy('created_at', 'desc');

        $data = $query->get();

        $result = $data->map(function ($item, $index) use ($attendance, $region, $province, $district) {
            return [
                'index' => $index + 1,
                'fechaCapacitacion' => Carbon::parse($item->startDate)->format('d/m/Y'),
                'name' => mb_strtoupper($item->name, 'UTF-8'),
                'lastName' => mb_strtoupper($item->lastname, 'UTF-8'),
                'middleName' => mb_strtoupper($item->middlename, 'UTF-8'),
                'documentType' => $item->typedocument->name,
                'numberDocument' => $item->documentnumber,
                'gender' => mb_strtoupper($item->gender->avr, 'UTF-8'),
                'email' => $item->email ? $item->email : '-',
                'phone' => $item->phone ?? '-',
                'ruc' => $item->ruc ?? '-',
                'region' => $region->name,
                'provincia' => $province->name,
                'distrito' => $district->name,
                'comercialActivity' => $item->comercialActivity ?? '-',            // rubro *
                'tema' => $item->list->title,                                      // Tema de la capacitaciÃƒÂ³n *
                'place' => $attendance->address ?? '-',
                'mercadoPertenece' => $item->mercado ?? '-',
            ];
        });

        // return Excel::download(new AttendanceListSlugExport($result), 'attendance.xlsx');

        $templatePath = storage_path('app/plantillas/fortalece_tu_mercado_template.xlsx');
        $spreadsheet = IOFactory::load($templatePath);
        $sheet = $spreadsheet->getActiveSheet();

        $startRow = 2;
        foreach ($result as $i => $resultRow) {
            $col = 'A';
            foreach ($resultRow as $value) {
                $sheet->setCellValue("{$col}".($startRow + $i), $value);
                $col++;
            }
        }

        return new StreamedResponse(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="lista-registrados.xlsx"',
        ]);
    }

    // descargamos de acuerdo al tipo de evento que queremos 1,2,3,4,5
    public function exportAttendanceByComponentsId($eventsoffice_id)
    {
        // Buscar todos los Attendance que pertenecen al eventsoffice_id
        $attendances = Attendance::where('eventsoffice_id', $eventsoffice_id)
            ->orderBy('startDate', 'desc') // o 'created_at', segÃƒÂºn lo que prefieras
            ->get();

        if ($attendances->isEmpty()) {
            return response()->json(['message' => 'No se encontraron actividades para este eventsoffice.'], 404);
        }

        $data = collect();

        foreach ($attendances as $attendance) {
            $asesor = People::find($attendance->people_id);
            $region = City::find($attendance->city_id);
            $province = Province::find($attendance->province_id);
            $district = District::find($attendance->district_id);

            $lists = AttendanceList::with([
                'typedocument:id,name',
                'gender:id,name,avr',
                'economicsector:id,name',
                'list',
            ])
                ->where('attendancelist_id', $attendance->id)
                ->orderBy('created_at', 'desc')
                ->get();

            $transformed = $lists->map(function ($item, $index) use ($attendance, $asesor, $region, $province, $district, $data) {
                return [
                    'index' => $data->count() + $index + 1,
                    'nameActividad' => $attendance->title,
                    'dateActividad' => Carbon::parse($attendance->startDate)->format('d/m/Y').' - '.Carbon::parse($attendance->endDate)->format('d/m/Y'),
                    'asesor' => $asesor ? "{$asesor->name} {$asesor->lastname} {$asesor->middlename}" : null,
                    'region' => $region->name ?? '-',
                    'provincia' => $province->name ?? '-',
                    'distrito' => $district->name ?? '-',
                    'place' => $attendance->address ?? null,
                    'lastname' => $item->lastname.' '.$item->middlename,
                    'name' => $item->name,
                    'typedocument' => $item->typedocument->name ?? '-',
                    'documentnumber' => $item->documentnumber,
                    'email' => $item->email,
                    'phone' => $item->phone,
                    'gender' => $item->gender->avr ?? '-',
                    'sick' => $item->sick,
                    'ruc' => $item->ruc ?? '-',
                    'economicsector' => $item->economicsector->name ?? '-',
                    'comercialActivity' => $item->comercialActivity ?? '-',
                ];
            });

            $data = $data->concat($transformed);
        }

        // Cargar plantilla
        $templatePath = storage_path('app/plantillas/ugo_eventos_lista_registrados_template.xlsx');
        $spreadsheet = IOFactory::load($templatePath);
        $sheet = $spreadsheet->getActiveSheet();

        // Llenar Excel
        $startRow = 2;
        foreach ($data as $i => $row) {
            $col = 'A';
            foreach ($row as $value) {
                $sheet->setCellValue("{$col}".($startRow + $i), $value);
                $col++;
            }
        }

        return new StreamedResponse(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="lista-registrados.xlsx"',
        ]);
    }

    // DESCARGAR TODAS LAS ACTIVIDADES CON LOS INSCRITOS PP093
    public function exportInscritos(Request $request)
    {
        try {
            ini_set('memory_limit', '2G');
            set_time_limit(600);

            $user = Auth::user();

            // Ã¢Å“â€¦ Solo rol 1 puede descargar
            if ($user?->rol != 1) {
                return response()->json([
                    'status' => 403,
                    'message' => 'No tienes permisos para descargar este reporte.',
                ], 403);
            }

            // Ã¢Å“â€¦ Helper para limpiar saltos de lÃƒÂ­nea y tabs
            $clean = fn ($value) => is_string($value)
                ? str_replace(["\r\n", "\r", "\n", "\t"], ' ', trim($value))
                : $value;

            $filterDates = null;

            if ($request->filled('rangeDate')) {
                [$from, $to] = $request->input('rangeDate');

                $current = Carbon::parse($from);
                $end = Carbon::parse($to);

                $filterDates = [];

                while ($current->lte($end)) {
                    $filterDates[] = $current->format('Y-m-d');
                    $current->addDay();
                }
            }

            $dateEvent = $request->input('dateEvent');

            $actividades = ActividadPnte::with([
                'tipoActividad:id,name',
                'nombreActividad:id,name',
                'regionRel:id,name',
                'provinciaRel:id,name',
                'distritoRel:id,name',
                'representante:id,name,lastname,middlename',
                'modalidad:id,name',
                'registradoPor:id,name,lastname,middlename',
            ])
                ->select([
                    'id',
                    'unidad',
                    'slug',
                    'fechas',
                    'cantidad_dias',
                    'tema',
                    'lugar',
                    'tipo_actividad_id',
                    'nombre_actividad_id',
                    'modalidad_id',
                    'region',
                    'provincia',
                    'distrito',
                    'representante_id',
                    'entidad_organizadora',
                    'entidad_aliada',
                    'requiere_pasaje',
                    'monto_gasto',
                    'mypes_beneficiadas',
                    'total_participantes',
                    'total_asesorias',
                    'total_formalizaciones',
                    'cancelado',
                    'reprogramado',
                    'registrado_por_id',
                    'tipo_mercado',
                    'tipo_gestion',
                    'especial',
                    'horario',
                    'created_at',
                ])
                ->addSelect([
                    'inscritos' => EmpresarioActividad::selectRaw('COUNT(*)')
                        ->whereColumn('empresario_actividad.slug', 'actividades_pnte.slug')
                        ->when($dateEvent, fn ($q) => $q->whereDate('fecha_seleccionada', $dateEvent))
                        ->when($filterDates, fn ($q) => $q->whereIn('fecha_seleccionada', $filterDates)),
                ])

                // Ã¢Å“â€¦ FILTRO UNIDAD
                ->when(
                    $request->filled('unidad'),
                    fn ($q) => $q->where('unidad', $request->input('unidad'))
                )

                ->when($request->filled('name'), function ($q) use ($request) {
                    $q->where('tema', 'LIKE', '%'.$request->input('name').'%');
                })

                ->when(
                    $request->filled('year'),
                    fn ($q) => $q->where('fechas', 'LIKE', "%{$request->input('year')}%")
                )

                // Ã¢Å“â€¦ Reutilizamos $filterDates en vez de recalcular el rango
                ->when($filterDates, function ($q) use ($filterDates) {
                    $q->where(function ($query) use ($filterDates) {
                        foreach ($filterDates as $day) {
                            $query->orWhere('fechas', 'LIKE', "%{$day}%");
                        }
                    });
                })

                ->when(
                    $request->filled('city'),
                    fn ($q) => $q->where('region', $request->input('city'))
                )

                ->when(
                    $request->filled('tipo_actividad_id'),
                    fn ($q) => $q->where(
                        'tipo_actividad_id',
                        $request->input('tipo_actividad_id')
                    )
                )

                ->when(
                    $request->filled('asesor'),
                    fn ($q) => $q->where(
                        'representante_id',
                        $request->input('asesor')
                    )
                )
                ->when($dateEvent, fn ($q) => $q->where('fechas', 'LIKE', '%'.$dateEvent.'%'))
                ->when($request->filled('pnte'), fn ($q) => $q->where('tipo_actividad_id', $request->input('pnte')))
                ->when($request->filled('nombre_actividad_id'), fn ($q) => $q->where('nombre_actividad_id', $request->input('nombre_actividad_id')))
                ->when($request->filled('nombre_actividades'), function ($q) use ($request) {
                    $ids = $request->input('nombre_actividades');
                    $ids = array_filter(is_array($ids) ? $ids : explode(',', $ids), fn ($id) => $id !== null && $id !== '');
                    if ($ids) {
                        $q->whereIn('nombre_actividad_id', $ids);
                    }
                })

                // Ã¢Å“â€¦ FILTRO: aprobar Ã¢â€ â€™ activo (0 = No aprobados, 1 = Aprobados)
                ->when(
                    $request->has('aprobar') && $request->input('aprobar') !== null && $request->input('aprobar') !== '',
                    fn ($q) => $q->where('activo', (int) $request->input('aprobar'))
                )

                ->get()

                ->sortByDesc(function ($a) {

                    $fechas = is_array($a->fechas)
                        ? $a->fechas
                        : json_decode($a->fechas, true);

                    return collect($fechas)->max();
                })

                ->values();

            $tests = $actividades->pluck('slug')->unique()->chunk(500)->flatMap(
                fn ($slugs) => PntTest::whereIn('slug', $slugs->all())->get(['id', 'slug', 'test_entrada', 'test_salida', 'caso_practico'])
            )->keyBy('slug');

            $consultaInscritos = EmpresarioActividad::with([
                'empresario:id,ruc,razon_social,nombre_comercial,apellido_paterno,apellido_materno,nombres,numero_dni,celular,correo_electronico,genero_id,discapacidad,sector_economico_id,rubro_id,region_id,provincia_id,distrito_id,pais_id,tipo_documento_id,academicdegree_id,cargo_empresa_id,actividad_comercial_id,actividad_comercial_nombre,direccion,tipo_empresa_id,fecha_nacimiento,venta_anual,medio_entero,coop_nombre_institucion,coop_rol_institucion',
                'empresario.genero:id,name',
                'empresario.tipoDocumento:id,name',
                'empresario.pais:id,name',
                'empresario.region:id,name',
                'empresario.provincia:id,name',
                'empresario.distrito:id,name',
                'empresario.sectorEconomico:id,name',
                'empresario.rubro:id,name',
                'empresario.gradoAcademico:id,name',
                'empresario.cargoEmpresa:id,name',
                'empresario.actividadComercial:id,name',
                'asistencias:id,empresario_actividad_id,fecha,fecha_hora',
            ])
                ->when($dateEvent, fn ($q) => $q->whereDate('fecha_seleccionada', $dateEvent))

                // Ã¢Å“â€¦ Si hay filtro de rango de fechas, solo traemos los inscritos
                //    cuya fecha_seleccionada caiga dentro del rango solicitado
                ->when($filterDates, fn ($q) => $q->whereIn('fecha_seleccionada', $filterDates));

            $eventHeaders = ['SLUG', 'FECHAS PROGRAMADAS', 'HORARIO', 'TIPO DE MERCADO', 'TIPO DE GESTIÓN', 'FEN'];
            $participantHeaders = [
                'RAZÓN SOCIAL', 'NOMBRE COMERCIAL', 'TIPO DE EMPRESA', 'ACTIVIDAD COMERCIAL', 'DIRECCIÓN DEL PARTICIPANTE',
                'FECHA DE NACIMIENTO', 'VENTA ANUAL', 'MEDIO DE CONVOCATORIA', 'NOMBRE DE LA COOPERATIVA / INSTITUCIÓN', 'CARGO EN LA INSTITUCIÓN',
                'FECHA SELECCIONADA', 'FECHA DE ASISTENCIA', 'ASISTENCIAS POR FECHA', 'FECHA PRUEBA DE ENTRADA', 'PRUEBA DE ENTRADA',
                'NOTA DE ENTRADA (0-20)', 'FECHA PRUEBA DE SALIDA', 'PRUEBA DE SALIDA', 'NOTA DE SALIDA (0-20)',
                'ENUNCIADO DEL CASO PRÁCTICO', 'RESPUESTA DEL CASO PRÁCTICO', 'EVALUACIÓN DE SATISFACCIÓN', 'SUGERENCIAS',
            ];

            // Ã¢Å“â€¦ CSV en memoria con BOM UTF-8
            $handle = tmpfile();
            if ($handle === false) {
                throw new \RuntimeException('No se pudo crear el archivo temporal del reporte.');
            }

            fwrite($handle, "\xEF\xBB\xBF");

            // Ã¢Å“â€¦ Cabecera
            fputcsv($handle, array_merge([
                'Nro.',
                'UNIDAD',
                'MES   (autollenado)',
                'FECHA DE INICIO',
                'FECHA DE FIN',
                'CANTIDAD DE DIAS DE LA ACTIVIDAD   (autollenado)',
                'TIPO DE ACTIVIDAD',
                'NOMBRE DE ACTIVIDAD',
                'TEMA',
                'REGION DE LA ACTIVIDAD',
                'PROVINCIA DE LA ACTIVIDAD',
                'DISTRITO DE LA ACTIVIDAD',
                'LUGAR DE LA ACTIVIDAD',
                'NOMBRE DE ENTIDAD ORGANIZADORA',
                'NOMBRE DE ENTIDAD O INSTITUCIÃƒâ€œN ALIADA / PARTICIPANTE',
                'REPRESENTANTE DE PRODUCE QUE PARTICIPA (APELLIDOS Y NOMBRES)',
                'Ã‚Â¿REQUERIRA PASAJES?  (SÃƒÂ / NO)',
                'COLOCAR SOLO EL MONTO DE GASTOS EN PASAJES EN SOLES IDA + VUELTA (BUS Y/O AVION)',
                'MYPE Y/O EMPRENDEDORES BENEFICIADOS ESPERADOS',
                'MODALIDAD   (VIRTUAL / PRESENCIAL)',
                'ESTADO DE LISTA',
                'TOTAL DE INSCRITOS',
                'TOTAL ASESORIAS (UGO)',
                'TOTAL FORMALIZACIONES (UGO)',
                'ESTADO',
                'FECHA CREADA LA ACTIVIDAD',
                'LINK DE INSCRITOS A LA ACTIVIDAD',
                'LINK DE FORMULARIO DE REGISTRO',
                'REGISTRADO POR',
                'ESTADO DE LA ACTIVIDAD EN CURSO / CANCELADO / REPROGRAMADO',
                'TIPO DE DOCUMENTO (DNI, CE, CPP, PS)',
                'NRO. DE DOCUMENTO  (NO DEJAR EN BLANCO NI COLOCAR GUION)',
                'PAIS DE PROCEDENCIA',
                'APELLIDOS',
                'NOMBRES',
                'GENERO  F / M',
                'DISCAPACIDAD   SI / NO',
                'NIVEL EDUCATIVO',
                'CARGO EN LA EMPRESA',
                'RUC',
                'REGIÃƒâ€œN_MYPE',
                'PROVINCIA_MYPE',
                'DISTRITO_MYPE',
                'SECTOR (COMERCIO, SERVICIOS O INDUSTRIA)',
                'RUBRO / RUBRO',
                'CELULAR',
                'CORREO',
                'Ã‚Â¿SE BRINDÃƒâ€œ ASESORÃƒÂA AL USUARIO DURANTE LA ACTIVIDAD?  SI / NO',
                'Ã‚Â¿SE FORMALIZO AL USUARIO DURANTE LA ACTIVIDAD?  SI / NO',
            ], $eventHeaders, $participantHeaders), ',', '"', '');

            $globalIndex = 1;

            $today = Carbon::today();

            foreach ($actividades as $actividad) {

                $fechas = is_array($actividad->fechas)
                    ? $actividad->fechas
                    : json_decode($actividad->fechas, true);

                $fechasFiltradas = $filterDates
                    ? array_values(array_intersect($fechas, $filterDates))
                    : $fechas;

                // Por seguridad, si por algÃƒÂºn motivo la intersecciÃƒÂ³n quedara vacÃƒÂ­a
                // (no deberÃƒÂ­a pasar, ya que el WHERE ya garantiza al menos 1 coincidencia)
                if (empty($fechasFiltradas)) {
                    $fechasFiltradas = $fechas;
                }

                $fechaMin = collect($fechas)->min();
                $fechaMax = collect($fechas)->max();

                // Ã¢â€â‚¬Ã¢â€â‚¬ ESTADO Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
                if ($actividad->inscritos > 0) {

                    $estado = '4. FINALIZADOS';
                } elseif ($fechaMax && Carbon::parse($fechaMax)->lt($today)) {

                    $estado = '3. PENDIENTE DE RESULTADOS';
                } elseif (Carbon::parse($actividad->created_at)->isToday()) {

                    $estado = '1. PROGRAMACION DIARIA';
                } else {

                    $estado = '2. PROGRAMACION CONSOLIDADA';
                }

                $estadoActividad = $actividad->cancelado
                    ? 'CANCELADO'
                    : ($actividad->reprogramado ? 'REPROGRAMADO' : 'EN CURSO');

                $representante = $actividad->representante
                    ? strtoupper(
                        $actividad->representante->lastname.' '.
                            $actividad->representante->middlename.', '.
                            $actividad->representante->name
                    )
                    : null;

                $registradoPor = $actividad->registradoPor
                    ? strtoupper(
                        $actividad->registradoPor->name.' '.
                            $actividad->registradoPor->lastname.' '.
                            $actividad->registradoPor->middlename
                    )
                    : null;

                // Ã¢Å“â€¦ TEXTO UNIDAD
                $unidadTexto = match ((int) $actividad->unidad) {
                    1 => 'UGO',
                    2 => 'UGSE',
                    3 => 'UGSECO',
                    default => 'SIN UNIDAD',
                };

                // Ã¢â€â‚¬Ã¢â€â‚¬ COLUMNAS FIJAS DE LA ACTIVIDAD Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
                $colsActividad = [
                    $globalIndex,
                    $unidadTexto,
                    $fechaMin ? mb_strtoupper(Carbon::parse($fechaMin)->translatedFormat('F'), 'UTF-8') : null,
                    $fechaMin ? Carbon::parse($fechaMin)->format('d/m/Y') : null,
                    $fechaMax ? Carbon::parse($fechaMax)->format('d/m/Y') : null,
                    // $actividad->cantidad_dias,
                    count($fechasFiltradas ?? []),
                    $clean($actividad->tipoActividad->name ?? '-'),
                    $clean($actividad->nombreActividad->name ?? '-'),
                    $clean(strtoupper($actividad->tema ?? '-')),
                    $clean($actividad->regionRel->name ?? null),
                    $clean($actividad->provinciaRel->name ?? null),
                    $clean($actividad->distritoRel->name ?? null),
                    $clean($actividad->lugar ?? null),
                    $clean(strtoupper($actividad->entidad_organizadora ?? '-')),
                    $clean(strtoupper($actividad->entidad_aliada ?? '-')),
                    $clean($representante),
                    $actividad->requiere_pasaje ? 'SÃƒÂ' : 'NO',
                    $actividad->monto_gasto ?? 0,
                    $actividad->mypes_beneficiadas ?? 0,
                    $clean($actividad->modalidad->name ?? null),
                    $actividad->inscritos > 0 ? 'CON LISTA' : 'SIN LISTA',
                    $actividad->inscritos ?? 0,
                    $actividad->total_asesorias ?? 0,
                    $actividad->total_formalizaciones ?? 0,
                    $clean($estado),
                    Carbon::parse($actividad->created_at)->format('d/m/Y'),
                    'https://programa.soporte-pnte.com/admin/actividades-ugo/eventos-inscritos/'.$actividad->slug,
                    'https://inscripcion.soporte-pnte.com/actividades-ugo/'.$actividad->slug,
                    $clean($registradoPor),
                    $clean($estadoActividad),
                ];

                $horario = $actividad->horario;
                $colsDetalleEvento = [
                    $actividad->slug,
                    implode(' | ', $fechas ?? []),
                    is_array($horario) ? json_encode($horario, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : $horario,
                    $actividad->tipo_mercado === null ? null : ($actividad->tipo_mercado == 1 ? 'MAYORISTA' : 'MINORISTA'),
                    $actividad->tipo_gestion === null ? null : ($actividad->tipo_gestion == 1 ? 'MUNICIPAL' : 'PRIVADA'),
                    $actividad->especial === 'FEN SI' ? 'FEN SI' : null,
                ];

                if (! $actividad->inscritos) {

                    fputcsv(
                        $handle,
                        array_merge($colsActividad, array_fill(0, 19, null), $colsDetalleEvento, array_fill(0, count($participantHeaders), null)),
                        ',', '"', ''
                    );
                } else {

                    $test = $tests->get($actividad->slug);
                    $inscritos = (clone $consultaInscritos)->where('slug', $actividad->slug)->lazyById(500);
                    foreach ($inscritos as $registro) {

                        $emp = $registro->empresario;

                        $apellidos = $emp
                            ? strtoupper(
                                trim(
                                    $emp->apellido_paterno.' '.
                                        $emp->apellido_materno
                                )
                            )
                            : null;

                        $colsParticipante = [
                            $clean($emp?->tipoDocumento?->name ?? null),
                            $clean($registro->numero_dni ?? null),
                            $clean($emp?->pais?->name ?? null),
                            $clean($apellidos),
                            $clean(strtoupper($emp?->nombres ?? '')),
                            $clean(strtoupper($emp?->genero?->name ?? '')),
                            $emp?->discapacidad ? 'SI' : 'NO',
                            $clean($emp?->gradoAcademico?->name ?? null),
                            $clean($emp?->cargoEmpresa?->name ?? null),
                            $clean($emp?->ruc ?? null),
                            $clean($emp?->region?->name ?? null),
                            $clean($emp?->provincia?->name ?? null),
                            $clean($emp?->distrito?->name ?? null),
                            $clean($emp?->sectorEconomico?->name ?? null),
                            $clean($emp?->rubro?->name ?? null),
                            $clean($emp?->celular ?? null),
                            $clean($emp?->correo_electronico ?? null),
                            $registro->personal_asesoria ? 'SI' : 'NO',
                            $registro->personal_formalizacion ? 'SI' : 'NO',
                        ];

                        fputcsv(
                            $handle,
                            array_map($clean, array_merge($colsActividad, $colsParticipante, $colsDetalleEvento, $this->detalleInscritoParaExportacion($registro, $test))),
                            ',', '"', ''
                        );
                    }
                }

                $globalIndex++;
            }

            rewind($handle);

            $filename = 'inscritos_ugo_'.now()->format('Ymd_His').'.csv';

            return response()->stream(function () use ($handle) {
                try {
                    fpassthru($handle);
                } finally {
                    fclose($handle);
                }
            }, 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                'Content-Length' => fstat($handle)['size'],
            ]);
        } catch (\Exception $e) {

            return response()->json([
                'message' => 'Error al generar el reporte.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    private function detalleInscritoParaExportacion(EmpresarioActividad $registro, ?PntTest $test): array
    {
        $emp = $registro->empresario;
        $banco = array_values($test?->test_entrada ?? []);
        [$entrada, $notaEntrada] = $this->respuestasPruebaParaExportacion($registro->test_entrada ?? [], $banco);
        [$salida, $notaSalida] = $this->respuestasPruebaParaExportacion($registro->test_salida ?? [], $banco);
        $ratings = $registro->ratings ?? [];
        $satisfaccion = [];

        foreach (array_values($test?->test_salida ?? []) as $index => $pregunta) {
            $numero = $index + 1;
            $id = preg_replace('/^id_/', '', (string) ($pregunta['id'] ?? $numero));
            $keys = ["rating_id_{$id}", "rating_{$id}", "id_{$id}", $id];
            foreach ($keys as $key) {
                $valor = $ratings[$key] ?? null;
                if ($valor !== null && $valor !== '') {
                    $satisfaccion[] = ($pregunta['texto'] ?? "Pregunta {$numero}").': '.$this->ratingLabel($valor, $pregunta['opciones'] ?? []);
                    foreach ($keys as $matched) {
                        unset($ratings[$matched]);
                    }
                    break;
                }
            }
        }

        foreach ($ratings as $key => $valor) {
            if (is_scalar($valor) && $valor !== '') {
                $satisfaccion[] = $key.': '.$valor;
            }
        }

        $asistencias = $registro->asistencias->sortBy('fecha')->map(
            fn ($asistencia) => $asistencia->fecha_hora?->format('d/m/Y H:i:s') ?? $asistencia->fecha?->format('d/m/Y')
        )->filter()->implode(' | ');

        $tipoEmpresa = match ((int) $emp?->tipo_empresa_id) {
            1 => 'EIRL', 2 => 'SAC', 3 => 'SRL', 4 => 'PERSONA NATURAL CON NEGOCIO', default => null,
        };
        $ventaAnual = match ((int) $emp?->venta_anual) {
            1 => 'S/ 54,601.00 hasta S/ 100,000.00',
            2 => 'S/ 100,001.00 hasta S/ 300,000.00',
            3 => 'S/ 300,001.00 hasta S/ 645,000.00',
            4 => 'Más de S/ 645,000.00',
            default => null,
        };
        $medioEntero = match ((int) $emp?->medio_entero) {
            1 => 'SMS - mensajes al celular',
            2 => 'Mailing - correo publicitario de convocatoria',
            3 => 'Redes sociales - Facebook, Instagram, Telegram, TikTok, otros',
            default => null,
        };

        return [
            $emp?->razon_social,
            $emp?->nombre_comercial,
            $tipoEmpresa,
            $emp?->actividadComercial?->name ?? $emp?->actividad_comercial_nombre,
            $emp?->direccion,
            $emp?->fecha_nacimiento,
            $ventaAnual,
            $medioEntero,
            $emp?->coop_nombre_institucion,
            $emp?->coop_rol_institucion,
            $registro->fecha_seleccionada,
            $registro->fecha_asistencia,
            $asistencias,
            $registro->fecha_te?->format('d/m/Y H:i:s'),
            $entrada,
            $notaEntrada,
            $registro->fecha_ts?->format('d/m/Y H:i:s'),
            $salida,
            $notaSalida,
            $test?->caso_practico,
            $registro->caso_practico,
            implode(' | ', $satisfaccion),
            $registro->sugerencias,
        ];
    }

    private function respuestasPruebaParaExportacion(array $respuestas, array $banco): array
    {
        $detalle = [];
        $correctas = 0;
        $respondidas = 0;

        foreach ($respuestas as $key => $respuestaId) {
            if (! is_scalar($respuestaId) || $respuestaId === '') {
                continue;
            }

            $numero = filter_var(str_replace('pregunta_', '', (string) $key), FILTER_VALIDATE_INT);
            $pregunta = $numero > 0 ? ($banco[$numero - 1] ?? null) : null;
            $texto = $respuestaId;

            foreach ($pregunta['opciones'] ?? [] as $opcion) {
                if (isset($opcion['id']) && (string) $opcion['id'] === (string) $respuestaId) {
                    $texto = $opcion['texto'] ?? $respuestaId;
                    break;
                }
            }

            if ($pregunta !== null) {
                $respondidas++;
                if (isset($pregunta['correctaId']) && (string) $pregunta['correctaId'] === (string) $respuestaId) {
                    $correctas++;
                }
            }

            $detalle[] = ($pregunta['texto'] ?? ($numero > 0 ? "Pregunta {$numero}" : $key)).': '.$texto;
        }

        return [implode(' | ', $detalle), $respondidas > 0 ? round($correctas / $respondidas * 20, 2) : null];
    }

    // todos los inscritos de mujer produce

    public function exportInscritosMujerProduce(Request $request)
    {
        $year = $request->input('year');
        $startDate = $request->input('startDate');
        $endDate = $request->input('endDate');

        $filename = 'inscritos_mujer_produce_'.now()->format('Ymd_His').'.csv';

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control' => 'no-store, no-cache',
            'X-Accel-Buffering' => 'no',
        ];

        $callback = function () use ($year, $startDate, $endDate) {
            $handle = fopen('php://output', 'w');

            // BOM para Excel (UTF-8)
            fprintf($handle, chr(0xEF).chr(0xBB).chr(0xBF));

            // Cabeceras del CSV
            fputcsv($handle, [
                // Evento
                '#',
                'TÃƒÂ­tulo del Evento',
                'Fecha del Evento',
                'Modalidad',
                'Ciudad del Evento',
                'Capacitador',

                // Participante
                'RUC',
                'RAZÃƒâ€œN SOCIAL',
                'SECTOR ECONÃƒâ€œMICO',
                'RUBRO',
                'ACTIVIDAD COMERCIAL',
                'REGIÃƒâ€œN',
                'PROVINCIA',
                'DISTRITO',

                'TIPO DOCUMENTO',
                'NÃ‚Â°. DOCUMENTO',
                'APELLIDO PATERNO',
                'APELLIDO MATERNO',
                'NOMBRES',
                'PAÃƒÂS NACIMIENTO',
                'FECHA DE NACIMIENTO',
                'GÃƒâ€°NERO',
                'Ã‚Â¿TIENE UNA DISCAPACIDAD?',
                'GRADO ACADÃƒâ€°MICO',
                'ESTADO CIVIL',
                'CANTIDAD HIJOS',
                'NÃƒÅ¡MERO DE CELULAR',
                'CORREO ELECTRÃƒâ€œNICO',
                'ROL EN EMPRESA',

                // Asistencia
                'Asistencia',
            ], ',');

            // Query base sobre MPAttendance (tabla pivote)
            $query = MPAttendance::query()
                ->join('mp_eventos as e', 'e.id', '=', 'mp_asistencias.event_id')
                ->join('mp_participantes as p', 'p.id', '=', 'mp_asistencias.participant_id')
                // Joins opcionales para lookups
                ->leftJoin('modalities as mod', 'mod.id', '=', 'e.modality_id')
                ->leftJoin('cities as ce', 'ce.id', '=', 'e.city_id')
                ->leftJoin('mp_capacitadores as cap', 'cap.id', '=', 'e.capacitador_id')
                ->leftJoin('typedocuments as td', 'td.id', '=', 'p.t_doc_id')
                ->leftJoin('genders as g', 'g.id', '=', 'p.gender_id')
                ->leftJoin('activities as ac', 'ac.id', '=', 'p.comercial_activity_id')
                ->leftJoin('countries as co', 'co.id', '=', 'p.country_id')
                ->leftJoin('cities as cp', 'cp.id', '=', 'p.city_id')
                ->leftJoin('provinces as prov', 'prov.id', '=', 'p.province_id')
                ->leftJoin('districts as dist', 'dist.id', '=', 'p.district_id')
                ->leftJoin('economicsectors as es', 'es.id', '=', 'p.economic_sector_id')
                ->leftJoin('categories as cat', 'cat.id', '=', 'p.rubro_id')
                ->leftJoin('academicdegree as ad', 'ad.id', '=', 'p.academicdegree_id')
                ->leftJoin('civilstatus as cs', 'cs.id', '=', 'p.civil_status_id')
                ->leftJoin('role_company as rc', 'rc.id', '=', 'p.role_company_id')
                ->select([
                    // Evento
                    'e.id          as event_id',
                    'e.title       as event_title',
                    'e.date        as event_date',
                    'mod.name      as modality',
                    'ce.name       as event_city',
                    'cap.name      as capacitador',
                    // Participante
                    'p.id          as participant_id',
                    'p.ruc',
                    'ac.name       as activities',
                    'co.name       as countries',
                    'p.social_reason',
                    'p.names',
                    'p.last_name',
                    'p.middle_name',
                    'p.sick',
                    'p.num_soons',
                    'td.name       as type_document',
                    'p.doc_number',
                    'g.name        as gender',
                    'p.date_of_birth',
                    'p.phone',
                    'p.email',
                    'cp.name       as participant_city',
                    'prov.name     as province',
                    'dist.name     as district',
                    'es.name       as economic_sector',
                    'cat.name      as rubro',
                    'ad.name       as academic_degree',
                    'cs.name       as civil_status',
                    'rc.name       as role_company',
                    // Asistencia
                    'mp_asistencias.attendance',
                ]);

            // Filtros de fecha sobre el evento
            if ($startDate && $endDate) {
                $query->whereBetween('e.date', [$startDate, $endDate]);
            }

            if ($year) {
                $query->whereYear('e.date', $year);
            }

            // Soft-delete: excluir eventos eliminados
            $query->whereNull('e.deleted_at');

            $index = 1;
            $lastEventId = null;

            // Chunk para no reventar la memoria
            $query->orderBy('e.date', 'desc')->orderBy('e.id')->orderBy('p.id')
                ->chunk(500, function ($rows) use ($handle, &$index, &$lastEventId) {
                    foreach ($rows as $row) {

                        // Solo incrementa cuando cambia el evento
                        if ($lastEventId !== null && $lastEventId !== $row->event_id) {
                            $index++;
                        }
                        $lastEventId = $row->event_id;

                        fputcsv($handle, [
                            $index,
                            $row->event_title,
                            $row->event_date,
                            $row->modality,
                            $row->event_city,
                            $row->capacitador,

                            $row->ruc,
                            $row->social_reason,
                            $row->economic_sector,
                            $row->rubro,
                            $row->activities,
                            $row->participant_city,
                            $row->province,
                            $row->district,

                            $row->type_document,
                            $row->doc_number,
                            $row->last_name,
                            $row->middle_name,
                            $row->names,
                            $row->countries,
                            $row->date_of_birth,
                            $row->gender,
                            $row->sick,
                            $row->academic_degree,
                            $row->civil_status,
                            $row->num_soons,
                            $row->phone,
                            $row->email,
                            $row->role_company,
                            $row->attendance == 1 ? 'Ã¢Å“â€Ã¯Â¸Â' : '-',
                        ], ',');
                    }
                });

            fclose($handle);
        };

        return response()->stream($callback, 200, $headers);
    }

    // SED 2026 ********************************************************

    public function exportInscritosPorSlugSed(Request $request, $slug)
    {
        set_time_limit(0);
        ini_set('memory_limit', '1024M');
        Settings::setLocale('es_PE');

        $asistencia = $request->input('asistencia');

        // EVENTO / ACTIVIDAD

        $actividad = ActividadPnte::with([
            'tipoActividad:id,name',
            'nombreActividad:id,name',
            'regionRel:id,name',
            'provinciaRel:id,name',
            'distritoRel:id,name',
            'representante:id,name,lastname,middlename',
        ])
            ->where('slug', $slug)
            ->first();

        if (! $actividad) {
            return response()->json([
                'status' => 404,
                'message' => 'Actividad no encontrada',
            ], 404);
        }

        // MAPEO ESTÃƒÂTICO DE PREGUNTAS FIJAS (question_1 a question_5)

        $fixedQuestionsMap = [
            'question_1' => [
                'label' => '¿Cómo planificas el crecimiento de tu negocio usando tecnología?',
                'options' => [
                    'sin_interes' => 'A. No tengo interés en la tecnología; mi negocio depende solo de mi presencia física y el boca a boca.',
                    'redes_sociales' => 'B. Uso Facebook o WhatsApp porque otros lo hacen, pero no tengo un plan ni metas de ventas digitales.',
                    'estrategia_digital' => 'C. Tengo una estrategia digital clara y uso datos de mis ventas pasadas para decidir qué comprar o vender.',
                    'plan_transformacion' => 'D. Tengo un Plan de Transformación Digital escrito y mi modelo de negocio se adapta rápidamente a los cambios del mercado tecnológico.',
                ],
            ],
            'question_2' => [
                'label' => '¿Cómo se involucra tu equipo o personal en el uso de herramientas digitales?',
                'options' => [
                    'sin_interes' => 'A. Solo yo tomo las decisiones y no usamos herramientas digitales para coordinar el trabajo.',
                    'redes_sociales' => 'B. Mis empleados usan sus WhatsApp personales para atender clientes, pero no han recibido capacitación en herramientas de gestión.',
                    'capacitacion' => 'C. Capacito a mi equipo en el uso de herramientas digitales y todos usamos un sistema común para registrar pedidos y tareas.',
                    'lideres_digitales' => 'D. Contamos con líderes digitales en el equipo, todos tienen altas competencias digitales y tomamos decisiones basadas en reportes de datos en tiempo real.',
                ],
            ],
            'question_3' => [
                'label' => '¿Con qué herramientas tecnológicas y seguridad cuenta tu negocio para operar?',
                'options' => [
                    'celular' => 'A. Solo tengo un celular básico para llamadas y no confío en los pagos digitales ni en internet.',
                    'internet_basico' => 'B. Tengo internet básico y uso computadoras personales para tareas simples (Word/Excel básico) sin protocolos de seguridad.',
                    'internet_alta_velocidad' => 'C. Tengo internet de alta velocidad, uso software con licencia y protejo mi información con contraseñas y respaldos frecuentes.',
                    'nube' => 'D. Uso servicios en la nube (Cloud), mi infraestructura está integrada y tengo sistemas de ciberseguridad para proteger los datos de mis clientes.',
                ],
            ],
            'question_4' => [
                'label' => '¿Cómo llevas el control de tus inventarios, producción y contabilidad?',
                'options' => [
                    'anotado' => 'A. Todo lo anoto en cuadernos o lo tengo en la memoria; a veces pierdo el control de lo que falta.',
                    'excel' => 'B. Registro mis ventas en Excel al final del día, pero mi inventario y contabilidad los llevo por separado o en físico.',
                    'software' => 'C. Uso un software o App específica para controlar mi stock, mis ventas y emitir comprobantes electrónicos de forma automática.',
                    'integrado' => 'D. Mi sistema está totalmente integrado: me avisa automáticamente cuando queda poco stock y genera reportes contables y de producción sin errores.',
                ],
            ],
            'question_5' => [
                'label' => '¿Cómo te encuentran los clientes nuevos?',
                'options' => [
                    'local' => 'A. Solo me encuentran si pasan por mi local; no guardo datos de contacto de quienes me compran.',
                    'excel' => 'B. Respondo consultas por Facebook o WhatsApp, pero no tengo un catálogo digital ni analizo si los clientes están satisfechos.',
                    'software' => 'C. Tengo presencia en Google Maps, uso catálogos digitales y acepto múltiples pagos (Yape, Plin, POS). Mido la satisfacción de mis clientes.',
                    'integrado' => 'D. Tengo una tienda online o CRM donde el cliente compra directamente y utilizo sus datos para enviarles ofertas personalizadas.',
                ],
            ],
        ];

        $newYesNoOptions = [
            'si' => 'SI',
            'sí' => 'SI',
            's' => 'SI',
            'no' => 'NO',
            'n' => 'NO',
            'personal' => 'PERSONAL',
            'a nivel personal' => 'PERSONAL',
        ];

        $newQuestionsMap = [
            'question_1' => [
                'label' => '¿Usa redes sociales para su negocio?',
                'options' => $newYesNoOptions,
            ],
            'question_2' => [
                'label' => '¿Tiene página web o tienda virtual?',
                'options' => $newYesNoOptions,
            ],
            'question_3' => [
                'label' => '¿Tu negocio usa pagos digitales (yape, plim, POS, etc.)?',
                'options' => $newYesNoOptions,
            ],
            'question_4' => [
                'label' => '¿Usas software para contabilidad/inventario?',
                'options' => $newYesNoOptions,
            ],
            'question_5' => [
                'label' => '¿Qué espera aprender en esta capacitación?',
                'options' => [],
            ],
        ];

        // PRE-CARGAR SedQuestions indexadas por documentnumber

        $sedQuestions = SedQuestion::with('propagandaMedia:id,name')
            ->where('slug', $slug)
            ->get()
            ->keyBy('documentnumber');

        $questionsMap = $this->usaPreguntasNuevasSed($sedQuestions) ? $newQuestionsMap : $fixedQuestionsMap;

        // PRE-CARGAR SedQuestionAnswers agrupadas por DNI

        $sedAnswers = sedQuestionAnswer::where('slug_sed', $slug)
            ->orderBy('dni')
            ->get()
            ->groupBy('dni');

        // CARGAR Questions con opciones

        $questions = Question::with(['options' => function ($q) {
            $q->orderBy('position');
        }])
            ->orderBy('position')
            ->get()
            ->keyBy('model');

        $questions->put('question_0', new Question([
            'tableName' => 'sed',
            'label' => 'Número de trabajadores',
            'type' => 'text',
            'model' => 'question_0',
            'position' => 999999999,
        ]));

        $question0Options = [
            '1-5' => '1-5',
            '6-10' => '6-10',
            '11-20' => '11-20',
            '+ de 20' => 'Más de 20',
            'más de 20' => 'Más de 20',
            'mas de 20' => 'Más de 20',
        ];

        $resolveQuestion = function ($modelIdentifier) use ($questions) {
            $normalized = preg_replace('/^questions_/', 'question_', $modelIdentifier);
            $question = $questions->get($normalized);

            if (! $question) {
                $question = $questions->first(
                    fn ($q) => trim((string) $q->label) === trim((string) $modelIdentifier)
                );
            }

            return $question;
        };

        $dynamicColumns = sedQuestionAnswer::where('slug_sed', $slug)
            ->distinct()
            ->pluck('question')
            ->sortBy(function ($modelIdentifier) use ($resolveQuestion) {
                $question = $resolveQuestion($modelIdentifier);
                $tableOrder = $question?->tableName === 'seg' ? 1 : 0;
                $position = (int) ($question?->position ?? 9999);

                return sprintf('%d-%06d', $tableOrder, $position);
            })
            ->values();

        // BLOQUES DE PREGUNTAS DINÃMICAS (SATISFACCIÃ“N = "sed", SEGUIMIENTO = "seg")

        $dynStartColIndex = 44; // AR

        $detectarBloqueDinamico = function ($tableName) use ($dynamicColumns, $dynStartColIndex, $resolveQuestion) {
            $indexes = $dynamicColumns
                ->map(fn ($modelIdentifier) => $resolveQuestion($modelIdentifier)?->tableName === $tableName)
                ->filter()
                ->keys()
                ->values();

            if ($indexes->isEmpty()) {
                return null;
            }

            $firstIndex = (int) $indexes->first();
            $lastIndex = (int) $indexes->last();

            if (($lastIndex - $firstIndex + 1) !== $indexes->count()) {
                return null;
            }

            return [
                'startIndex' => $dynStartColIndex + $firstIndex,
                'endIndex' => $dynStartColIndex + $lastIndex,
                'startCol' => Coordinate::stringFromColumnIndex($dynStartColIndex + $firstIndex),
                'endCol' => Coordinate::stringFromColumnIndex($dynStartColIndex + $lastIndex),
            ];
        };

        $bloquesDinamicos = array_filter([
            'satisfaccion' => $detectarBloqueDinamico('sed'),
            'seguimiento' => $detectarBloqueDinamico('seg'),
        ]);

        // QUERY INSCRITOS

        $query = EmpresarioActividad::with([
            'empresario' => function ($q) {
                $q->select([
                    'id',
                    'ruc',
                    'razon_social',
                    'nombre_comercial',
                    'sector_economico_id',
                    'rubro_id',
                    'actividad_comercial_id',
                    'actividad_comercial_nombre',
                    'region_id',
                    'provincia_id',
                    'distrito_id',
                    'direccion',
                    'pais_id',
                    'tipo_documento_id',
                    'numero_dni',
                    'apellido_paterno',
                    'apellido_materno',
                    'nombres',
                    'genero_id',
                    'discapacidad',
                    'celular',
                    'correo_electronico',
                    'cargo_empresa_id',
                    'fecha_nacimiento',
                    'edad',
                ]);
            },
            'empresario.tipoDocumento:id,avr',
            'empresario.pais:id,name',
            'empresario.genero:id,avr',
            'empresario.region:id,name',
            'empresario.provincia:id,name',
            'empresario.distrito:id,name',
            'empresario.sectorEconomico:id,name',
            'empresario.rubro:id,name',
            'empresario.cargoEmpresa:id,name',
            'empresario.actividadComercial:id,name',
        ])
            ->where('slug', $slug)
            ->when($asistencia === 'asistieron', fn ($q) => $q->whereNotNull('fecha_asistencia'))
            ->when($asistencia === 'faltaron', fn ($q) => $q->whereNull('fecha_asistencia'))
            ->orderByDesc('created_at');

        // TEMPLATE EXCEL

        $templatePath = storage_path('app/plantillas/sed_lista_registrados_template.xlsx');

        if (! file_exists($templatePath)) {
            return response()->json([
                'status' => 404,
                'message' => 'Plantilla no encontrada',
            ], 404);
        }

        $spreadsheet = IOFactory::load($templatePath);
        $sheet = $spreadsheet->getActiveSheet();

        // BLOQUE DE SECCIÃ“N DIGITAFORO (FILA 1, AM â†’ AQ)

        if (in_array('D1:BI1', $sheet->getMergeCells(), true)) {
            $sheet->unmergeCells('D1:BI1');
        }

        $sheet->mergeCells('D1:AL1');
        $sheet->setCellValue('D1', 'SED');
        $sheet->getStyle('D1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('D1')->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

        if ($bloquesDinamicos === []) {
            $sheet->mergeCells('AR1:BI1');
        } else {
            foreach ($bloquesDinamicos as $tipo => $bloque) {
                $headerRange = $bloque['startIndex'] < $bloque['endIndex']
                    ? "{$bloque['startCol']}1:{$bloque['endCol']}1"
                    : "{$bloque['startCol']}1";

                if ($bloque['startIndex'] < $bloque['endIndex']) {
                    $sheet->mergeCells($headerRange);
                }

                $titulo = $tipo === 'satisfaccion' ? 'PREGUNTAS DE SATISFACCIÓN' : 'ENCUESTA DE SEGUIMIENTO';
                $color = $tipo === 'satisfaccion' ? 'FFC00000' : 'FF5E35B1';

                $sheet->setCellValue("{$bloque['startCol']}1", $titulo);
                $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID);
                $sheet->getStyle($headerRange)->getFill()->getStartColor()->setARGB($color);
                $sheet->getStyle($headerRange)->getFont()->setBold(true);
                $sheet->getStyle($headerRange)->getFont()->getColor()->setARGB('FFFFFFFF');
                $sheet->getStyle($headerRange)->getFont()->setSize(12);
                $sheet->getStyle($headerRange)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle($headerRange)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
            }
        }

        $sheet->mergeCells('AM1:AQ1');
        $sheet->setCellValue('AM1', 'DIGITAFORO');
        $sheet->getStyle('AM1:AQ1')->getFill()->setFillType(Fill::FILL_SOLID);
        $sheet->getStyle('AM1:AQ1')->getFill()->getStartColor()->setARGB('FF351C75');
        $sheet->getStyle('AM1:AQ1')->getFont()->setBold(true);
        $sheet->getStyle('AM1:AQ1')->getFont()->getColor()->setARGB('FFFFFFFF');
        $sheet->getStyle('AM1:AQ1')->getFont()->setSize(12);
        $sheet->getStyle('AM1:AQ1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('AM1:AQ1')->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

        // HEADERS FIJOS EN FILA 2 (AM â†’ AQ)
        // AM=39, AN=40, AO=41, AP=42, AQ=43

        $sheet->setCellValue('AM2', $questionsMap['question_1']['label']);
        $sheet->setCellValue('AN2', $questionsMap['question_2']['label']);
        $sheet->setCellValue('AO2', $questionsMap['question_3']['label']);
        $sheet->setCellValue('AP2', $questionsMap['question_4']['label']);
        $sheet->setCellValue('AQ2', $questionsMap['question_5']['label']);

        foreach (['AM2', 'AN2', 'AO2', 'AP2', 'AQ2'] as $cell) {
            $sheet->getStyle($cell)->getAlignment()->setWrapText(true);
        }

        // HEADERS DINÃƒÂMICOS EN FILA 2 (desde AR = ÃƒÂ­ndice 44)

        foreach ($dynamicColumns as $i => $modelIdentifier) {
            $normalizedModel = preg_replace('/^questions_/', 'question_', $modelIdentifier);
            $question = $questions->get($normalizedModel);
            $headerLabel = $question?->label ?? $modelIdentifier;
            $colLetter = Coordinate::stringFromColumnIndex($dynStartColIndex + $i);
            $sheet->setCellValue("{$colLetter}2", $headerLabel);
            $sheet->getStyle("{$colLetter}2")->getAlignment()->setWrapText(true);
        }

        foreach ($bloquesDinamicos as $tipo => $bloque) {
            $headerRowRange = "{$bloque['startCol']}2:{$bloque['endCol']}2";
            $color = $tipo === 'satisfaccion' ? 'FFC00000' : 'FF5E35B1';

            $sheet->getStyle($headerRowRange)->getFill()->setFillType(Fill::FILL_SOLID);
            $sheet->getStyle($headerRowRange)->getFill()->getStartColor()->setARGB($color);
            $sheet->getStyle($headerRowRange)->getFont()->setBold(true);
            $sheet->getStyle($headerRowRange)->getFont()->getColor()->setARGB('FFFFFFFF');
            $sheet->getStyle($headerRowRange)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle($headerRowRange)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
            $sheet->getStyle($headerRowRange)->getAlignment()->setWrapText(true);
            $sheet->getStyle($headerRowRange)->getBorders()->getAllBorders()
                ->setBorderStyle(Border::BORDER_THIN)
                ->getColor()->setARGB('FF000000');
        }

        // CONTROL DE FILAS Y CHUNK PROCESAMIENTO

        $row = 3;
        $index = 1;

        $query->chunk(1000, function ($items) use (
            &$row,
            &$index,
            $sheet,
            $actividad,
            $sedQuestions,
            $sedAnswers,
            $dynamicColumns,
            $questions,
            $questionsMap,
            $question0Options,
            $dynStartColIndex
        ) {
            foreach ($items as $item) {
                $e = $item->empresario;
                $sq = $sedQuestions->get($e->numero_dni);
                $col = 'D';

                // NRO
                $sheet->setCellValue("{$col}{$row}", $index++);
                $col++;

                // FECHAS
                $sheet->setCellValue(
                    "{$col}{$row}",
                    collect($actividad->fechas ?? [])
                        ->map(fn ($f) => Carbon::parse($f)->format('d/m/Y'))
                        ->implode(' - ')
                );
                $col++;

                // TIPO ACTIVIDAD
                $sheet->setCellValue("{$col}{$row}", $actividad->tipoActividad?->name);
                $col++;

                // NOMBRE ACTIVIDAD
                $sheet->setCellValue("{$col}{$row}", $actividad->nombreActividad?->name);
                $col++;

                // TEMA
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($actividad->tema ?? '', 'UTF-8'));
                $col++;

                // REGION (actividad)
                $sheet->setCellValue("{$col}{$row}", $actividad->regionRel?->name);
                $col++;

                // PROVINCIA (actividad)
                $sheet->setCellValue("{$col}{$row}", $actividad->provinciaRel?->name);
                $col++;

                // DISTRITO (actividad)
                $sheet->setCellValue("{$col}{$row}", $actividad->distritoRel?->name);
                $col++;

                // LUGAR
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($actividad->lugar ?? '', 'UTF-8'));
                $col++;

                // REPRESENTANTE
                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper(
                        trim(
                            ($actividad->representante?->name ?? '').' '.
                                ($actividad->representante?->lastname ?? '').' '.
                                ($actividad->representante?->middlename ?? '')
                        ),
                        'UTF-8'
                    )
                );
                $col++;

                // RUC
                $sheet->setCellValue("{$col}{$row}", $e->ruc);
                $col++;

                // RAZÃƒâ€œN SOCIAL
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->razon_social ?? '', 'UTF-8'));
                $col++;

                // NOMBRE COMERCIAL
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->nombre_comercial ?? '', 'UTF-8'));
                $col++;

                // SECTOR ECONÃƒâ€œMICO
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->sectorEconomico?->name ?? '', 'UTF-8'));
                $col++;

                // RUBRO
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->rubro?->name ?? '', 'UTF-8'));
                $col++;

                // ACTIVIDAD COMERCIAL
                $actividadComercial = $e->actividadComercial?->name ?: $e->actividad_comercial_nombre;
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($actividadComercial ?? '', 'UTF-8'));
                $col++;

                // REGION (empresario)
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->region?->name ?? '', 'UTF-8'));
                $col++;

                // PROVINCIA (empresario)
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->provincia?->name ?? '', 'UTF-8'));
                $col++;

                // DISTRITO (empresario)
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->distrito?->name ?? '', 'UTF-8'));
                $col++;

                // DIRECCIÃƒâ€œN
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->direccion ?? '', 'UTF-8'));
                $col++;

                // TIPO DOCUMENTO
                $sheet->setCellValue("{$col}{$row}", $e->tipoDocumento?->avr);
                $col++;

                // NRO DOCUMENTO
                $sheet->setCellValue("{$col}{$row}", $e->numero_dni);
                $col++;

                // APELLIDO PATERNO
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper(trim($e->apellido_paterno ?? ''), 'UTF-8'));
                $col++;

                // APELLIDO MATERNO
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper(trim($e->apellido_materno ?? ''), 'UTF-8'));
                $col++;

                // NOMBRES
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->nombres ?? '', 'UTF-8'));
                $col++;

                // GÃƒâ€°NERO
                $sheet->setCellValue("{$col}{$row}", $e->genero?->avr);
                $col++;

                // DISCAPACIDAD
                $sheet->setCellValue("{$col}{$row}", $e->discapacidad ? 'SI' : 'NO');
                $col++;

                // CELULAR
                $sheet->setCellValue("{$col}{$row}", $e->celular);
                $col++;

                // CORREO
                $sheet->setCellValue("{$col}{$row}", $e->correo_electronico);
                $col++;

                // CARGO EN LA EMPRESA
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->cargoEmpresa?->name ?? '', 'UTF-8'));
                $col++;

                // FECHA NACIMIENTO
                $sheet->setCellValue(
                    "{$col}{$row}",
                    $e->fecha_nacimiento ? Carbon::parse($e->fecha_nacimiento)->format('d/m/Y') : ''
                );
                $col++;

                // EDAD
                $sheet->setCellValue("{$col}{$row}", $e->edad ?? '');
                $col++;

                // CÃƒâ€œMO SE ENTERÃƒâ€œ DEL EVENTO
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($sq?->propagandaMedia?->name ?? '', 'UTF-8'));
                $col++;

                // // HORA REGISTRO
                // $sheet->setCellValue(
                //     "{$col}{$row}",
                //     $item->created_at ? Carbon::parse($item->created_at)->format('d/m/Y H:i:s') : ''
                // );
                // $col++;

                // FECHA ASISTENCIA
                $sheet->setCellValue("{$col}{$row}", $item->fecha_asistencia ?: 'x');
                $col++;

                // PREGUNTAS FIJAS: hardcodeadas en AM, AN, AO, AP, AQ
                // NO usan $col para evitar colisiones

                $sheet->setCellValue("AM{$row}", $this->valorPreguntaSed($questionsMap['question_1'], $sq?->question_1));
                $sheet->setCellValue("AN{$row}", $this->valorPreguntaSed($questionsMap['question_2'], $sq?->question_2));
                $sheet->setCellValue("AO{$row}", $this->valorPreguntaSed($questionsMap['question_3'], $sq?->question_3));
                $sheet->setCellValue("AP{$row}", $this->valorPreguntaSed($questionsMap['question_4'], $sq?->question_4));
                $sheet->setCellValue("AQ{$row}", $this->valorPreguntaSed($questionsMap['question_5'], $sq?->question_5));

                // Wrap text en celdas fijas
                foreach (['AM', 'AN', 'AO', 'AP', 'AQ'] as $c) {
                    $sheet->getStyle("{$c}{$row}")->getAlignment()->setWrapText(true);
                }

                // PREGUNTAS DINÃƒÂMICAS: desde AR (ÃƒÂ­ndice 44) en adelante

                $answersIndexed = $sedAnswers
                    ->get($e->numero_dni, collect())
                    ->keyBy('question');

                foreach ($dynamicColumns as $i => $modelIdentifier) {
                    $normalizedModel = preg_replace('/^questions_/', 'question_', $modelIdentifier);
                    $dynColLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($dynStartColIndex + $i);

                    $question = $questions->get($normalizedModel);
                    $answer = $answersIndexed->get($modelIdentifier);
                    $rawValue = $answer?->answer ?? null;

                    if ($rawValue === null || $rawValue === '') {
                        $cellValue = '';
                    } elseif ($normalizedModel === 'question_0') {
                        $clave = Str::lower(trim((string) $rawValue));
                        $cellValue = $question0Options[$clave] ?? $rawValue;
                    } elseif ($question && in_array($question->type, ['radio', 'checkbox-multiple', 'select'])) {
                        $decoded = json_decode($rawValue, true);
                        $selectedValues = (json_last_error() === JSON_ERROR_NONE && is_array($decoded))
                            ? array_map('strval', $decoded)
                            : [strval($rawValue)];

                        $optionMap = $question->options
                            ->mapWithKeys(fn ($opt) => [strval($opt->value) => $opt->label]);

                        $lines = [];
                        foreach ($selectedValues as $val) {
                            $label = $optionMap->get(strval($val));
                            $lines[] = '- '.($label ?? $val);
                        }

                        $cellValue = implode("\n", $lines);
                    } else {
                        $cellValue = $rawValue;
                    }

                    $sheet->setCellValue("{$dynColLetter}{$row}", $cellValue);

                    if (str_contains($cellValue, "\n")) {
                        $sheet->getStyle("{$dynColLetter}{$row}")
                            ->getAlignment()
                            ->setWrapText(true);
                    }
                }

                $row++;
            }
        });

        if ($bloquesDinamicos !== [] && $row > 3) {
            $lastDataRow = $row - 1;

            foreach ($bloquesDinamicos as $bloque) {
                $dataRange = "{$bloque['startCol']}3:{$bloque['endCol']}{$lastDataRow}";
                $sheet->getStyle($dataRange)->getBorders()->getAllBorders()
                    ->setBorderStyle(Border::BORDER_THIN)
                    ->getColor()->setARGB('FF000000');
            }
        }

        // DESCARGA STREAMED RESPONSE

        return new StreamedResponse(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->setPreCalculateFormulas(false);
            $writer->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="lista-inscritos-ugo.xlsx"',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    private function usaPreguntasNuevasSed(iterable $sedQuestions): bool
    {
        $valoresNuevos = ['si', 'sí', 's', 'no', 'n', 'personal', 'a nivel personal'];
        $valoresAnteriores = [
            'sin_interes',
            'redes_sociales',
            'estrategia_digital',
            'plan_transformacion',
            'capacitacion',
            'lideres_digitales',
            'celular',
            'internet_basico',
            'internet_alta_velocidad',
            'nube',
            'anotado',
            'excel',
            'software',
            'integrado',
        ];

        $nuevas = 0;
        $anteriores = 0;

        foreach ($sedQuestions as $sedQuestion) {
            foreach (['question_1', 'question_2', 'question_3', 'question_4'] as $campo) {
                $valor = Str::lower(trim((string) ($sedQuestion->{$campo} ?? '')));

                if ($valor === '') {
                    continue;
                }

                if (in_array($valor, $valoresNuevos, true)) {
                    $nuevas++;
                } elseif (in_array($valor, $valoresAnteriores, true)) {
                    $anteriores++;
                }
            }
        }

        return $nuevas > $anteriores;
    }

    private function valorPreguntaSed(array $pregunta, $valor): string
    {
        $texto = $valor !== null ? trim((string) $valor) : '';

        if ($texto === '') {
            return '';
        }

        $opciones = $pregunta['options'] ?? [];
        $clave = Str::lower($texto);

        if (array_key_exists($clave, $opciones)) {
            return $opciones[$clave];
        }

        if (array_key_exists($texto, $opciones)) {
            return $opciones[$texto];
        }

        return $texto;
    }

    // PP093 ***********************************************************

    public function exportInscritosPorSlugPp093(Request $request, $slug)
    {
        set_time_limit(0);
        ini_set('memory_limit', '1024M');

        // EVENTO

        $actividad = ActividadPnte::with([
            'tipoActividad:id,name',
            'nombreActividad:id,name',
            'regionRel:id,name',
            'provinciaRel:id,name',
            'distritoRel:id,name',
            'representante:id,name,lastname,middlename',
        ])
            ->where('slug', $slug)
            ->first();

        if (! $actividad) {
            return response()->json([
                'status' => 404,
                'message' => 'Actividad no encontrada',
            ], 404);
        }

        // QUERY INSCRITOS

        $query = EmpresarioActividad::with([
            'empresario' => function ($q) {
                $q->select([
                    'id',
                    'ruc',
                    'razon_social',
                    'nombre_comercial',
                    'sector_economico_id',
                    'rubro_id',
                    'actividad_comercial_nombre',
                    'region_id',
                    'provincia_id',
                    'distrito_id',
                    'direccion',
                    'pais_id',
                    'tipo_documento_id',
                    'numero_dni',
                    'apellido_paterno',
                    'apellido_materno',
                    'nombres',
                    'genero_id',
                    'discapacidad',
                    'celular',
                    'correo_electronico',
                    'tipo_empresa_id',
                    'cargo_empresa_id',
                    'fecha_nacimiento',
                    // Ã°Å¸â€Â¥ FALTABAN: se usan mÃƒÂ¡s abajo pero no estaban seleccionados
                    'venta_anual',
                    'medio_entero',
                    'academicdegree_id',
                ]);
            },

            'empresario.tipoDocumento:id,avr',
            'empresario.pais:id,name',
            'empresario.genero:id,avr',
            'empresario.region:id,name',
            'empresario.provincia:id,name',
            'empresario.distrito:id,name',
            'empresario.sectorEconomico:id,name',
            'empresario.rubro:id,name',
            'empresario.actividadComercial:id,name',
            'empresario.cargoEmpresa:id,name',
            'empresario.gradoAcademico:id,name',

        ])
            ->where('slug', $slug)

            // Ã¢Å“â€¦ FILTRO POR FECHA SELECCIONADA
            ->when($request->filled('dateEvent'), function ($q) use ($request) {
                $q->where('fecha_seleccionada', $request->input('dateEvent'));
            })

            ->orderByDesc('created_at');

        // TEMPLATE

        $templatePath = storage_path('app/plantillas/plantilla_pp093_inscritos.xlsx');

        if (! file_exists($templatePath)) {
            return response()->json([
                'status' => 404,
                'message' => 'Plantilla no encontrada',
            ], 404);
        }

        $spreadsheet = IOFactory::load($templatePath);
        $sheet = $spreadsheet->getActiveSheet();

        $pntTest = PntTest::where('slug', $slug)->first();

        $bancoPreguntas = $pntTest?->test_entrada ?? [];
        $totalPreguntasTest = count($bancoPreguntas);

        $testSalidaPreguntas = $pntTest?->test_salida ?? [];
        $totalRatings = count($testSalidaPreguntas);

        // Helper para convertir nÃƒÂºmero de columna a letra (soporta mÃƒÂ¡s allÃƒÂ¡ de Z)
        $colLetter = function (int $index) {
            return \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index);
        };

        $lastFixedColIndex = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString('AN'); // Ã°Å¸â€˜Ë† AJUSTA esta letra a la ÃƒÂºltima columna fija real de tu plantilla

        $headerRow = 2;
        $colIndex = $lastFixedColIndex;

        foreach ($sheet->getMergeCells() as $mergeRange) {
            $boundaries = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::rangeBoundaries($mergeRange);
            $rowStart = $boundaries[0][1];
            $rowEnd = $boundaries[1][1];

            if ($headerRow >= $rowStart && $headerRow <= $rowEnd) {
                $sheet->unmergeCells($mergeRange);
            }
        }

        // FECHA SELECCIONADA
        $sheet->setCellValue($colLetter($colIndex).$headerRow, 'FECHA SELECCIONADA');
        $colIndex++;

        $sheet->setCellValue($colLetter($colIndex).$headerRow, 'FECHA ASISTENCIA');
        $colIndex++;

        // T.E.
        foreach ($bancoPreguntas as $i => $pregunta) {
            $texto = $pregunta['texto'] ?? 'Pregunta '.($i + 1);
            $sheet->setCellValue($colLetter($colIndex).$headerRow, '[ENTRADA] '.mb_strtoupper($texto, 'UTF-8'));
            $colIndex++;
        }

        // T.S.
        foreach ($bancoPreguntas as $i => $pregunta) {
            $texto = $pregunta['texto'] ?? 'Pregunta '.($i + 1);
            $sheet->setCellValue($colLetter($colIndex).$headerRow, '[SALIDA] '.mb_strtoupper($texto, 'UTF-8'));
            $colIndex++;
        }

        // CASO PRÃƒÂCTICO
        $sheet->setCellValue($colLetter($colIndex).$headerRow, 'CASO PRÃƒÂCTICO');
        $colIndex++;

        // RATINGS
        foreach ($testSalidaPreguntas as $i => $pregunta) {
            $texto = $pregunta['texto'] ?? 'Rating '.($i + 1);
            $sheet->setCellValue($colLetter($colIndex).$headerRow, mb_strtoupper($texto, 'UTF-8'));
            $colIndex++;
        }

        // PROMEDIOS
        $sheet->setCellValue($colLetter($colIndex).$headerRow, 'PROMEDIO T.E.');
        $colIndex++;
        $sheet->setCellValue($colLetter($colIndex).$headerRow, 'PROMEDIO T.S.');
        $colIndex++;

        $row = 3;
        $index = 1;

        $query->chunk(1000, function ($items) use (
            &$row,
            &$index,
            $sheet,
            $actividad,
            $bancoPreguntas,
            $totalPreguntasTest,
            $testSalidaPreguntas
        ) {

            foreach ($items as $item) {

                $e = $item->empresario;

                $col = 'D';

                // NRO
                $sheet->setCellValue("{$col}{$row}", $index++);
                $col++;

                // FECHAS
                $sheet->setCellValue(
                    "{$col}{$row}",
                    collect($actividad->fechas ?? [])
                        ->map(fn ($f) => Carbon::parse($f)->format('d/m/Y'))
                        ->implode(' - ')
                );
                $col++;

                // TIPO ACTIVIDAD
                $sheet->setCellValue("{$col}{$row}", $actividad->tipoActividad?->name);
                $col++;

                // NOMBRE ACTIVIDAD
                $sheet->setCellValue("{$col}{$row}", $actividad->nombreActividad?->name);
                $col++;

                // TEMA
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($actividad->tema ?? '', 'UTF-8'));
                $col++;

                // REGION
                $sheet->setCellValue("{$col}{$row}", $actividad->regionRel?->name);
                $col++;

                // PROVINCIA
                $sheet->setCellValue("{$col}{$row}", $actividad->provinciaRel?->name);
                $col++;

                // DISTRITO
                $sheet->setCellValue("{$col}{$row}", $actividad->distritoRel?->name);
                $col++;

                // LUGAR
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($actividad->lugar ?? '', 'UTF-8'));
                $col++;

                // REPRESENTANTE
                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper(
                        trim(
                            ($actividad->representante?->name ?? '').' '.
                                ($actividad->representante?->lastname ?? '').' '.
                                ($actividad->representante?->middlename ?? '')
                        ),
                        'UTF-8'
                    )
                );
                $col++;

                // RUC
                $sheet->setCellValue("{$col}{$row}", $e?->ruc ?? '');
                $col++;

                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->razon_social ?? '', 'UTF-8'));
                $col++;

                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->nombre_comercial ?? '', 'UTF-8'));
                $col++;

                // TIPO DE EMPRESA
                $tipoEmpresa = match ($e?->tipo_empresa_id) {
                    1 => 'EIRL',
                    2 => 'SAC',
                    3 => 'SRL',
                    4 => 'PERSONA NATURAL CON NEGOCIO',
                    default => '',
                };
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($tipoEmpresa, 'UTF-8'));
                $col++;

                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->sectorEconomico?->name ?? '', 'UTF-8'));
                $col++;

                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->rubro?->name ?? '', 'UTF-8'));
                $col++;

                // ACTIVIDAD COMERCIAL
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->actividad_comercial_nombre ?? '', 'UTF-8'));
                $col++;

                // REGION (empresario)
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->region?->name ?? '', 'UTF-8'));
                $col++;

                // PROVINCIA (empresario)
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->provincia?->name ?? '', 'UTF-8'));
                $col++;

                // DISTRITO (empresario)
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->distrito?->name ?? '', 'UTF-8'));
                $col++;

                // DIRECCIÃƒâ€œN
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->direccion ?? '', 'UTF-8'));
                $col++;

                // TIPO DOCUMENTO
                $sheet->setCellValue("{$col}{$row}", $e?->tipoDocumento?->avr ?? '');
                $col++;

                // NRO DOCUMENTO
                $sheet->setCellValue("{$col}{$row}", $e?->numero_dni ?? '');
                $col++;

                // APELLIDO PATERNO
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper(trim($e?->apellido_paterno ?? ''), 'UTF-8'));
                $col++;

                // APELLIDO MATERNO
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper(trim($e?->apellido_materno ?? ''), 'UTF-8'));
                $col++;

                // NOMBRES
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->nombres ?? '', 'UTF-8'));
                $col++;

                // GÃƒâ€°NERO
                $sheet->setCellValue("{$col}{$row}", $e?->genero?->avr ?? '');
                $col++;

                // DISCAPACIDAD
                $sheet->setCellValue("{$col}{$row}", ($e?->discapacidad) ? 'SI' : 'NO');
                $col++;

                // CELULAR
                $sheet->setCellValue("{$col}{$row}", $e?->celular ?? '');
                $col++;

                // CORREO
                $sheet->setCellValue("{$col}{$row}", $e?->correo_electronico ?? '');
                $col++;

                // PAIS
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->pais?->name ?? '', 'UTF-8'));
                $col++;

                // FECHA NACIMIENTO
                $sheet->setCellValue(
                    "{$col}{$row}",
                    $e?->fecha_nacimiento ? Carbon::parse($e->fecha_nacimiento)->format('d/m/Y') : ''
                );
                $col++;

                // NIVEL EDUCATIVO
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->gradoAcademico?->name ?? '', 'UTF-8'));
                $col++;

                // CARGO EN LA EMPRESA
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e?->cargoEmpresa?->name ?? '', 'UTF-8'));
                $col++;

                // VENTA ANUAL
                $ventaAnual = match ($e?->venta_anual) {
                    1 => 's/ 54,601.00 hasta s/ 100,000.00',
                    2 => 's/ 100,001.00 hasta s/ 300,000.00',
                    3 => 's/ 300,001.00 hasta s/ 645,000.00',
                    4 => 'mÃƒÂ¡s de s/ 645,000.00',
                    default => '',
                };
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($ventaAnual, 'UTF-8'));
                $col++;

                // MEDIO POR EL QUE SE ENTERÃƒâ€œ
                $medioEntero = match ($e?->medio_entero) {
                    1 => 'SMS - mensajes al celular',
                    2 => 'Mailing - correo publicitario de convocatoria',
                    3 => 'Redes sociales - Facebook, Instagram, Telegram, TikTok, otros',
                    default => '',
                };
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($medioEntero, 'UTF-8'));
                $col++;

                // FECHA SELECCIONADA (dateEvent)
                $sheet->setCellValue(
                    "{$col}{$row}",
                    $item->fecha_seleccionada ? Carbon::parse($item->fecha_seleccionada)->format('d/m/Y') : ''
                );
                $col++;

                $sheet->setCellValue(
                    "{$col}{$row}",
                    $item->fecha_asistencia ? $item->fecha_asistencia : 'x'
                );
                $col++;

                // RESOLVER TEST ENTRADA (respuestas + correctas)
                $correctasTE = 0;
                $totalRespondidasTE = 0;

                $respuestasTE = [];

                if (! empty($item->test_entrada) && ! empty($bancoPreguntas)) {
                    foreach ($item->test_entrada as $preguntaKey => $respuestaId) {
                        $numero = (int) str_replace('pregunta_', '', $preguntaKey);
                        $preguntaBD = $bancoPreguntas[$numero - 1] ?? null;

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

                        $esCorrecta = $preguntaBD['correctaId'] == $respuestaId;
                        $totalRespondidasTE++;
                        if ($esCorrecta) {
                            $correctasTE++;
                        }

                        $respuestasTE[$numero - 1] = $respuestaTexto ?? $respuestaId;
                    }
                }

                for ($i = 0; $i < $totalPreguntasTest; $i++) {
                    $sheet->setCellValue("{$col}{$row}", mb_strtoupper($respuestasTE[$i] ?? '', 'UTF-8'));
                    $col++;
                }

                $correctasTS = 0;
                $totalRespondidasTS = 0;

                $respuestasTS = [];

                if (! empty($item->test_salida) && ! empty($bancoPreguntas)) {
                    foreach ($item->test_salida as $preguntaKey => $respuestaId) {
                        $numero = (int) str_replace('pregunta_', '', $preguntaKey);
                        $preguntaBD = $bancoPreguntas[$numero - 1] ?? null;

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

                        $esCorrecta = $preguntaBD['correctaId'] == $respuestaId;
                        $totalRespondidasTS++;
                        if ($esCorrecta) {
                            $correctasTS++;
                        }

                        $respuestasTS[$numero - 1] = $respuestaTexto ?? $respuestaId;
                    }
                }

                for ($i = 0; $i < $totalPreguntasTest; $i++) {
                    $sheet->setCellValue("{$col}{$row}", mb_strtoupper($respuestasTS[$i] ?? '', 'UTF-8'));
                    $col++;
                }

                // CASO PRÃƒÂCTICO
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($item->caso_practico ?? '', 'UTF-8'));
                $col++;

                // RATINGS dinÃƒÂ¡micos desde test_salida
                $ratingsItem = $item->ratings ?? [];

                foreach ($testSalidaPreguntas as $i => $pregunta) {

                    $ratingId = $pregunta['id'] ?? null;
                    $key = 'rating_'.$ratingId;
                    $valor = $ratingsItem[$key] ?? null;

                    $respuestaRating = null;
                    if ($valor && isset($pregunta['opciones'][$valor - 1])) {
                        $respuestaRating = $pregunta['opciones'][$valor - 1]['label'] ?? null;
                    }

                    $sheet->setCellValue("{$col}{$row}", mb_strtoupper($respuestaRating ?? '', 'UTF-8'));
                    $col++;
                }

                // PROMEDIOS (nota sobre 20)
                $promedioTE = $totalRespondidasTE > 0
                    ? round(($correctasTE / $totalRespondidasTE) * 20, 2)
                    : '';

                $promedioTS = $totalRespondidasTS > 0
                    ? round(($correctasTS / $totalRespondidasTS) * 20, 2)
                    : '';

                $sheet->setCellValue("{$col}{$row}", $promedioTE);
                $col++;

                $sheet->setCellValue("{$col}{$row}", $promedioTS);
                $col++;

                $row++;
            }
        });

        // DOWNLOAD
        return new StreamedResponse(function () use ($spreadsheet) {

            $writer = new Xlsx($spreadsheet);
            $writer->setPreCalculateFormulas(false);
            $writer->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="lista-inscritos-ugo.xlsx"',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    // UGSECO

    // public function exportInscritosPorSlugUgsc(Request $request, $slug)
    // {
    //     set_time_limit(0);
    //     ini_set('memory_limit', '1024M');

    //     // EVENTO

    //     $actividad = ActividadPnte::with([
    //         'tipoActividad:id,name',
    //         'nombreActividad:id,name',
    //         'regionRel:id,name',
    //         'provinciaRel:id,name',
    //         'distritoRel:id,name',
    //         'representante:id,name,lastname,middlename',
    //     ])
    //         ->where('slug', $slug)
    //         ->first();

    //     if (! $actividad) {
    //         return response()->json([
    //             'status' => 404,
    //             'message' => 'Actividad no encontrada',
    //         ], 404);
    //     }

    //     // QUERY INSCRITOS

    //     $query = EmpresarioActividad::with([
    //         'empresario' => function ($q) {
    //             $q->select([
    //                 'id',
    //                 'ruc',
    //                 'razon_social',
    //                 'nombre_comercial',
    //                 'sector_economico_id',
    //                 'rubro_id',
    //                 'actividad_comercial_nombre',
    //                 'region_id',
    //                 'provincia_id',
    //                 'distrito_id',
    //                 'direccion',
    //                 'pais_id',
    //                 'tipo_documento_id',
    //                 'numero_dni',
    //                 'apellido_paterno',
    //                 'apellido_materno',
    //                 'nombres',
    //                 'genero_id',
    //                 'discapacidad',
    //                 'celular',
    //                 'correo_electronico',
    //                 'fecha_nacimiento',
    //                 'coop_ruc',
    //                 'coop_razon_social',
    //                 'coop_rol',
    //                 'coop_nombre_institucion',
    //                 'cargo_empresa_id',
    //             ]);
    //         },

    //         'empresario.tipoDocumento:id,avr',
    //         'empresario.pais:id,name',
    //         'empresario.genero:id,avr',
    //         'empresario.region:id,name',
    //         'empresario.provincia:id,name',
    //         'empresario.distrito:id,name',

    //         // ǟ���.��ǽ�'��?�'�� ESTOS FALTABAN
    //         'empresario.sectorEconomico:id,name',
    //         'empresario.rubro:id,name',
    //         'empresario.cargoEmpresa:id,name',

    //         // ASISTENCIAS POR FECHA
    //         'asistencias:id,empresario_actividad_id,slug,numero_dni,fecha,fecha_hora',
    //     ])
    //         ->where('slug', $slug)

    //         // FILTRO POR FECHA SELECCIONADA
    //         ->when($request->filled('dateEvent'), function ($q) use ($request) {
    //             $q->where('fecha_seleccionada', $request->input('dateEvent'));
    //         })

    //         ->orderByDesc('created_at');

    //     // TEMPLATE

    //     $templatePath = storage_path('app/plantillas/plantilla_ugsc_download.xlsx');

    //     if (! file_exists($templatePath)) {
    //         return response()->json([
    //             'status' => 404,
    //             'message' => 'Plantilla no encontrada',
    //         ], 404);
    //     }

    //     $spreadsheet = IOFactory::load($templatePath);
    //     $sheet = $spreadsheet->getActiveSheet();

    //     // START

    //     $row = 3;
    //     $index = 1;

    //     $roles = [
    //         'dir' => 'DIRIGENTE',
    //         'soc' => 'SOCIO',
    //         'mie' => 'MIEMBRO',
    //     ];

    //     // COLUMNAS NUEVAS AL FINAL: INSTITUCION Y CARGO
    //     // Se ubican justo después de las columnas de asistencia (D..AJ fijas + una por fecha)
    //     $columnasFijas = 33; // D..AJ
    //     $inicioAsistencia = Coordinate::columnIndexFromString('D') + $columnasFijas;
    //     $columnaInstitucion = Coordinate::stringFromColumnIndex(
    //         $inicioAsistencia + count($actividad->fechas ?? [])
    //     );
    //     $columnaCargo = Coordinate::stringFromColumnIndex(
    //         $inicioAsistencia + count($actividad->fechas ?? []) + 1
    //     );

    //     $headerRow = 2;
    //     $sheet->setCellValue(
    //         "{$columnaInstitucion}{$headerRow}",
    //         'NOMBRE DE LA COOPERATIVA / INSTITUCIÓN'
    //     );
    //     $sheet->setCellValue(
    //         "{$columnaCargo}{$headerRow}",
    //         'CARGO EN LA INSTITUCIÓN'
    //     );

    //     $headerInstitucionRango = "{$columnaInstitucion}{$headerRow}";
    //     $headerCargoRango = "{$columnaCargo}{$headerRow}";
    //     $nuevosHeadersRango = "{$columnaInstitucion}{$headerRow}:{$columnaCargo}{$headerRow}";

    //     $sheet->duplicateStyle(
    //         $sheet->getStyle('AK'.$headerRow),
    //         $headerInstitucionRango.':'.$headerCargoRango
    //     );

    //     $sheet->getStyle($nuevosHeadersRango)->getFill()
    //         ->setFillType(Fill::FILL_SOLID)
    //         ->getStartColor()->setARGB('FFED7D31');

    //     $sheet->getStyle($nuevosHeadersRango)->getFont()
    //         ->getColor()->setARGB('FFFFFFFF');

    //     $sheet->getStyle($nuevosHeadersRango)->getFont()->setBold(true);

    //     // Celda de título (fila 1) para las columnas nuevas
    //     $sheet->setCellValue(
    //         "{$columnaInstitucion}1",
    //         'DATOS DE LA INSTITUCIÓN'
    //     );
    //     $sheet->duplicateStyle($sheet->getStyle('AK1'), "{$columnaInstitucion}1:{$columnaCargo}1");
    //     $sheet->getStyle("{$columnaInstitucion}1:{$columnaCargo}1")->getFill()
    //         ->setFillType(Fill::FILL_SOLID)
    //         ->getStartColor()->setARGB('FFED7D31');
    //     $sheet->getStyle("{$columnaInstitucion}1:{$columnaCargo}1")->getFont()
    //         ->getColor()->setARGB('FFFFFFFF');

    //     $query->chunk(1000, function ($items) use (
    //         &$row,
    //         &$index,
    //         $sheet,
    //         $actividad,
    //         $roles,
    //         $columnaInstitucion,
    //         $columnaCargo
    //     ) {

    //         foreach ($items as $item) {

    //             $e = $item->empresario;

    //             $col = 'D';

    //             // NRO
    //             $sheet->setCellValue("{$col}{$row}", $index++);
    //             $col++;

    //             // FECHAS
    //             $sheet->setCellValue(
    //                 "{$col}{$row}",
    //                 collect($actividad->fechas ?? [])
    //                     ->map(fn ($f) => Carbon::parse($f)->format('d/m/Y'))
    //                     ->implode(' - ')
    //             );
    //             $col++;

    //             // TIPO ACTIVIDAD
    //             $sheet->setCellValue("{$col}{$row}", $actividad->tipoActividad?->name);
    //             $col++;

    //             // NOMBRE ACTIVIDAD
    //             $sheet->setCellValue("{$col}{$row}", $actividad->nombreActividad?->name);
    //             $col++;

    //             // TEMA
    //             $sheet->setCellValue("{$col}{$row}", mb_strtoupper($actividad->tema ?? '', 'UTF-8'));
    //             $col++;

    //             // REGION
    //             $sheet->setCellValue("{$col}{$row}", $actividad->regionRel?->name);
    //             $col++;

    //             // PROVINCIA
    //             $sheet->setCellValue("{$col}{$row}", $actividad->provinciaRel?->name);
    //             $col++;

    //             // DISTRITO
    //             $sheet->setCellValue("{$col}{$row}", $actividad->distritoRel?->name);
    //             $col++;

    //             // LUGAR
    //             $sheet->setCellValue("{$col}{$row}", mb_strtoupper($actividad->lugar ?? '', 'UTF-8'));
    //             $col++;

    //             // REPRESENTANTE
    //             $sheet->setCellValue(
    //                 "{$col}{$row}",
    //                 mb_strtoupper(trim(($actividad->representante?->name ?? '').' '.($actividad->representante?->lastname ?? '').' '.($actividad->representante?->middlename ?? '')), 'UTF-8')
    //             );
    //             $col++;

    //             // COOP RUC (AC)
    //             $sheet->setCellValue("{$col}{$row}", $e->coop_ruc);
    //             $col++;

    //             // COOP RAZON SOCIAL (AD)
    //             $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->coop_razon_social ?? '', 'UTF-8'));
    //             $col++;

    //             // COOP ROL (AE)
    //             $sheet->setCellValue("{$col}{$row}", $roles[$e->coop_rol] ?? '');
    //             $col++;

    //             // RUC
    //             $sheet->setCellValue("{$col}{$row}", $e->ruc);
    //             $col++;

    //             // RAZÃƒâ€œN SOCIAL
    //             $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->razon_social ?? '', 'UTF-8'));
    //             $col++;

    //             // NOMBRE COMERCIAL
    //             $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->nombre_comercial ?? '', 'UTF-8'));
    //             $col++;

    //             // SECTOR ECONÃƒâ€œMICO
    //             $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->sectorEconomico?->name ?? '', 'UTF-8'));
    //             $col++;

    //             // RUBRO
    //             $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->rubro?->name ?? '', 'UTF-8'));
    //             $col++;

    //             // ACTIVIDAD COMERCIAL
    //             $sheet->setCellValue(
    //                 "{$col}{$row}",
    //                 mb_strtoupper($e->actividadComercial?->name ?? $e->actividad_comercial_nombre ?? '', 'UTF-8')
    //             );
    //             $col++;

    //             // REGION (empresario)
    //             $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->region?->name ?? '', 'UTF-8'));
    //             $col++;

    //             // PROVINCIA (empresario)
    //             $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->provincia?->name ?? '', 'UTF-8'));
    //             $col++;

    //             // DISTRITO (empresario)
    //             $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->distrito?->name ?? '', 'UTF-8'));
    //             $col++;

    //             // DIRECCIÃƒâ€œN
    //             $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->direccion ?? '', 'UTF-8'));
    //             $col++;

    //             // TIPO DOCUMENTO
    //             $sheet->setCellValue("{$col}{$row}", $e->tipoDocumento?->avr);
    //             $col++;

    //             // NRO DOCUMENTO
    //             $sheet->setCellValue("{$col}{$row}", $e->numero_dni);
    //             $col++;

    //             // APELLIDO PATERNO
    //             $sheet->setCellValue("{$col}{$row}", mb_strtoupper(trim($e->apellido_paterno ?? ''), 'UTF-8'));
    //             $col++;

    //             // APELLIDO MATERNO
    //             $sheet->setCellValue("{$col}{$row}", mb_strtoupper(trim($e->apellido_materno ?? ''), 'UTF-8'));
    //             $col++;

    //             // NOMBRES
    //             $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->nombres ?? '', 'UTF-8'));
    //             $col++;

    //             // GÃƒâ€°NERO
    //             $sheet->setCellValue("{$col}{$row}", $e->genero?->avr);
    //             $col++;

    //             // DISCAPACIDAD
    //             $sheet->setCellValue("{$col}{$row}", $e->discapacidad ? 'SI' : 'NO');
    //             $col++;

    //             // CELULAR
    //             $sheet->setCellValue("{$col}{$row}", $e->celular);
    //             $col++;

    //             // CORREO
    //             $sheet->setCellValue("{$col}{$row}", $e->correo_electronico);
    //             $col++;

    //             // PAIS
    //             $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->pais?->name ?? '', 'UTF-8'));
    //             $col++;

    //             // ASISTENCIA POR FECHA (una columna por cada fecha del evento) UGSC
    //             foreach ($actividad->fechas ?? [] as $fecha) {
    //                 $asistio = false;
    //                 $asistencia = null;
    //                 foreach (($item->asistencias ?? []) as $a) {
    //                     try {
    //                         $fa = $a->fecha ? $a->fecha->format('Y-m-d') : null;
    //                         if ($fa === $fecha) {
    //                             $asistencia = $a;
    //                             $asistio = true;
    //                             break;
    //                         }
    //                     } catch (\Exception $e) {
    //                         continue;
    //                     }
    //                 }
    //                 $sheet->setCellValue(
    //                     "{$col}{$row}",
    //                     $asistio ? ($asistencia->fecha_hora ? $asistencia->fecha_hora->format('d/m/Y H:i') : 'SI') : 'x'
    //                 );
    //                 $col++;
    //             }

    //             $row++;
    //         }
    //     });

    //     // DOWNLOAD

    //     return new StreamedResponse(function () use ($spreadsheet) {

    //         $writer = new Xlsx($spreadsheet);

    //         // Ã°Å¸â€Â¥ mejora rendimiento
    //         $writer->setPreCalculateFormulas(false);

    //         $writer->save('php://output');
    //     }, 200, [
    //         'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    //         'Content-Disposition' => 'attachment; filename="lista-inscritos-ugo.xlsx"',
    //         'Cache-Control' => 'max-age=0',
    //     ]);
    // }

    public function exportInscritosPorSlugUgsc(Request $request, $slug)
    {
        set_time_limit(0);
        ini_set('memory_limit', '1024M');

        // ==========================================
        // EVENTO
        // ==========================================

        $actividad = ActividadPnte::with([
            'tipoActividad:id,name',
            'nombreActividad:id,name',
            'regionRel:id,name',
            'provinciaRel:id,name',
            'distritoRel:id,name',
            'representante:id,name,lastname,middlename',
        ])
            ->where('slug', $slug)
            ->first();

        if (! $actividad) {
            return response()->json([
                'status' => 404,
                'message' => 'Actividad no encontrada',
            ], 404);
        }

        // Fechas del evento
        $fechasEvento = collect($actividad->fechas ?? [])->values();

        // ==========================================
        // QUERY INSCRITOS
        // ==========================================

        $query = EmpresarioActividad::with([

            'empresario' => function ($q) {
                $q->select([
                    'id',
                    'ruc',
                    'razon_social',
                    'nombre_comercial',
                    'sector_economico_id',
                    'rubro_id',
                    'actividad_comercial_nombre',
                    'region_id',
                    'provincia_id',
                    'distrito_id',
                    'direccion',
                    'pais_id',
                    'tipo_documento_id',
                    'numero_dni',
                    'apellido_paterno',
                    'apellido_materno',
                    'nombres',
                    'genero_id',
                    'discapacidad',
                    'celular',
                    'correo_electronico',
                    'fecha_nacimiento',
                    'coop_ruc',
                    'coop_razon_social',
                    'coop_rol',
                    'coop_nombre_institucion',
                    'cargo_empresa_id',
                ]);
            },

            // Relaciones del empresario
            'empresario.tipoDocumento:id,avr',
            'empresario.pais:id,name',
            'empresario.genero:id,avr',

            'empresario.region:id,name',
            'empresario.provincia:id,name',
            'empresario.distrito:id,name',

            'empresario.sectorEconomico:id,name',
            'empresario.rubro:id,name',
            'empresario.cargoEmpresa:id,name',

            'empresario.actividadComercial:id,name',

            // Asistencias por fecha
            'asistencias:id,empresario_actividad_id,slug,numero_dni,fecha,fecha_hora',

        ])
            ->where('slug', $slug)

            // FILTRO POR FECHA SELECCIONADA
            ->when($request->filled('dateEvent'), function ($q) use ($request) {
                $q->where('fecha_seleccionada', $request->input('dateEvent'));
            })

            ->orderByDesc('created_at');

        // ==========================================
        // TEMPLATE EXCEL
        // ==========================================

        $templatePath = storage_path(
            'app/plantillas/plantilla_ugsc_download.xlsx'
        );

        if (! file_exists($templatePath)) {
            return response()->json([
                'status' => 404,
                'message' => 'Plantilla no encontrada',
            ], 404);
        }

        $spreadsheet = IOFactory::load($templatePath);
        $sheet = $spreadsheet->getActiveSheet();

        // ==========================================
        // CONFIGURACIÓN INICIAL
        // ==========================================

        $row = 3;
        $index = 1;

        $roles = [
            'dir' => 'DIRIGENTE',
            'soc' => 'SOCIO',
            'mie' => 'MIEMBRO',
        ];

        // ==========================================
        // COLUMNAS
        // ==========================================

        // Columnas fijas desde D hasta AJ
        $columnasFijas = 33;

        // Inicio de asistencias: AK
        $inicioAsistencia = Coordinate::columnIndexFromString('D')
            + $columnasFijas;

        // Columna institución después de todas las asistencias
        $columnaInstitucion = Coordinate::stringFromColumnIndex(
            $inicioAsistencia + $fechasEvento->count()
        );

        // Columna cargo
        $columnaCargo = Coordinate::stringFromColumnIndex(
            $inicioAsistencia + $fechasEvento->count() + 1
        );

        // ==========================================
        // ENCABEZADOS NUEVOS
        // ==========================================

        $headerRow = 2;

        $sheet->setCellValue(
            "{$columnaInstitucion}{$headerRow}",
            'NOMBRE DE LA COOPERATIVA / INSTITUCIÓN'
        );

        $sheet->setCellValue(
            "{$columnaCargo}{$headerRow}",
            'CARGO EN LA INSTITUCIÓN'
        );

        $nuevosHeadersRango = "{$columnaInstitucion}{$headerRow}:{$columnaCargo}{$headerRow}";

        // Copiar estilo de encabezado existente
        $sheet->duplicateStyle(
            $sheet->getStyle('AK'.$headerRow),
            $nuevosHeadersRango
        );

        // Fondo naranja
        $sheet->getStyle($nuevosHeadersRango)
            ->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()
            ->setARGB('FFED7D31');

        // Texto blanco
        $sheet->getStyle($nuevosHeadersRango)
            ->getFont()
            ->getColor()
            ->setARGB('FFFFFFFF');

        // Negrita
        $sheet->getStyle($nuevosHeadersRango)
            ->getFont()
            ->setBold(true);

        // ==========================================
        // TÍTULO DE LAS NUEVAS COLUMNAS
        // ==========================================

        $sheet->setCellValue(
            "{$columnaInstitucion}1",
            'DATOS DE LA INSTITUCIÓN'
        );

        $rangoTitulo = "{$columnaInstitucion}1:{$columnaCargo}1";

        $sheet->duplicateStyle(
            $sheet->getStyle('AK1'),
            $rangoTitulo
        );

        $sheet->getStyle($rangoTitulo)
            ->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()
            ->setARGB('FFED7D31');

        $sheet->getStyle($rangoTitulo)
            ->getFont()
            ->getColor()
            ->setARGB('FFFFFFFF');

        // ==========================================
        // EXPORTACIÓN POR BLOQUES
        // ==========================================

        $query->chunk(1000, function ($items) use (
            &$row,
            &$index,
            $sheet,
            $actividad,
            $roles,
            $fechasEvento,
            $columnaInstitucion,
            $columnaCargo
        ) {

            foreach ($items as $item) {

                $empresario = $item->empresario;

                $col = 'D';

                // ==========================================
                // NRO
                // ==========================================

                $sheet->setCellValue(
                    "{$col}{$row}",
                    $index++
                );

                $col++;

                // ==========================================
                // FECHAS DEL EVENTO
                // ==========================================

                $sheet->setCellValue(
                    "{$col}{$row}",
                    $fechasEvento
                        ->map(fn ($f) => Carbon::parse($f)->format('d/m/Y'))
                        ->implode(' - ')
                );

                $col++;

                // ==========================================
                // TIPO ACTIVIDAD
                // ==========================================

                $sheet->setCellValue(
                    "{$col}{$row}",
                    $actividad->tipoActividad?->name
                );

                $col++;

                // ==========================================
                // NOMBRE ACTIVIDAD
                // ==========================================

                $sheet->setCellValue(
                    "{$col}{$row}",
                    $actividad->nombreActividad?->name
                );

                $col++;

                // ==========================================
                // TEMA
                // ==========================================

                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper($actividad->tema ?? '', 'UTF-8')
                );

                $col++;

                // ==========================================
                // UBICACIÓN DEL EVENTO
                // ==========================================

                $sheet->setCellValue(
                    "{$col}{$row}",
                    $actividad->regionRel?->name
                );

                $col++;

                $sheet->setCellValue(
                    "{$col}{$row}",
                    $actividad->provinciaRel?->name
                );

                $col++;

                $sheet->setCellValue(
                    "{$col}{$row}",
                    $actividad->distritoRel?->name
                );

                $col++;

                // ==========================================
                // LUGAR
                // ==========================================

                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper($actividad->lugar ?? '', 'UTF-8')
                );

                $col++;

                // ==========================================
                // REPRESENTANTE
                // ==========================================

                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper(
                        trim(
                            ($actividad->representante?->name ?? '').' '.
                            ($actividad->representante?->lastname ?? '').' '.
                            ($actividad->representante?->middlename ?? '')
                        ),
                        'UTF-8'
                    )
                );

                $col++;

                // ==========================================
                // COOPERATIVA
                // ==========================================

                // COOP RUC
                $sheet->setCellValue(
                    "{$col}{$row}",
                    $empresario?->coop_ruc
                );

                $col++;

                // COOP RAZÓN SOCIAL
                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper(
                        $empresario?->coop_razon_social ?? '',
                        'UTF-8'
                    )
                );

                $col++;

                // COOP ROL
                $sheet->setCellValue(
                    "{$col}{$row}",
                    $roles[$empresario?->coop_rol] ?? ''
                );

                $col++;

                // ==========================================
                // DATOS DE LA EMPRESA
                // ==========================================

                // RUC
                $sheet->setCellValue(
                    "{$col}{$row}",
                    $empresario?->ruc
                );

                $col++;

                // RAZÓN SOCIAL
                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper(
                        $empresario?->razon_social ?? '',
                        'UTF-8'
                    )
                );

                $col++;

                // NOMBRE COMERCIAL
                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper(
                        $empresario?->nombre_comercial ?? '',
                        'UTF-8'
                    )
                );

                $col++;

                // SECTOR ECONÓMICO
                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper(
                        $empresario?->sectorEconomico?->name ?? '',
                        'UTF-8'
                    )
                );

                $col++;

                // RUBRO
                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper(
                        $empresario?->rubro?->name ?? '',
                        'UTF-8'
                    )
                );

                $col++;

                // ACTIVIDAD COMERCIAL
                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper(
                        $empresario?->actividadComercial?->name
                            ?? $empresario?->actividad_comercial_nombre
                            ?? '',
                        'UTF-8'
                    )
                );

                $col++;

                // ==========================================
                // UBICACIÓN DEL EMPRESARIO
                // ==========================================

                // REGIÓN
                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper(
                        $empresario?->region?->name ?? '',
                        'UTF-8'
                    )
                );

                $col++;

                // PROVINCIA
                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper(
                        $empresario?->provincia?->name ?? '',
                        'UTF-8'
                    )
                );

                $col++;

                // DISTRITO
                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper(
                        $empresario?->distrito?->name ?? '',
                        'UTF-8'
                    )
                );

                $col++;

                // DIRECCIÓN
                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper(
                        $empresario?->direccion ?? '',
                        'UTF-8'
                    )
                );

                $col++;

                // ==========================================
                // DATOS PERSONALES
                // ==========================================

                // TIPO DOCUMENTO
                $sheet->setCellValue(
                    "{$col}{$row}",
                    $empresario?->tipoDocumento?->avr
                );

                $col++;

                // NRO DOCUMENTO
                $sheet->setCellValue(
                    "{$col}{$row}",
                    $empresario?->numero_dni
                );

                $col++;

                // APELLIDO PATERNO
                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper(
                        trim($empresario?->apellido_paterno ?? ''),
                        'UTF-8'
                    )
                );

                $col++;

                // APELLIDO MATERNO
                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper(
                        trim($empresario?->apellido_materno ?? ''),
                        'UTF-8'
                    )
                );

                $col++;

                // NOMBRES
                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper(
                        $empresario?->nombres ?? '',
                        'UTF-8'
                    )
                );

                $col++;

                // GÉNERO
                $sheet->setCellValue(
                    "{$col}{$row}",
                    $empresario?->genero?->avr
                );

                $col++;

                // DISCAPACIDAD
                $sheet->setCellValue(
                    "{$col}{$row}",
                    $empresario?->discapacidad ? 'SI' : 'NO'
                );

                $col++;

                // CELULAR
                $sheet->setCellValue(
                    "{$col}{$row}",
                    $empresario?->celular
                );

                $col++;

                // CORREO
                $sheet->setCellValue(
                    "{$col}{$row}",
                    $empresario?->correo_electronico
                );

                $col++;

                // PAÍS
                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper(
                        $empresario?->pais?->name ?? '',
                        'UTF-8'
                    )
                );

                $col++;

                // ==========================================
                // ASISTENCIA POR FECHA (UGSC)
                // ==========================================

                // Indexar asistencias por fecha para evitar
                // recorrerlas nuevamente por cada fecha del evento.

                $asistenciasPorFecha = [];

                foreach (($item->asistencias ?? []) as $registro) {

                    try {

                        if (! $registro->fecha) {
                            continue;
                        }

                        $fechaAsistencia = Carbon::parse(
                            $registro->fecha
                        )->format('Y-m-d');

                        // Conservar el primer registro de cada fecha
                        if (! isset($asistenciasPorFecha[$fechaAsistencia])) {
                            $asistenciasPorFecha[$fechaAsistencia] = $registro;
                        }

                    } catch (\Throwable $exception) {

                        continue;

                    }
                }

                // Recorrer fechas del evento
                foreach ($fechasEvento as $fecha) {

                    $fechaObjetivo = Carbon::parse($fecha)
                        ->format('Y-m-d');

                    $asistencia = $asistenciasPorFecha[$fechaObjetivo] ?? null;

                    if ($asistencia) {

                        $valorAsistencia = $asistencia->fecha_hora
                            ? Carbon::parse($asistencia->fecha_hora)->format('d/m/Y H:i')
                            : 'SI';

                    } else {

                        $valorAsistencia = 'x';

                    }

                    $sheet->setCellValue(
                        "{$col}{$row}",
                        $valorAsistencia
                    );

                    $col++;
                }

                // ==========================================
                // NUEVAS COLUMNAS: INSTITUCIÓN Y CARGO
                // ==========================================

                // NOMBRE DE LA COOPERATIVA / INSTITUCIÓN
                $sheet->setCellValue(
                    "{$columnaInstitucion}{$row}",
                    mb_strtoupper(
                        $empresario?->coop_nombre_institucion ?? '',
                        'UTF-8'
                    )
                );

                // CARGO EN LA INSTITUCIÓN
                $sheet->setCellValue(
                    "{$columnaCargo}{$row}",
                    mb_strtoupper(
                        $empresario?->cargoEmpresa?->name ?? '',
                        'UTF-8'
                    )
                );

                // ==========================================
                // SIGUIENTE FILA
                // ==========================================

                $row++;
            }
        });

        // ==========================================
        // DESCARGA EXCEL
        // ==========================================

        return new StreamedResponse(function () use ($spreadsheet) {

            $writer = new Xlsx($spreadsheet);

            // Mejora de rendimiento
            $writer->setPreCalculateFormulas(false);

            $writer->save('php://output');

        }, 200, [

            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',

            'Content-Disposition' => 'attachment; filename="lista-inscritos-ugsc.xlsx"',

            'Cache-Control' => 'max-age=0',

        ]);
    }

    // FERIAS + COMPLEMENTO

    public function exportInscritosFeriaPorSlug(Request $request, $slug)
    {
        set_time_limit(0);
        ini_set('memory_limit', '1024M');

        $search = trim($request->input('name', ''));
        $soloAprobados = $request->boolean('fecha_asistencia');

        // EVENTO (para encabezado informativo, opcional)
        $event = ActividadPnte::select('id', 'slug', 'tema', 'fechas', 'nombre_actividad_id', 'descripcion')
            ->where('slug', $slug)
            ->first();

        if (! $event) {
            return response()->json([
                'status' => 404,
                'message' => 'Actividad no encontrada',
            ], 404);
        }

        // Solo ferias papa (eventInfo.especial === 'feria_papa') llevan prioridades y fotos
        $esPapa = $event->descripcion === 'feria_papa';

        // MISMA QUERY QUE inscritosFeriaPorSlug
        $query = EmpresarioActividad::with([
            'emprendimiento',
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
            'empresario.archivosFerias.archivo',
            'empresario.feriasPapa.image1',
            'empresario.feriasPapa.image2',
        ])
            ->where('slug', $slug)
            ->when($soloAprobados, function ($q) {
                $q->whereNotNull('fecha_asistencia')
                    ->where('fecha_asistencia', '<>', '');
            })
            ->when($request->filled('prioridad'), function ($q) use ($request, $event) {
                $prioridad = $request->input('prioridad');
                $q->whereHas('empresario.feriasPapa', function ($pq) use ($event, $prioridad) {
                    $pq->where('actividad_id', $event?->id)
                        ->where(function ($w) use ($prioridad) {
                            $w->where('prioridad_1', $prioridad)
                                ->orWhere('prioridad_2', $prioridad);
                        });
                });
            })
            ->when($search, function ($q) use ($search) {
                $q->whereHas('empresario', function ($emp) use ($search) {
                    $emp->where('ruc', 'LIKE', "%{$search}%")
                        ->orWhere('numero_dni', 'LIKE', "%{$search}%")
                        ->orWhere('apellido_paterno', 'LIKE', "%{$search}%")
                        ->orWhere('apellido_materno', 'LIKE', "%{$search}%")
                        ->orWhere('nombres', 'LIKE', "%{$search}%")
                        ->orWhere('razon_social', 'LIKE', "%{$search}%")
                        ->orWhere('nombre_comercial', 'LIKE', "%{$search}%")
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
            ->orderByDesc('created_at');

        // SPREADSHEET DESDE CERO
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Inscritos Feria');

        // Mismas columnas y orden que la tabla del frontend (ferias-inscritos.vue)
        $headers = array_merge(
            ['N°', 'APROBADOS'],
            $esPapa ? ['LUGAR DE PRIORIDAD 1', 'LUGAR DE PRIORIDAD 2'] : [],
            [
                'RUC', 'RAZÓN SOCIAL', 'NOMBRE COMERCIAL',
                'SECTOR ECONÓMICO', 'RUBRO', 'ACTIVIDAD COMERCIAL',
                'PAÍS NACIMIENTO', 'REGIÓN', 'PROVINCIA', 'DISTRITO', 'DIRECCIÓN',
                'TIPO DE DOCUMENTO', 'NÚMERO DE DOCUMENTO',
                'APELLIDO PATERNO', 'APELLIDO MATERNO', 'NOMBRES',
                'GÉNERO', '¿TIENE ALGUNA DISCAPACIDAD?', 'CELULAR', 'CORREO', 'FECHA DE NACIMIENTO', 'EDAD',
                'REDES SOCIALES',
                // EMPRENDIMIENTO
                'PERTENECE A GREMIO', 'NOMBRE GREMIO',
                'CAP. PRODUCCIÓN MENSUAL',
                '% PROD. PLANTA PROPIA',
                '% PROD. MAQUILA',
                'TIENE PUNTOS DE VENTA', 'NUM. PUNTOS DE VENTA',
                'DESCRIPCIÓN DEL NEGOCIO',
                'PAGOS POS',
                'YAPE / PLIN',
                'VENTAS ONLINE',
                'NOMBRE TIENDA VIRTUAL',
                'DELIVERY',
                'FACTURA ELECTRÓNICA',
                'PARTICIPÓ PRODUCE',
                'NOMBRE SERVICIO',
                'PARTICIPÓ FERIA',
                'EVENTO EN QUE PARTICIPÓ',
                'FORMALIZADO TU EMPRESA',
                'MARCA EN INDECOPI',
                'LOGROS DE LA EMPRESA',
                'REPORTE TRIBUTARIO',
                'FECHA Y HORA DE INSCRIPCIÓN',
            ]
        );

        $headerRow = 1;
        $lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($headers));
        foreach ($headers as $i => $title) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
            $sheet->setCellValue("{$col}{$headerRow}", $title);
        }

        // Estilo corporativo del encabezado
        $headerRange = "A{$headerRow}:{$lastCol}{$headerRow}";
        $sheet->getStyle($headerRange)->applyFromArray([
            'font' => [
                'bold' => true,
                'color' => ['argb' => 'FFFFFFFF'],
                'size' => 11,
            ],
            'fill' => [
                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                'startColor' => ['argb' => 'FF1F4E79'],
            ],
            'alignment' => [
                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
                    'color' => ['argb' => 'FFBDD7EE'],
                ],
            ],
        ]);
        $sheet->getRowDimension($headerRow)->setRowHeight(45);

        // Fila fija + filtros
        $sheet->freezePane('B2');
        $sheet->setAutoFilter($headerRange);

        $row = 2;
        $index = 1;

        $items = $query->get();

        foreach ($items as $item) {

            $e = $item->empresario;
            $emp = $item->emprendimiento;

            $col = 1;
            $set = function ($value) use (&$col, $sheet, &$row) {
                $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col);
                $v = $this->excelSafe($value);
                // Valores no seteados (null o vacÃ­o) llevan guion
                if ($v === null || (is_string($v) && trim($v) === '')) {
                    $v = '-';
                }
                $sheet->setCellValue("{$letter}{$row}", $v);
                $col++;
            };

            $set($index++);
            $set($item->fecha_asistencia ? 'SI' : 'NO');

            // PAPA: prioridades y fotos (solo ferias feria_papa)
            if ($esPapa) {
                $papa = $e?->feriasPapa?->firstWhere('actividad_id', $item->actividad_id);
                $set($papa?->prioridad_1 ? $this->feriaNombre($papa->prioridad_1) : null);
                $set($papa?->prioridad_2 ? $this->feriaNombre($papa->prioridad_2) : null);
                // $set($papa?->image1?->name);
                // $set($papa?->image2?->name);
            }

            $set($e?->ruc);
            $set($e?->razon_social ? mb_strtoupper($e->razon_social, 'UTF-8') : null);
            $set($e?->nombre_comercial ? mb_strtoupper($e->nombre_comercial, 'UTF-8') : null);

            $set($e?->sectorEconomico?->name ? mb_strtoupper($e->sectorEconomico->name, 'UTF-8') : null);
            $set($e?->rubro?->name ? mb_strtoupper($e->rubro->name, 'UTF-8') : null);
            $set(
                $e?->actividadComercial?->name
                    ? mb_strtoupper($e->actividadComercial->name, 'UTF-8')
                    : ($e?->actividad_comercial_nombre ? mb_strtoupper($e->actividad_comercial_nombre, 'UTF-8') : null)
            );

            $set($e?->pais?->name);
            $set($e?->region?->name);
            $set($e?->provincia?->name);
            $set($e?->distrito?->name);
            $set($e?->direccion ? mb_strtoupper($e->direccion, 'UTF-8') : null);

            $set($e?->tipoDocumento?->avr);
            $set($e?->numero_dni);

            $set($e?->apellido_paterno ? mb_strtoupper($e->apellido_paterno, 'UTF-8') : null);
            $set($e?->apellido_materno ? mb_strtoupper($e->apellido_materno, 'UTF-8') : null);
            $set($e?->nombres ? mb_strtoupper($e->nombres, 'UTF-8') : null);

            $set($e?->genero?->avr);
            $set(isset($e?->discapacidad) ? ($e->discapacidad ? 'SI' : 'NO') : null);
            $set($e?->celular);
            $set($e?->correo_electronico);
            $set($e?->fecha_nacimiento ? \Carbon\Carbon::parse($e->fecha_nacimiento)->format('d/m/Y') : null);
            $set($e->edad ?? null);

            $set($this->redesSocialesTexto($emp?->redes_sociales));

            // EMPRENDIMIENTO
            $set($this->sino($emp?->pertenece_gremio));
            $set($emp?->nombre_gremio);
            $set($emp?->cap_prod_mensual);
            $set($emp?->porc_prod_planta);
            $set($emp?->porc_prod_maquila);
            $set($this->sino($emp?->tiene_puntos_venta));
            $set($emp?->num_puntos_ventas);
            $set($emp?->desc_negocio);
            $set($this->sino($emp?->pos));
            $set($this->sino($emp?->yape_plim));
            $set($this->sino($emp?->tiene_tiendas));
            $set($emp?->nombre_tienda);
            $set($this->sino($emp?->tiene_delivery));
            $set($this->sino($emp?->factura_electronica));
            $set($this->sino($emp?->participado_produce));
            $set($emp?->nombre_servicio);
            $set($this->sino($emp?->participado_feria));
            $set($emp?->nombre_feria);
            $set($this->sino($emp?->formalizado_produce));
            $set($this->sino($emp?->indecopi));
            $set($emp?->logros_empresa);

            $set($e?->archivosFerias?->sortByDesc('id')->first()?->archivo?->nombre_original);

            $set($item->created_at?->format('d/m/Y h:i a'));

            $row++;
        }

        // Todas las columnas en ancho 15; Lugar de prioridad 1 y 2 en ancho 26
        $anchos26 = ['LUGAR DE PRIORIDAD 1', 'LUGAR DE PRIORIDAD 2'];
        foreach (range(1, count($headers)) as $colIndex) {
            $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIndex);
            $ancho = in_array($headers[$colIndex - 1] ?? null, $anchos26, true) ? 26 : 15;
            $sheet->getColumnDimension($letter)->setAutoSize(false)->setWidth($ancho);
        }

        // Columna de redes sociales: sin ajuste de texto automÃ¡tico
        $redesColIndex = array_search('REDES SOCIALES', $headers, true);
        if ($redesColIndex !== false) {
            $redesLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($redesColIndex + 1);
            $sheet->getStyle("{$redesLetter}2:{$redesLetter}{$sheet->getHighestRow()}")
                ->getAlignment()->setWrapText(false);
        }

        // Bloque RUC â†’ DIRECCIÃ“N: ancho 15 y fondo azul para diferenciarlo
        $idxRuc = array_search('RUC', $headers, true);
        $idxDir = array_search('DIRECCIÃ“N', $headers, true);
        if ($idxRuc !== false && $idxDir !== false && $idxDir >= $idxRuc) {
            for ($c = $idxRuc + 1; $c <= $idxDir + 1; $c++) {
                $letra = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c);
                $sheet->getColumnDimension($letra)->setAutoSize(false)->setWidth(15);
            }
            $ini = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($idxRuc + 1);
            $fin = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($idxDir + 1);
            // Solo la cabecera del bloque en azul (los datos quedan sin fondo)
            $sheet->getStyle("{$ini}{$headerRow}:{$fin}{$headerRow}")->applyFromArray([
                'fill' => [
                    'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                    'startColor' => ['argb' => 'FF2E75B6'],
                ],
            ]);
        }

        // Bloque TIPO DE DOCUMENTO â†’ CORREO: ancho 15 y cabecera naranja oscuro al 70%
        $idxDoc = array_search('TIPO DE DOCUMENTO', $headers, true);
        $idxCorreo = array_search('FECHA DE NACIMIENTO', $headers, true);
        $idxCorreo = array_search('CORREO', $headers, true);
        if ($idxDoc !== false && $idxCorreo !== false && $idxCorreo >= $idxDoc) {
            for ($c = $idxDoc + 1; $c <= $idxCorreo + 1; $c++) {
                $letra = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c);
                $sheet->getColumnDimension($letra)->setAutoSize(false)->setWidth(15);
            }
            $iniN = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($idxDoc + 1);
            $finN = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($idxCorreo + 1);
            // Solo la cabecera en naranja oscuro al 70% (los datos quedan sin fondo)
            $sheet->getStyle("{$iniN}{$headerRow}:{$finN}{$headerRow}")->applyFromArray([
                'fill' => [
                    'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                    'startColor' => ['argb' => 'B2ED7D31'],
                ],
            ]);
        }

        // Columnas W y X: mismo fondo naranja que la columna V
        $sheet->getStyle("W{$headerRow}:X{$headerRow}")->applyFromArray([
            'fill' => [
                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                'startColor' => ['argb' => 'B2ED7D31'],
            ],
        ]);

        // Contenido centrado (solo datos, la cabecera ya estÃ¡ centrada)
        $centradas = [
            'N°', 'APROBADOS', 'RUC', 'SECTOR ECONÓMICO', 'PAÍS NACIMIENTO',
            'TIPO DE DOCUMENTO', 'NÚMERO DE DOCUMENTO', 'GÉNERO',
            '¿TIENE ALGUNA DISCAPACIDAD?', 'CELULAR', 'FECHA DE NACIMIENTO', 'PERTENECE A GREMIO',
            'TIENE PUNTOS DE VENTA', 'NUM. PUNTOS DE VENTA', 'PAGOS POS',
            'YAPE / PLIN', 'VENTAS ONLINE', 'DELIVERY', 'FACTURA ELECTRÓNICA',
            'PARTICIPÓ PRODUCE', 'PARTICIPÓ FERIA', 'FORMALIZADO TU EMPRESA',
            'MARCA EN INDECOPI', 'FECHA Y HORA DE INSCRIPCIÓN',
        ];
        $ultimaFilaC = max(2, $sheet->getHighestRow());
        foreach ($centradas as $titulo) {
            $idxC = array_search($titulo, $headers, true);
            if ($idxC === false) {
                continue;
            }
            $letraC = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($idxC + 1);
            $sheet->getStyle("{$letraC}2:{$letraC}{$ultimaFilaC}")
                ->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
        }

        return new StreamedResponse(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->setPreCalculateFormulas(false);
            $writer->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="inscritos-feria-'.$slug.'.xlsx"',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    private function excelSafe($value)
    {
        if (is_null($value)) {
            return null;
        }

        if ($value instanceof \Carbon\Carbon || $value instanceof \DateTimeInterface) {
            return $value->format('d/m/Y');
        }

        if (is_array($value)) {
            // Si es array de strings simples, lo unes; si es array asociativo/objeto, lo pasas a JSON
            return implode(', ', array_map(function ($v) {
                return is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v;
            }, $value));
        }

        if (is_object($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        if (is_bool($value)) {
            return $value ? 'SI' : 'NO';
        }

        return $value; // string, int, float
    }

    private function sino($value): ?string
    {
        if (is_null($value)) {
            return null;
        }

        return $value ? 'SI' : 'NO';
    }

    private function feriaNombre($value): ?string
    {
        $nombres = [
            1 => 'PerÃº Produce Lima',
            2 => 'PerÃº Produce Lambayeque',
            3 => 'PerÃº Produce Ucayali',
            4 => 'PerÃº Produce Cusco',
        ];

        if (is_null($value) || $value === '') {
            return null;
        }

        return $nombres[$value] ?? (string) $value;
    }

    private function redesSocialesTexto($redes): ?string
    {
        if (empty($redes) || ! is_array($redes)) {
            return null;
        }

        $etiquetas = [
            'facebook' => 'Facebook',
            'instagram' => 'Instagram',
            'tiktok' => 'TikTok',
            'web' => 'PÃ¡gina web',
        ];

        $map = [];
        foreach ($redes as $r) {
            $r = is_array($r) ? $r : (array) $r;
            $name = strtolower(trim($r['name'] ?? ''));
            $link = trim($r['link'] ?? '');
            if ($name !== '' && $link !== '') {
                $map[$name] = $link;
            }
        }

        if (! $map) {
            return null;
        }

        $lineas = [];
        foreach (array_keys($etiquetas) as $key) {
            if (isset($map[$key])) {
                $lineas[] = $etiquetas[$key].': '.$map[$key];
                unset($map[$key]);
            }
        }
        foreach ($map as $name => $link) {
            $lineas[] = ucfirst($name).': '.$link;
        }

        return implode("\n", $lineas);
    }

    public function exportarInscritosParaCertificados(Request $request)
    {
        try {
            ini_set('memory_limit', '2G');
            set_time_limit(600);

            $user = Auth::user();

            // Solo rol 1 puede descargar (mismo criterio que exportInscritos)
            if ($user && $user->rol != 1) {
                return response()->json([
                    'status' => 403,
                    'message' => 'No tienes permisos para descargar este reporte.',
                ], 403);
            }

            $year = $request->input('year', 2026);

            $filterDates = null;
            if ($request->filled('rangeDate')) {
                [$from, $to] = $request->input('rangeDate');
                $current = Carbon::parse($from);
                $end = Carbon::parse($to);
                $filterDates = [];
                while ($current->lte($end)) {
                    $filterDates[] = $current->format('Y-m-d');
                    $current->addDay();
                }
            }

            // Actividades PP093: unidad y tipo_actividad_id fijos
            $actividades = ActividadPnte::with([
                'modalidad:id,name',
                'representante:id,name,lastname,middlename,dni',
            ])
                ->select([
                    'id', 'unidad', 'slug', 'fechas', 'tema',
                    'componente_id', 'modalidad_id', 'representante_id',
                    'tipo_actividad_id', 'region',
                ])
                ->where('unidad', 2)
                ->where('tipo_actividad_id', 6)
                ->when($year, fn ($q) => $q->where('fechas', 'LIKE', "%{$year}%"))
                ->when($filterDates, function ($q) use ($filterDates) {
                    $q->where(function ($query) use ($filterDates) {
                        foreach ($filterDates as $day) {
                            $query->orWhere('fechas', 'LIKE', "%{$day}%");
                        }
                    });
                })
                ->when($request->filled('city'), fn ($q) => $q->where('region', $request->input('city')))
                ->get();

            if ($actividades->isEmpty()) {
                return response()->json([
                    'status' => 404,
                    'message' => 'No se encontraron actividades con los filtros indicados.',
                ], 404);
            }

            $slugs = $actividades->pluck('slug')->toArray();
            $actividadesPorSlug = $actividades->keyBy('slug');

            // Banco de preguntas por actividad (en inscritosPP093PorSlug el banco
            // de salida tambiÃƒÂ©n es test_entrada: se mantiene ese criterio)
            $bancosPorSlug = PntTest::whereIn('slug', $slugs)->get()->keyBy('slug');

            $componentes = [
                1 => 'ACCESO AL FINANCIAMIENTO',
                2 => 'DESARROLLO PRODUCTIVO',
                3 => 'DIGITALIZACIÃƒâ€œN',
                4 => 'GESTIÃƒâ€œN EMPRESARIAL',
            ];

            $templatePath = storage_path('app/plantillas/pp093_listado_certificados.xlsx');

            if (! file_exists($templatePath)) {
                return response()->json([
                    'status' => 404,
                    'message' => 'Plantilla no encontrada',
                ], 404);
            }

            $spreadsheet = IOFactory::load($templatePath);
            $sheet = $spreadsheet->getActiveSheet();

            $row = 2;

            $calcPromedio = function ($respuestas, $banco) {
                $correctas = 0;
                $respondidas = 0;
                if (! empty($respuestas) && ! empty($banco)) {
                    foreach ($respuestas as $preguntaKey => $respuestaId) {
                        $numero = (int) str_replace('pregunta_', '', $preguntaKey);
                        $preguntaBD = $banco[$numero - 1] ?? null;
                        if (! $preguntaBD) {
                            continue;
                        }
                        $respondidas++;
                        if (($preguntaBD['correctaId'] ?? null) == $respuestaId) {
                            $correctas++;
                        }
                    }
                }

                return $respondidas > 0 ? round(($correctas / $respondidas) * 20, 2) : null;
            };

            EmpresarioActividad::with([
                'empresario.genero:id,name',
                'empresario.gradoAcademico:id,name',
                'empresario.sectorEconomico:id,name',
                'empresario.region:id,name',
                'empresario.provincia:id,name',
                'empresario.distrito:id,name',
            ])
                ->join('empresarios', 'empresarios.id', '=', 'empresario_actividad.empresario_id')
                ->select('empresario_actividad.*')
                ->whereIn('empresario_actividad.slug', $slugs)
                ->when($filterDates, fn ($q) => $q->whereIn('empresario_actividad.fecha_seleccionada', $filterDates))
                ->orderBy('empresarios.ruc')
                ->orderBy('empresario_actividad.id')
                ->chunk(1000, function ($items) use (
                    &$row, $sheet, $actividadesPorSlug, $bancosPorSlug, $componentes, $calcPromedio
                ) {
                    foreach ($items as $item) {
                        $banco = $bancosPorSlug->get($item->slug)?->test_entrada ?? [];

                        $promedioTE = $calcPromedio($item->test_entrada, $banco);
                        $promedioTS = $calcPromedio($item->test_salida, $banco);

                        // Solo filas con nota de salida >= 12
                        if ($promedioTS === null || $promedioTS < 12) {
                            continue;
                        }

                        $e = $item->empresario;
                        $act = $actividadesPorSlug->get($item->slug);

                        try {
                            $fechaSel = $item->fecha_seleccionada
                                ? Carbon::parse($item->fecha_seleccionada)->format('d/m/Y')
                                : '';
                        } catch (\Throwable $th) {
                            $fechaSel = '';
                        }

                        try {
                            $fechaNac = $e?->fecha_nacimiento
                                ? Carbon::parse($e->fecha_nacimiento)->format('d/m/Y')
                                : '';
                        } catch (\Throwable $th) {
                            $fechaNac = '';
                        }

                        try {
                            $mesAnio = $item->fecha_seleccionada
                                ? mb_strtoupper(Carbon::parse($item->fecha_seleccionada)->translatedFormat('F-Y'), 'UTF-8')
                                : '';
                        } catch (\Throwable $th) {
                            $mesAnio = '';
                        }

                        $nombreCompleto = $e
                            ? mb_strtoupper(trim(
                                ($e->nombres ?? '').' '.
                                ($e->apellido_paterno ?? '').' '.
                                ($e->apellido_materno ?? '')
                            ), 'UTF-8')
                            : '';

                        $representante = $act?->representante
                            ? mb_strtoupper(trim(
                                ($act->representante->name ?? '').' '.
                                ($act->representante->lastname ?? '').' '.
                                ($act->representante->middlename ?? '')
                            ), 'UTF-8')
                            : '';

                        $fila = [
                            $fechaSel,                                            // A
                            $e?->numero_dni ?? '',                               // B
                            $nombreCompleto,                                     // C
                            $e?->genero?->name ?? '',                            // D
                            $e?->correo_electronico ?? '',                       // E
                            $e?->celular ?? '',                                  // F
                            $e?->discapacidad ? 'SI' : 'NO',                     // G
                            $fechaNac,                                           // H
                            $e?->gradoAcademico?->name ?? '',                    // I
                            $e?->ruc ?? '',                                      // J
                            $e?->razon_social ?? '',                             // K
                            $e?->sectorEconomico?->name ?? '',                   // L
                            $e?->region?->name ?? '',                            // M
                            $e?->provincia?->name ?? '',                         // N
                            $e?->distrito?->name ?? '',                          // O
                            $act?->tema ?? '',                                   // P
                            $componentes[$act?->componente_id] ?? '',            // Q
                            $act?->modalidad?->name ?? '',                       // R
                            $representante,                                      // S
                            $act?->representante?->dni ?? '',                    // T
                            $item->horario_inicio ?? '',                         // U
                            'PP093 - Activ 1.1',                                 // V
                            '3 HORAS',                                           // W
                            $promedioTE ?? '',                                   // X
                            $promedioTS ?? '',                                   // Y
                            $mesAnio,                                            // Z
                        ];

                        foreach ($fila as $colIndex => $value) {
                            $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colIndex + 1);
                            $sheet->setCellValue("{$letter}{$row}", $value);
                        }

                        $row++;
                    }
                });

            return new StreamedResponse(function () use ($spreadsheet) {
                $writer = new Xlsx($spreadsheet);
                $writer->setPreCalculateFormulas(false);
                $writer->save('php://output');
            }, 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="pp093_listado_certificados_'.now()->format('Ymd_His').'.xlsx"',
                'Cache-Control' => 'max-age=0',
            ]);
        } catch (\Throwable $e) {
            \Log::error('Error exportarInscritosParaCertificados: '.$e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return response()->json([
                'message' => 'OcurriÃƒÂ³ un error al generar el reporte',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    // RATINGS PP093

    public function exportRatings(Request $request)
    {
        set_time_limit(0);
        ini_set('memory_limit', '1024M');

        // Preguntas por actividad (slug => [id_N => opciones[]]).
        // rating_N hace match con la pregunta id_N y el valor (1-5)
        // es la posiciÃƒÂ³n 1-based dentro de sus opciones.
        $preguntasPorSlug = [];
        \App\Models\PntTest::select('slug', 'test_salida', 'test_entrada')
            ->chunk(500, function ($tests) use (&$preguntasPorSlug) {
                foreach ($tests as $test) {
                    $preguntas = $test->test_salida ?: ($test->test_entrada ?: []);
                    $map = [];
                    foreach ((array) $preguntas as $p) {
                        $p = is_array($p) ? $p : (array) $p;
                        if (isset($p['id'])) {
                            $map[$p['id']] = [
                                'texto' => $p['texto'] ?? null,
                                'opciones' => $p['opciones'] ?? [],
                            ];
                        }
                    }
                    $preguntasPorSlug[$test->slug] = $map;
                }
            });

        $headers = [
            'TEMA', 'FECHA SELECCIONADA', 'RUC', 'RAZÃ“N SOCIAL', 'NOMBRE COMERCIAL',
            'REGIÃ“N', 'PROVINCIA', 'DISTRITO', 'TIPO DOCUMENTO',
            'NÃšMERO DNI', 'APELLIDO PATERNO', 'APELLIDO MATERNO', 'NOMBRES',
            'CELULAR', 'CORREO ELECTRÃ“NICO',
            'PREGUNTA 1', 'RESPUESTA 1',
            'PREGUNTA 2', 'RESPUESTA 2',
            'PREGUNTA 3', 'RESPUESTA 3',
            'PREGUNTA 4', 'RESPUESTA 4',
            'PREGUNTA 5', 'RESPUESTA 5',
        ];

        $filename = 'ratings-'.now()->format('Ymd-His').'.csv';

        return response()->stream(function () use ($headers, $preguntasPorSlug) {
            $out = fopen('php://output', 'w');
            // BOM para que Excel abra el UTF-8 correctamente
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $headers, ';');

            \App\Models\EmpresarioActividad::with([
                'empresario:id,ruc,razon_social,nombre_comercial,region_id,provincia_id,distrito_id,tipo_documento_id,numero_dni,apellido_paterno,apellido_materno,nombres,celular,correo_electronico',
                'empresario.region:id,name',
                'empresario.provincia:id,name',
                'empresario.distrito:id,name',
                'empresario.tipoDocumento:id,avr',
                'actividadPnte:slug,tema',
            ])
                // Agrupado por TEMA: mismo tema => filas contiguas.
                ->join('actividades_pnte as act', 'act.slug', '=', 'empresario_actividad.slug')
                ->whereNull('act.deleted_at')
                ->whereNotNull('empresario_actividad.ratings')
                ->orderBy('act.tema')
                ->orderBy('empresario_actividad.fecha_seleccionada')
                ->orderBy('empresario_actividad.slug')
                ->orderBy('empresario_actividad.id')
                ->select('empresario_actividad.*')
                ->chunk(2000, function ($items) use ($out, $preguntasPorSlug) {
                    foreach ($items as $item) {
                        $e = $item->empresario;
                        // Valida ambos formatos de claves: rating_N y rating_id_N
                        $ratings = $this->normalizarRatings($item->ratings);
                        $preguntas = $preguntasPorSlug[$item->slug] ?? [];

                        $row = [
                            $item->actividadPnte?->tema,
                            $item->fecha_seleccionada
                                ? \Carbon\Carbon::parse($item->fecha_seleccionada)->format('d/m/Y')
                                : null,
                            $e?->ruc,
                            $e?->razon_social,
                            $e?->nombre_comercial,
                            $e?->region?->name,
                            $e?->provincia?->name,
                            $e?->distrito?->name,
                            $e?->tipoDocumento?->avr,
                            $e?->numero_dni,
                            $e?->apellido_paterno,
                            $e?->apellido_materno,
                            $e?->nombres,
                            $e?->celular,
                            $e?->correo_electronico,
                        ];

                        for ($n = 1; $n <= 5; $n++) {
                            // La pregunta puede tener id = "id_N" (nuevo) o "N" / N (antiguo).
                            // Si no hay match por id, se usa la posiciÃ³n N-1 como fallback.
                            $pregunta = $preguntas["id_{$n}"]
                                ?? $preguntas[(string) $n]
                                ?? $preguntas[$n]
                                ?? array_values($preguntas)[$n - 1]
                                ?? [];
                            $row[] = $pregunta['texto'] ?? "Pregunta {$n}";
                            $row[] = $this->ratingLabel(
                                // $ratings ya viene normalizado a rating_N,
                                // pero se reintenta con rating_id_N por seguridad.
                                $ratings["rating_{$n}"] ?? $ratings["rating_id_{$n}"] ?? null,
                                $pregunta['opciones'] ?? []
                            );
                        }

                        fputcsv($out, $row, ';');
                    }
                    fflush($out);
                    if (ob_get_level() > 0) {
                        ob_flush();
                    }
                    flush();
                });

            fclose($out);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control' => 'max-age=0',
        ]);
    }

    private function normalizarRatings($ratings): array
    {
        // Soporta ambos formatos histÃ³ricos:
        //   {"rating_1":5,...} y {"rating_id_1":5,...}
        // AdemÃ¡s tolera JSON en string y claves "id_N" / "N" sueltas.
        if (is_string($ratings)) {
            $decoded = json_decode($ratings, true);
            $ratings = is_array($decoded) ? $decoded : [];
        }
        $ratings = (array) ($ratings ?? []);
        $out = [];
        for ($n = 1; $n <= 5; $n++) {
            $out["rating_{$n}"] = $ratings["rating_{$n}"]
                ?? $ratings["rating_id_{$n}"]
                ?? $ratings["id_{$n}"]
                ?? $ratings[(string) $n]
                ?? $ratings[$n]
                ?? null;
            // Clave espejo para que el lookup funcione con cualquiera de los dos prefijos.
            $out["rating_id_{$n}"] = $out["rating_{$n}"];
        }

        return $out;
    }

    private function ratingLabel($valor, $opciones): ?string
    {
        if (is_null($valor) || $valor === '') {
            return null;
        }
        $idx = ((int) $valor) - 1;
        $opciones = array_values((array) $opciones);
        if (! isset($opciones[$idx])) {
            return (string) $valor;
        }
        $op = $opciones[$idx];

        return is_array($op) ? ($op['label'] ?? (string) $valor) : (string) $op;
    }

    // SOLO PARA EL SED A PEDIDO DE LUCHITO EL COMUNICADOR

    public function exportInscritosSed(Request $request)
    {
        try {
            ini_set('memory_limit', '2G');
            set_time_limit(600);

            $user = Auth::user();

            // Ã¢Å“â€¦ Solo rol 1 puede descargar
            if ($user->rol != 1) {
                return response()->json([
                    'status' => 403,
                    'message' => 'No tienes permisos para descargar este reporte.',
                ], 403);
            }

            // Ã¢Å“â€¦ Helper para limpiar saltos de lÃƒÂ­nea y tabs
            $clean = fn ($value) => is_string($value)
                ? str_replace(["\r\n", "\r", "\n", "\t"], ' ', trim($value))
                : $value;

            $filterDates = null;

            if ($request->filled('rangeDate')) {
                [$from, $to] = $request->input('rangeDate');

                $current = Carbon::parse($from);
                $end = Carbon::parse($to);

                $filterDates = [];

                while ($current->lte($end)) {
                    $filterDates[] = $current->format('Y-m-d');
                    $current->addDay();
                }
            }

            $actividades = ActividadPnte::with([
                'tipoActividad:id,name',
                'nombreActividad:id,name',
                'regionRel:id,name',
                'provinciaRel:id,name',
                'distritoRel:id,name',
                'representante:id,name,lastname,middlename',
                'modalidad:id,name',
                'registradoPor:id,name,lastname,middlename',
            ])
                ->select([
                    'id',
                    'unidad',
                    'slug',
                    'fechas',
                    'cantidad_dias',
                    'tema',
                    'lugar',
                    'tipo_actividad_id',
                    'nombre_actividad_id',
                    'modalidad_id',
                    'region',
                    'provincia',
                    'distrito',
                    'representante_id',
                    'entidad_organizadora',
                    'entidad_aliada',
                    'requiere_pasaje',
                    'monto_gasto',
                    'mypes_beneficiadas',
                    'total_participantes',
                    'total_asesorias',
                    'total_formalizaciones',
                    'cancelado',
                    'reprogramado',
                    'registrado_por_id',
                    'created_at',
                ])
                ->addSelect([
                    'inscritos' => EmpresarioActividad::selectRaw('COUNT(*)')
                        ->whereColumn('empresario_actividad.slug', 'actividades_pnte.slug')
                        ->when($filterDates, fn ($q) => $q->whereIn('fecha_seleccionada', $filterDates)),
                ])

                // Ã¢Å“â€¦ FILTRO UNIDAD
                ->when(
                    $request->filled('unidad'),
                    fn ($q) => $q->where('unidad', $request->input('unidad'))
                )

                ->when($request->filled('name'), function ($q) use ($request) {
                    $q->where('tema', 'LIKE', '%'.$request->input('name').'%');
                })

                ->when(
                    $request->filled('year'),
                    fn ($q) => $q->where('fechas', 'LIKE', "%{$request->input('year')}%")
                )

                // Ã¢Å“â€¦ Reutilizamos $filterDates en vez de recalcular el rango
                ->when($filterDates, function ($q) use ($filterDates) {
                    $q->where(function ($query) use ($filterDates) {
                        foreach ($filterDates as $day) {
                            $query->orWhere('fechas', 'LIKE', "%{$day}%");
                        }
                    });
                })

                ->when(
                    $request->filled('city'),
                    fn ($q) => $q->where('region', $request->input('city'))
                )

                ->when(
                    $request->filled('tipo_actividad_id'),
                    fn ($q) => $q->where(
                        'tipo_actividad_id',
                        $request->input('tipo_actividad_id')
                    )
                )

                ->when(
                    $request->filled('asesor'),
                    fn ($q) => $q->where(
                        'representante_id',
                        $request->input('asesor')
                    )
                )

                // Ã¢Å“â€¦ FILTRO: aprobar Ã¢â€ â€™ activo (0 = No aprobados, 1 = Aprobados)
                ->when(
                    $request->has('aprobar') && $request->input('aprobar') !== null && $request->input('aprobar') !== '',
                    fn ($q) => $q->where('activo', (int) $request->input('aprobar'))
                )

                ->get()

                ->sortByDesc(function ($a) {

                    $fechas = is_array($a->fechas)
                        ? $a->fechas
                        : json_decode($a->fechas, true);

                    return collect($fechas)->max();
                })

                ->values();

            $slugs = $actividades->pluck('slug')->toArray();

            $inscritosPorSlug = EmpresarioActividad::with([
                'empresario:id,ruc,razon_social,nombre_comercial,apellido_paterno,apellido_materno,nombres,numero_dni,celular,correo_electronico,genero_id,discapacidad,sector_economico_id,rubro_id,actividad_comercial_id,actividad_comercial_nombre,region_id,provincia_id,distrito_id,pais_id,tipo_documento_id,academicdegree_id,cargo_empresa_id,direccion,fecha_nacimiento,edad,venta_anual,medio_entero',
                'empresario.genero:id,name',
                'empresario.tipoDocumento:id,name',
                'empresario.pais:id,name',
                'empresario.region:id,name',
                'empresario.provincia:id,name',
                'empresario.distrito:id,name',
                'empresario.sectorEconomico:id,name',
                'empresario.rubro:id,name',
                'empresario.gradoAcademico:id,name',
                'empresario.cargoEmpresa:id,name',
                'empresario.actividadComercial:id,name',
            ])
                ->whereIn('slug', $slugs)

                // Ã¢Å“â€¦ Si hay filtro de rango de fechas, solo traemos los inscritos
                //    cuya fecha_seleccionada caiga dentro del rango solicitado
                ->when($filterDates, fn ($q) => $q->whereIn('fecha_seleccionada', $filterDates))
                ->orderBy('slug')
                ->orderBy('id')
                ->get()
                ->groupBy('slug');

            // Ã¢Å“â€¦ CSV en memoria con BOM UTF-8
            $handle = fopen('php://temp', 'r+');

            fprintf($handle, chr(0xEF).chr(0xBB).chr(0xBF));

            $headers = [
                'Nro.',
                'UNIDAD',
                'MES',
                'FECHA DE INICIO',
                'FECHA DE FIN',
                'CANTIDAD DE DIAS DE LA ACTIVIDAD',
                'TIPO DE ACTIVIDAD',
                'NOMBRE DE ACTIVIDAD',
                'TEMA',
                'REGION DE LA ACTIVIDAD',
                'PROVINCIA DE LA ACTIVIDAD',
                'DISTRITO DE LA ACTIVIDAD',
                'LUGAR DE LA ACTIVIDAD',
                'NOMBRE DE ENTIDAD ORGANIZADORA',
                'NOMBRE DE ENTIDAD O INSTITUCIÓN ALIADA / PARTICIPANTE',
                'REPRESENTANTE DE PRODUCE QUE PARTICIPA (APELLIDOS Y NOMBRES)',
                'MYPE Y/O EMPRENDEDORES BENEFICIADOS ESPERADOS',
                'MODALIDAD   (VIRTUAL / PRESENCIAL)',
                'TOTAL DE INSCRITOS',
                'ESTADO',
                'FECHA CREADA LA ACTIVIDAD',
                'REGISTRADO POR',
                'TIPO DE DOCUMENTO',
                'NRO. DE DOCUMENTO',
                'PAIS DE PROCEDENCIA',
                'APELLIDOS',
                'NOMBRES',
                'GENERO',
                'DISCAPACIDAD SI / NO',
                'NIVEL EDUCATIVO',
                'CARGO EN LA EMPRESA',
                'RUC',
                'REGIÓN_MYPE',
                'PROVINCIA_MYPE',
                'DISTRITO_MYPE',
                'SECTOR (COMERCIO, SERVICIOS O INDUSTRIA)',
                'RUBRO',
                'CELULAR',
                'CORREO',
                'ASISTIÓ',
            ];

            $sedQuestionsByKey = SedQuestion::with('propagandaMedia:id,name')
                ->whereIn('slug', $slugs)
                ->get()
                ->keyBy(fn ($item) => $item->slug.'|'.$item->documentnumber);

            $sedAnswersByKey = sedQuestionAnswer::whereIn('slug_sed', $slugs)
                ->get()
                ->groupBy(fn ($item) => $item->slug_sed.'|'.$item->dni)
                ->map(fn ($answers) => $answers->keyBy('question'));

            $sedQuestionCatalog = Question::with(['options' => fn ($q) => $q->orderBy('position')])
                ->orderBy('position')
                ->get()
                ->keyBy('model');
            $sedQuestionCatalog->put('question_0', new Question([
                'tableName' => 'sed', 'label' => 'Número de trabajadores', 'type' => 'text',
                'model' => 'question_0', 'position' => 999999999,
            ]));

            $resolveSedQuestion = function ($identifier) use ($sedQuestionCatalog) {
                $normalized = preg_replace('/^questions_/', 'question_', $identifier);
                $question = $sedQuestionCatalog->get($normalized);

                return $question ?: $sedQuestionCatalog->first(
                    fn ($item) => trim((string) $item->label) === trim((string) $identifier)
                );
            };

            $dynamicSedColumns = sedQuestionAnswer::whereIn('slug_sed', $slugs)
                ->distinct()
                ->pluck('question')
                ->sortBy(function ($identifier) use ($resolveSedQuestion) {
                    $question = $resolveSedQuestion($identifier);

                    return sprintf('%d-%06d', $question?->tableName === 'seg' ? 1 : 0, (int) ($question?->position ?? 9999));
                })
                ->values();

            $question0Options = [
                '1-5' => '1-5', '6-10' => '6-10', '11-20' => '11-20',
                '+ de 20' => 'Más de 20', 'más de 20' => 'Más de 20', 'mas de 20' => 'Más de 20',
            ];

            $pntTestsBySlug = PntTest::whereIn('slug', $slugs)->get()->keyBy('slug');
            $testOutputColumns = [];
            $testRatingColumns = [];
            foreach ($actividades as $actividadTest) {
                $pntTest = $pntTestsBySlug->get($actividadTest->slug);
                foreach (($pntTest?->test_entrada ?? []) as $questionIndex => $pregunta) {
                    $key = $actividadTest->slug.'|salida|'.$questionIndex;
                    $testOutputColumns[$key] = '[SALIDA] '.($actividadTest->tema ?? $actividadTest->slug).' - '.($pregunta['texto'] ?? 'Pregunta '.($questionIndex + 1));
                }
                foreach (($pntTest?->test_salida ?? []) as $questionIndex => $pregunta) {
                    $key = $actividadTest->slug.'|rating|'.$questionIndex;
                    $testRatingColumns[$key] = '[CALIFICACIÓN] '.($actividadTest->tema ?? $actividadTest->slug).' - '.($pregunta['texto'] ?? 'Pregunta '.($questionIndex + 1));
                }
            }

            $headers = array_merge(
                $headers,
                [
                    'ACTIVIDAD COMERCIAL',
                    'DIRECCIÓN',
                    'FECHA DE NACIMIENTO',
                    'EDAD',
                    'VENTA ANUAL',
                    'MEDIO POR EL QUE SE ENTERÓ',
                    'FECHA SELECCIONADA',
                    'SED - PREGUNTA 1',
                    'SED - PREGUNTA 2',
                    'SED - PREGUNTA 3',
                    'SED - PREGUNTA 4',
                    'SED - PREGUNTA 5',
                ],
                $dynamicSedColumns->map(function ($identifier) use ($resolveSedQuestion) {
                    $question = $resolveSedQuestion($identifier);
                    $prefix = $question?->tableName === 'seg' ? 'SEGUIMIENTO' : 'SATISFACCIÓN';

                    return $prefix.' - '.($question?->label ?? $identifier);
                })->all(),
                array_values($testOutputColumns),
                array_values($testRatingColumns)
            );

            fputcsv($handle, $headers, ',');

            $globalIndex = 1;

            $today = Carbon::today();

            foreach ($actividades as $actividad) {

                $fechas = is_array($actividad->fechas)
                    ? $actividad->fechas
                    : json_decode($actividad->fechas, true);

                $fechasFiltradas = $filterDates
                    ? array_values(array_intersect($fechas, $filterDates))
                    : $fechas;

                // Por seguridad, si por algÃƒÂºn motivo la intersecciÃƒÂ³n quedara vacÃƒÂ­a
                // (no deberÃƒÂ­a pasar, ya que el WHERE ya garantiza al menos 1 coincidencia)
                if (empty($fechasFiltradas)) {
                    $fechasFiltradas = $fechas;
                }

                $fechaMin = collect($fechas)->min();
                $fechaMax = collect($fechas)->max();

                // Ã¢â€â‚¬Ã¢â€â‚¬ ESTADO Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
                if ($actividad->inscritos > 0) {

                    $estado = '4. FINALIZADOS';
                } elseif (Carbon::parse($fechaMax)->lt($today)) {

                    $estado = '3. PENDIENTE DE RESULTADOS';
                } elseif (Carbon::parse($actividad->created_at)->isToday()) {

                    $estado = '1. PROGRAMACION DIARIA';
                } else {

                    $estado = '2. PROGRAMACION CONSOLIDADA';
                }

                $estadoActividad = $actividad->cancelado
                    ? 'CANCELADO'
                    : ($actividad->reprogramado ? 'REPROGRAMADO' : 'EN CURSO');

                $representante = $actividad->representante
                    ? strtoupper(
                        $actividad->representante->lastname.' '.
                            $actividad->representante->middlename.', '.
                            $actividad->representante->name
                    )
                    : null;

                $registradoPor = $actividad->registradoPor
                    ? strtoupper(
                        $actividad->registradoPor->name.' '.
                            $actividad->registradoPor->lastname.' '.
                            $actividad->registradoPor->middlename
                    )
                    : null;

                // Ã¢Å“â€¦ TEXTO UNIDAD
                $unidadTexto = match ((int) $actividad->unidad) {
                    1 => 'UGO',
                    2 => 'UGSE',
                    3 => 'UGSE',
                    default => 'SIN UNIDAD',
                };

                // Ã¢â€â‚¬Ã¢â€â‚¬ COLUMNAS FIJAS DE LA ACTIVIDAD Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
                $colsActividad = [
                    $globalIndex,
                    $unidadTexto,
                    $clean(strtoupper(Carbon::parse($fechaMin)->translatedFormat('F'))),
                    Carbon::parse($fechaMin)->format('d/m/Y'),
                    Carbon::parse($fechaMax)->format('d/m/Y'),
                    count($fechasFiltradas),
                    $clean($actividad->tipoActividad->name ?? '-'),
                    $clean($actividad->nombreActividad->name ?? '-'),
                    $clean(strtoupper($actividad->tema ?? '-')),
                    $clean($actividad->regionRel->name ?? null),
                    $clean($actividad->provinciaRel->name ?? null),
                    $clean($actividad->distritoRel->name ?? null),
                    $clean($actividad->lugar ?? null),
                    $clean(strtoupper($actividad->entidad_organizadora ?? '-')),
                    $clean(strtoupper($actividad->entidad_aliada ?? '-')),
                    $clean($representante),
                    $actividad->mypes_beneficiadas ?? 0,
                    $clean($actividad->modalidad->name ?? null),
                    $actividad->inscritos ?? 0,
                    $clean($estado),
                    Carbon::parse($actividad->created_at)->format('d/m/Y'),
                    $clean($registradoPor),
                ];

                $inscritos = $inscritosPorSlug->get(
                    $actividad->slug,
                    collect()
                );

                if ($inscritos->isEmpty()) {

                    fputcsv(
                        $handle,
                        array_merge($colsActividad, array_fill(0, count($headers) - count($colsActividad), null)),
                        ','
                    );
                } else {

                    foreach ($inscritos as $registro) {

                        $emp = $registro->empresario;

                        $apellidos = $emp
                            ? strtoupper(
                                trim(
                                    $emp->apellido_paterno.' '.
                                        $emp->apellido_materno
                                )
                            )
                            : null;

                        $colsParticipante = [
                            $clean($emp?->tipoDocumento?->name ?? null),
                            $clean($registro->numero_dni ?? null),
                            $clean($emp?->pais?->name ?? null),
                            $clean($apellidos),
                            $clean(strtoupper($emp?->nombres ?? '')),
                            $clean(strtoupper($emp?->genero?->name ?? '')),
                            $emp?->discapacidad ? 'SI' : 'NO',
                            $clean($emp?->gradoAcademico?->name ?? null),
                            $clean($emp?->cargoEmpresa?->name ?? null),
                            $clean($emp?->ruc ?? null),
                            $clean($emp?->region?->name ?? null),
                            $clean($emp?->provincia?->name ?? null),
                            $clean($emp?->distrito?->name ?? null),
                            $clean($emp?->sectorEconomico?->name ?? null),
                            $clean($emp?->rubro?->name ?? null),
                            $clean($emp?->celular ?? null),
                            $clean($emp?->correo_electronico ?? null),
                            ! empty($registro->fecha_asistencia) ? 'SI' : 'NO',
                        ];

                        $actividadComercial = $emp?->actividadComercial?->name ?: $emp?->actividad_comercial_nombre;
                        $ventaAnual = match ((int) ($emp?->venta_anual ?? 0)) {
                            1 => 'S/ 54,601.00 hasta S/ 100,000.00',
                            2 => 'S/ 100,001.00 hasta S/ 300,000.00',
                            3 => 'S/ 300,001.00 hasta S/ 645,000.00',
                            4 => 'Más de S/ 645,000.00',
                            default => '',
                        };
                        $medioEntero = match ((int) ($emp?->medio_entero ?? 0)) {
                            1 => 'SMS - mensajes al celular',
                            2 => 'Mailing - correo publicitario de convocatoria',
                            3 => 'Redes sociales - Facebook, Instagram, Telegram, TikTok, otros',
                            default => '',
                        };
                        $colsAdicionales = [
                            $clean(mb_strtoupper($actividadComercial ?? '', 'UTF-8')),
                            $clean(mb_strtoupper($emp?->direccion ?? '', 'UTF-8')),
                            $emp?->fecha_nacimiento ? Carbon::parse($emp->fecha_nacimiento)->format('d/m/Y') : '',
                            $emp?->edad ?? '',
                            $clean(mb_strtoupper($ventaAnual, 'UTF-8')),
                            $clean(mb_strtoupper($medioEntero, 'UTF-8')),
                            $registro->fecha_seleccionada
                                ? Carbon::parse($registro->fecha_seleccionada)->format('d/m/Y')
                                : '',
                        ];

                        $sedQuestion = $sedQuestionsByKey->get($actividad->slug.'|'.$emp?->numero_dni);
                        foreach (['question_1', 'question_2', 'question_3', 'question_4', 'question_5'] as $field) {
                            $value = $sedQuestion?->{$field};
                            $colsAdicionales[] = $clean(is_string($value) ? mb_strtoupper($value, 'UTF-8') : $value);
                        }

                        $answersIndexed = $sedAnswersByKey->get($actividad->slug.'|'.$emp?->numero_dni, collect());
                        foreach ($dynamicSedColumns as $identifier) {
                            $answer = $answersIndexed->get($identifier);
                            $rawValue = $answer?->answer;
                            $question = $resolveSedQuestion($identifier);

                            if ($rawValue === null || $rawValue === '') {
                                $answerValue = '';
                            } elseif (preg_replace('/^questions_/', 'question_', $identifier) === 'question_0') {
                                $answerValue = $question0Options[Str::lower(trim((string) $rawValue))] ?? $rawValue;
                            } elseif ($question && in_array($question->type, ['radio', 'checkbox-multiple', 'select'], true)) {
                                $decoded = json_decode($rawValue, true);
                                $selected = json_last_error() === JSON_ERROR_NONE && is_array($decoded)
                                    ? array_map('strval', $decoded)
                                    : [(string) $rawValue];
                                $options = $question->options->mapWithKeys(
                                    fn ($option) => [(string) $option->value => $option->label]
                                );
                                $answerValue = implode("\n", array_map(
                                    fn ($selectedValue) => '- '.($options->get($selectedValue) ?? $selectedValue),
                                    $selected
                                ));
                            } else {
                                $answerValue = $rawValue;
                            }

                            $colsAdicionales[] = $clean($answerValue);
                        }

                        $pntTest = $pntTestsBySlug->get($actividad->slug);
                        $testOutputValues = array_fill_keys(array_keys($testOutputColumns), '');
                        $testRatingValues = array_fill_keys(array_keys($testRatingColumns), '');
                        $testSalidaValues = $registro->test_salida ?? [];
                        foreach (($pntTest?->test_entrada ?? []) as $questionIndex => $pregunta) {
                            $key = $actividad->slug.'|salida|'.$questionIndex;
                            $responseId = $testSalidaValues['pregunta_'.($questionIndex + 1)] ?? null;
                            $responseText = $responseId;
                            foreach (($pregunta['opciones'] ?? []) as $option) {
                                if (($option['id'] ?? null) == $responseId) {
                                    $responseText = $option['texto'] ?? $option['label'] ?? $responseId;
                                    break;
                                }
                            }
                            $testOutputValues[$key] = $responseText;
                        }

                        $ratings = $registro->ratings ?? [];
                        foreach (($pntTest?->test_salida ?? []) as $questionIndex => $pregunta) {
                            $key = $actividad->slug.'|rating|'.$questionIndex;
                            $rating = $ratings['rating_'.($questionIndex + 1)] ?? null;
                            $testRatingValues[$key] = $rating !== null
                                ? ($pregunta['opciones'][$rating - 1]['label'] ?? $pregunta['opciones'][$rating - 1]['texto'] ?? $rating)
                                : '';
                        }

                        $colsAdicionales = array_merge(
                            $colsAdicionales,
                            array_values(array_replace(array_fill_keys(array_keys($testOutputColumns), ''), $testOutputValues)),
                            array_values(array_replace(array_fill_keys(array_keys($testRatingColumns), ''), $testRatingValues))
                        );

                        fputcsv(
                            $handle,
                            array_merge($colsActividad, $colsParticipante, $colsAdicionales),
                            ','
                        );
                    }
                }

                $globalIndex++;
            }

            rewind($handle);

            $csvContent = stream_get_contents($handle);

            fclose($handle);

            $filename = 'inscritos_ugo_'.now()->format('Ymd_His').'.csv';

            return response($csvContent, 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                'Content-Length' => strlen($csvContent),
            ]);
        } catch (\Exception $e) {

            return response()->json([
                'message' => 'Error al generar el reporte.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    // COMPRAS MYPERU

    public function exportInscritosPorSlugCompras(Request $request, $slug)
    {
        set_time_limit(0);
        ini_set('memory_limit', '1024M');

        // EVENTO

        $actividad = ActividadPnte::with([
            'tipoActividad:id,name',
            'nombreActividad:id,name',
            'regionRel:id,name',
            'provinciaRel:id,name',
            'distritoRel:id,name',
            'representante:id,name,lastname,middlename',
        ])
            ->where('slug', $slug)
            ->first();

        if (! $actividad) {
            return response()->json([
                'status' => 404,
                'message' => 'Actividad no encontrada',
            ], 404);
        }

        // QUERY INSCRITOS

        $query = EmpresarioActividad::with([
            'empresario' => function ($q) {
                $q->select([
                    'id',
                    'ruc',
                    'razon_social',
                    'nombre_comercial',
                    'sector_economico_id',
                    'rubro_id',
                    'actividad_comercial_id',
                    'actividad_comercial_nombre',
                    'region_id',
                    'provincia_id',
                    'distrito_id',
                    'direccion',
                    'pais_id',
                    'tipo_documento_id',
                    'numero_dni',
                    'apellido_paterno',
                    'apellido_materno',
                    'nombres',
                    'genero_id',
                    'discapacidad',
                    'celular',
                    'correo_electronico',

                    // NUEVOS
                    'coop_ruc',
                    'coop_razon_social',
                    'coop_rol',
                    'fecha_nacimiento',
                ]);
            },

            'empresario.tipoDocumento:id,avr',
            'empresario.pais:id,name',
            'empresario.genero:id,avr',
            'empresario.region:id,name',
            'empresario.provincia:id,name',
            'empresario.distrito:id,name',

            // Ã°Å¸â€Â¥ ESTOS FALTABAN
            'empresario.sectorEconomico:id,name',
            'empresario.rubro:id,name',
            'empresario.actividadComercial:id,name',

        ])
            ->where('slug', $slug)

            // Filtrar por la fecha seleccionada del registro.
            ->when($request->filled('dateEvent'), function ($q) use ($request) {
                $q->whereDate('fecha_seleccionada', $request->input('dateEvent'));
            })

            ->orderByDesc('created_at');

        // TEMPLATE

        $templatePath = storage_path('app/plantillas/plantilla_compras_download.xlsx');

        if (! file_exists($templatePath)) {
            return response()->json([
                'status' => 404,
                'message' => 'Plantilla no encontrada',
            ], 404);
        }

        $spreadsheet = IOFactory::load($templatePath);
        $sheet = $spreadsheet->getActiveSheet();

        // START

        $row = 2;
        $index = 1;

        $roles = [
            'dir' => 'DIRIGENTE',
            'soc' => 'SOCIO',
            'mie' => 'MIEMBRO',
        ];

        $query->chunk(1000, function ($items) use (
            &$row,
            &$index,
            $sheet,
            $actividad,
            $slug
        ) {
            $pntTest = PntTest::where('slug', $slug)->first();
            $preguntasTestSalida = $pntTest?->test_entrada ?? [];
            $preguntasRatings = $pntTest?->test_salida ?? [];
            $headerStyleSource = 'AK1';
            $sheet->setCellValue('AH1', 'FECHA DE NACIMIENTO');
            $headerColumnIndex = Coordinate::columnIndexFromString('AI');

            foreach (['FECHA SELECCIONADA', 'FECHA QUE REALIZO TEST DE SALIDA'] as $fechaHeader) {
                $headerColumn = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($headerColumnIndex);
                $sheet->setCellValue("{$headerColumn}1", $fechaHeader);
                $sheet->duplicateStyle($sheet->getStyle($headerStyleSource), "{$headerColumn}1");
                $headerColumnIndex++;
            }

            foreach ($preguntasTestSalida as $indexPregunta => $pregunta) {
                $headerColumn = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($headerColumnIndex);
                $texto = $pregunta['texto'] ?? 'Pregunta '.($indexPregunta + 1);
                $sheet->setCellValue("{$headerColumn}1", '[SALIDA] '.mb_strtoupper($texto, 'UTF-8'));
                $sheet->duplicateStyle($sheet->getStyle($headerStyleSource), "{$headerColumn}1");
                $headerColumnIndex++;
            }

            $notaColumnIndex = null;
            if (count($preguntasTestSalida) > 0) {
                $notaColumnIndex = $headerColumnIndex;
                $notaHeaderColumn = Coordinate::stringFromColumnIndex($notaColumnIndex);
                $sheet->setCellValue("{$notaHeaderColumn}1", 'NOTA (SOBRE 20)');
                $sheet->duplicateStyle($sheet->getStyle($headerStyleSource), "{$notaHeaderColumn}1");
                $headerColumnIndex++;
            }

            $ratingStartColumnIndex = $headerColumnIndex;

            foreach ($preguntasRatings as $indexPregunta => $pregunta) {
                $headerColumn = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($headerColumnIndex);
                $texto = $pregunta['texto'] ?? 'Rating '.($indexPregunta + 1);
                $sheet->setCellValue("{$headerColumn}1", mb_strtoupper($texto, 'UTF-8'));
                $sheet->duplicateStyle($sheet->getStyle($headerStyleSource), "{$headerColumn}1");
                $headerColumnIndex++;
            }

            $calificacionColumn = Coordinate::stringFromColumnIndex($headerColumnIndex);
            $sheet->setCellValue("{$calificacionColumn}1", 'ÍNDICE DE SATISFACCIÓN DE LA CAPACITACIÓN');
            $sheet->duplicateStyle($sheet->getStyle($headerStyleSource), "{$calificacionColumn}1");
            $headerColumnIndex++;

            if ($headerColumnIndex > Coordinate::columnIndexFromString('AH')) {
                $lastHeaderColumn = Coordinate::stringFromColumnIndex($headerColumnIndex - 1);
                $sheet->getStyle("AI1:{$lastHeaderColumn}1")->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()->setARGB('FF245216');
                $sheet->getStyle("AI1:{$lastHeaderColumn}1")->getFont()
                    ->getColor()->setARGB('FFFFFFFF');

                if (count($preguntasRatings) > 0) {
                    $ratingStartColumn = Coordinate::stringFromColumnIndex($ratingStartColumnIndex);
                    $sheet->getStyle("{$ratingStartColumn}1:{$lastHeaderColumn}1")->getFill()
                        ->setFillType(Fill::FILL_SOLID)
                        ->getStartColor()->setARGB('FF7030A0');
                    $sheet->getStyle("{$ratingStartColumn}1:{$lastHeaderColumn}1")->getFont()
                        ->getColor()->setARGB('FFFFFFFF');
                }
            }

            foreach ($items as $item) {

                $e = $item->empresario;

                $col = 'D';

                // NRO
                $sheet->setCellValue("{$col}{$row}", $index++);
                $col++;

                // FECHAS
                $sheet->setCellValue(
                    "{$col}{$row}",
                    collect($actividad->fechas ?? [])
                        ->map(fn ($f) => Carbon::parse($f)->format('d/m/Y'))
                        ->implode(' - ')
                );
                $col++;

                // TIPO ACTIVIDAD
                $sheet->setCellValue("{$col}{$row}", $actividad->tipoActividad?->name);
                $col++;

                // NOMBRE ACTIVIDAD
                $sheet->setCellValue("{$col}{$row}", $actividad->nombreActividad?->name);
                $col++;

                // TEMA
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($actividad->tema ?? '', 'UTF-8'));
                $col++;

                // REGION
                $sheet->setCellValue("{$col}{$row}", $actividad->regionRel?->name);
                $col++;

                // PROVINCIA
                $sheet->setCellValue("{$col}{$row}", $actividad->provinciaRel?->name);
                $col++;

                // DISTRITO
                $sheet->setCellValue("{$col}{$row}", $actividad->distritoRel?->name);
                $col++;

                // LUGAR
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($actividad->lugar ?? '', 'UTF-8'));
                $col++;

                // REPRESENTANTE
                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper(trim(($actividad->representante?->name ?? '').' '.($actividad->representante?->lastname ?? '').' '.($actividad->representante?->middlename ?? '')), 'UTF-8')
                );
                $col++;

                // // COOP RUC (AC)
                // $sheet->setCellValue("{$col}{$row}", $e->coop_ruc);
                // $col++;

                // // COOP RAZON SOCIAL (AD)
                // $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->coop_razon_social ?? '', 'UTF-8'));
                // $col++;

                // // COOP ROL (AE)
                // $sheet->setCellValue("{$col}{$row}", $roles[$e->coop_rol] ?? '');
                // $col++;

                // RUC
                $sheet->setCellValue("{$col}{$row}", $e->ruc);
                $col++;

                // RAZÃƒâ€œN SOCIAL
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->razon_social ?? '', 'UTF-8'));
                $col++;

                // NOMBRE COMERCIAL
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->nombre_comercial ?? '', 'UTF-8'));
                $col++;

                // SECTOR ECONÃƒâ€œMICO
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->sectorEconomico?->name ?? '', 'UTF-8'));
                $col++;

                // RUBRO
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->rubro?->name ?? '', 'UTF-8'));
                $col++;

                // ACTIVIDAD COMERCIAL
                $sheet->setCellValue(
                    "{$col}{$row}",
                    mb_strtoupper($e->actividadComercial?->name ?? $e->actividad_comercial_nombre ?? '', 'UTF-8')
                );
                $col++;

                // REGION (empresario)
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->region?->name ?? '', 'UTF-8'));
                $col++;

                // PROVINCIA (empresario)
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->provincia?->name ?? '', 'UTF-8'));
                $col++;

                // DISTRITO (empresario)
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->distrito?->name ?? '', 'UTF-8'));
                $col++;

                // DIRECCIÃƒâ€œN
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->direccion ?? '', 'UTF-8'));
                $col++;

                // TIPO DOCUMENTO
                $sheet->setCellValue("{$col}{$row}", $e->tipoDocumento?->avr);
                $col++;

                // NRO DOCUMENTO
                $sheet->setCellValue("{$col}{$row}", $e->numero_dni);
                $col++;

                // APELLIDO PATERNO
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper(trim($e->apellido_paterno ?? ''), 'UTF-8'));
                $col++;

                // APELLIDO MATERNO
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper(trim($e->apellido_materno ?? ''), 'UTF-8'));
                $col++;

                // NOMBRES
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->nombres ?? '', 'UTF-8'));
                $col++;

                // GÃƒâ€°NERO
                $sheet->setCellValue("{$col}{$row}", $e->genero?->avr);
                $col++;

                // DISCAPACIDAD
                $sheet->setCellValue("{$col}{$row}", $e->discapacidad ? 'SI' : 'NO');
                $col++;

                // CELULAR
                $sheet->setCellValue("{$col}{$row}", $e->celular);
                $col++;

                // CORREO
                $sheet->setCellValue("{$col}{$row}", $e->correo_electronico);
                $col++;

                // PAIS
                $sheet->setCellValue("{$col}{$row}", mb_strtoupper($e->pais?->name ?? '', 'UTF-8'));
                $col++;

                // FECHA DE NACIMIENTO
                $sheet->setCellValue(
                    "{$col}{$row}",
                    $e->fecha_nacimiento ? Carbon::parse($e->fecha_nacimiento)->format('d/m/Y') : ''
                );
                $col++;

                // FECHA SELECCIONADA Y FECHA DEL TEST DE SALIDA
                foreach ([
                    $item->fecha_seleccionada ? Carbon::parse($item->fecha_seleccionada)->format('d/m/Y') : '',
                    $item->fecha_ts ? $item->fecha_ts->format('d/m/Y H:i') : '',
                ] as $fechaValor) {
                    $sheet->setCellValue(
                        "{$col}{$row}",
                        $fechaValor
                    );
                    $sheet->getStyle("{$col}{$row}")->getBorders()->getAllBorders()
                        ->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB('FF000000');
                    $col++;
                }

                // TEST DE SALIDA
                $respuestasTestSalida = [];
                $respuestasCorrectas = 0;
                foreach (($item->test_salida ?? []) as $preguntaKey => $respuestaId) {
                    $numero = (int) str_replace('pregunta_', '', $preguntaKey);
                    $pregunta = $preguntasTestSalida[$numero - 1] ?? null;

                    if (! $pregunta) {
                        continue;
                    }

                    foreach (($pregunta['opciones'] ?? []) as $opcion) {
                        if (($opcion['id'] ?? null) == $respuestaId) {
                            $respuestasTestSalida[$numero - 1] = $opcion['texto'] ?? $opcion['label'] ?? $respuestaId;
                            if (($pregunta['correctaId'] ?? null) == $respuestaId) {
                                $respuestasCorrectas++;
                            }
                            break;
                        }
                    }

                    $respuestasTestSalida[$numero - 1] ??= $respuestaId;
                }

                foreach ($preguntasTestSalida as $indexPregunta => $pregunta) {
                    $sheet->setCellValue(
                        "{$col}{$row}",
                        mb_strtoupper((string) ($respuestasTestSalida[$indexPregunta] ?? ''), 'UTF-8')
                    );
                    $sheet->getStyle("{$col}{$row}")->getBorders()->getAllBorders()
                        ->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB('FF000000');
                    $col++;
                }

                if ($notaColumnIndex !== null) {
                    $nota = round(($respuestasCorrectas / count($preguntasTestSalida)) * 20, 2);
                    $sheet->setCellValue("{$col}{$row}", $nota);
                    $sheet->getStyle("{$col}{$row}")->getFill()
                        ->setFillType(Fill::FILL_SOLID)
                        ->getStartColor()->setARGB('FFD9EAD3');
                    $sheet->getStyle("{$col}{$row}")->getBorders()->getAllBorders()
                        ->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB('FF000000');
                    $col++;
                }

                // RATINGS
                $ratings = $item->ratings ?? [];
                $valoresRatings = [];
                foreach ($preguntasRatings as $indexPregunta => $pregunta) {
                    $valor = $ratings['rating_'.($indexPregunta + 1)] ?? null;
                    $respuestaRating = null;

                    if (is_numeric($valor) && $valor >= 1 && $valor <= 5) {
                        $valoresRatings[] = (float) $valor;
                    }

                    if ($valor !== null && isset($pregunta['opciones'][$valor - 1])) {
                        $respuestaRating = $pregunta['opciones'][$valor - 1]['label']
                            ?? $pregunta['opciones'][$valor - 1]['texto']
                            ?? null;
                    }

                    $sheet->setCellValue(
                        "{$col}{$row}",
                        mb_strtoupper((string) ($respuestaRating ?? $valor ?? ''), 'UTF-8')
                    );
                    $sheet->getStyle("{$col}{$row}")->getFill()
                        ->setFillType(Fill::FILL_SOLID)
                        ->getStartColor()->setARGB('FFE4DFEC');
                    $sheet->getStyle("{$col}{$row}")->getBorders()->getAllBorders()
                        ->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB('FF000000');
                    $col++;
                }

                $calificacion = count($valoresRatings) > 0
                    ? round(array_sum($valoresRatings) / count($valoresRatings), 2)
                    : null;
                $sheet->setCellValue("{$calificacionColumn}{$row}", $calificacion);
                $sheet->getStyle("{$calificacionColumn}{$row}")->getNumberFormat()->setFormatCode('0.00');
                $sheet->getStyle("{$calificacionColumn}{$row}")->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()->setARGB('FFE4DFEC');
                $sheet->getStyle("{$calificacionColumn}{$row}")->getBorders()->getAllBorders()
                    ->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB('FF000000');

                $row++;
            }
        });

        // DOWNLOAD

        return new StreamedResponse(function () use ($spreadsheet) {

            $writer = new Xlsx($spreadsheet);

            // Ã°Å¸â€Â¥ mejora rendimiento
            $writer->setPreCalculateFormulas(false);

            $writer->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="lista-inscritos-ugo.xlsx"',
            'Cache-Control' => 'max-age=0',
        ]);
    }
}
