<?php

namespace App\Http\Controllers\Convenio;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ConvenioRepositorioController extends Controller
{
    const MAX_FILES = 10;

    const MAX_SIZE_MB = 10;

    const ALLOWED_EXT = ['xls', 'xlsx', 'xlsm', 'csv', 'doc', 'docx', 'pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg'];

    const BLOCKED_MIMES = ['text/x-php', 'application/x-php', 'application/x-httpd-php', 'application/x-sh', 'application/x-executable'];

    public function index(Request $request)
    {
        $search = trim((string) $request->input('search', ''));

        $archivos = DB::table('convenios_repositorio')
            ->when($search !== '', fn ($q) => $q->where('nombre_original', 'LIKE', "%{$search}%"))
            ->orderBy('nombre_original')
            ->get()
            ->map(fn ($archivo) => $this->formatArchivo($archivo))
            ->values();

        return response()->json([
            'status' => 200,
            'data' => $archivos,
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'files' => 'required|array|min:1|max:'.self::MAX_FILES,
            'files.*' => [
                'required',
                'file',
                'max:'.(self::MAX_SIZE_MB * 1024),
                function ($attribute, $value, $fail) {
                    $ext = strtolower((string) $value->getClientOriginalExtension());
                    if (! in_array($ext, self::ALLOWED_EXT, true)) {
                        $fail('El tipo de archivo .'.$ext.' no está permitido.');

                        return;
                    }

                    $mime = strtolower((string) $value->getMimeType());
                    if (in_array($mime, self::BLOCKED_MIMES, true)) {
                        $fail('El contenido del archivo no está permitido.');
                    }
                },
            ],
        ], [
            'files.max' => 'Solo puedes subir hasta '.self::MAX_FILES.' archivos por vez.',
            'files.*.max' => 'Cada archivo no debe superar los '.self::MAX_SIZE_MB.' MB.',
        ]);

        try {
            $dir = public_path('storage/convenios/repositorios');
            if (! File::exists($dir)) {
                File::makeDirectory($dir, 0775, true, true);
            }

            $guardados = [];
            foreach ((array) $request->file('files') as $file) {
                $ext = strtolower($file->getClientOriginalExtension());
                $original = $file->getClientOriginalName();
                $mime = $file->getMimeType();
                $tamano = $file->getSize();
                $nombre = Str::uuid().'.'.$ext;
                $file->move($dir, $nombre);

                $path = 'storage/convenios/repositorios/'.$nombre;
                $ahora = now();

                try {
                    $id = DB::table('convenios_repositorio')->insertGetId([
                        'nombre_original' => $original,
                        'ruta' => $path,
                        'mime' => $mime,
                        'tamano' => $tamano,
                        'created_at' => $ahora,
                        'updated_at' => $ahora,
                    ]);
                } catch (\Throwable $dbError) {
                    $absoluta = $dir.DIRECTORY_SEPARATOR.$nombre;
                    if (File::exists($absoluta)) {
                        File::delete($absoluta);
                    }
                    throw $dbError;
                }

                $guardados[] = [
                    'id' => (string) $id,
                    'name' => $original,
                    'url' => asset($path),
                    'kind' => $this->getKind($mime, $original),
                    'size' => (int) $tamano,
                    'modified' => $ahora->toIso8601String(),
                ];
            }

            return response()->json([
                'status' => 200,
                'message' => 'Archivo(s) subido(s) correctamente.',
                'data' => $guardados,
            ], 201);
        } catch (\Exception $e) {
            Log::error('Error al subir archivos: '.$e->getMessage());

            return response()->json([
                'status' => 500,
                'message' => 'Ocurrió un error al subir los archivos.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function download($id)
    {
        $archivo = DB::table('convenios_repositorio')->where('id', $id)->first();

        if (! $archivo) {
            return response()->json([
                'status' => 404,
                'message' => 'Archivo no encontrado.',
            ], 404);
        }

        $path = public_path($archivo->ruta);

        if (! File::exists($path)) {
            return response()->json([
                'status' => 404,
                'message' => 'Archivo no encontrado en el servidor.',
            ], 404);
        }

        return response()->download($path, $archivo->nombre_original);
    }

    public function destroy($id)
    {
        $archivo = DB::table('convenios_repositorio')->where('id', $id)->first();

        if (! $archivo) {
            return response()->json([
                'status' => 404,
                'message' => 'Archivo no encontrado.',
            ], 404);
        }

        $absoluta = public_path($archivo->ruta);
        if (File::exists($absoluta)) {
            File::delete($absoluta);
        }
        DB::table('convenios_repositorio')->where('id', $id)->delete();

        return response()->json([
            'status' => 200,
            'message' => 'Archivo eliminado.',
        ]);
    }

    public function rename($id, Request $request)
    {
        $request->validate([
            'name' => [
                'required',
                'string',
                'min:1',
                'max:250',
                'regex:/^[^\/\\\\:*?"<>|]+$/',
            ],
        ], [
            'name.regex' => 'El nombre no puede contener / \\ : * ? " < > |',
        ]);

        $archivo = DB::table('convenios_repositorio')->where('id', $id)->first();

        if (! $archivo) {
            return response()->json([
                'status' => 404,
                'message' => 'Archivo no encontrado.',
            ], 404);
        }

        $base = trim((string) $request->input('name'));

        $extension = strtolower(pathinfo((string) $archivo->nombre_original, PATHINFO_EXTENSION));
        if (! $extension) {
            $extension = strtolower(pathinfo((string) $archivo->ruta, PATHINFO_EXTENSION));
        }

        if ($extension) {
            $baseSinExt = preg_replace('/\.'.preg_quote($extension, '/').'$/i', '', $base);
            $baseSinExt = trim(preg_replace('/\s+/', ' ', (string) $baseSinExt));

            if ($baseSinExt === '') {
                return response()->json([
                    'status' => 422,
                    'message' => 'El nombre no puede quedar vacío.',
                ], 422);
            }

            $archivo->nombre_original = $baseSinExt.'.'.$extension;
        } else {
            $archivo->nombre_original = $base;
        }

        $duplicado = DB::table('convenios_repositorio')
            ->where('id', '!=', $id)
            ->whereRaw('LOWER(nombre_original) = ?', [Str::lower($archivo->nombre_original)])
            ->exists();

        if ($duplicado) {
            return response()->json([
                'status' => 422,
                'message' => 'Ya existe un archivo con ese nombre.',
            ], 422);
        }

        $ahora = now();

        DB::table('convenios_repositorio')->where('id', $id)->update([
            'nombre_original' => $archivo->nombre_original,
            'updated_at' => $ahora,
        ]);

        $archivo->updated_at = $ahora;

        return response()->json([
            'status' => 200,
            'message' => 'Nombre actualizado.',
            'data' => $this->formatArchivo($archivo),
        ]);
    }

    private function formatArchivo($archivo): array
    {
        $fecha = $archivo->updated_at ?? $archivo->created_at;

        return [
            'id' => (string) $archivo->id,
            'name' => $archivo->nombre_original,
            'url' => asset($archivo->ruta),
            'kind' => $this->getKind($archivo->mime, $archivo->nombre_original),
            'size' => (int) $archivo->tamano,
            'modified' => $fecha ? Carbon::parse($fecha)->toIso8601String() : null,
        ];
    }

    private function getKind(?string $mime, ?string $nombre = null): string
    {
        if ($nombre) {
            $ext = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
            if (in_array($ext, ['xls', 'xlsx', 'xlsm', 'csv'], true)) {
                return 'excel';
            }
            if (in_array($ext, ['doc', 'docx'], true)) {
                return 'word';
            }
            if ($ext === 'pdf') {
                return 'pdf';
            }
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg'], true)) {
                return 'image';
            }
        }

        if (! $mime) {
            return 'other';
        }

        $mime = strtolower($mime);
        if (Str::contains($mime, ['image/'])) {
            return 'image';
        }
        if (Str::contains($mime, ['pdf'])) {
            return 'pdf';
        }
        if (Str::contains($mime, ['excel', 'spreadsheet', 'csv'])) {
            return 'excel';
        }
        if (Str::contains($mime, ['word', 'wordprocessingml'])) {
            return 'word';
        }

        return 'other';
    }
}
