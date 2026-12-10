<?php

namespace Tests\Feature;

use App\Models\Convenio;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ConvenioPlanTrabajoTest extends TestCase
{
    private const USER_ID = 17;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Storage::fake('local');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
        });
        DB::table('users')->insert(['id' => self::USER_ID]);

        Schema::create('convenios', function (Blueprint $table) {
            $table->id();
            foreach ((new Convenio)->getFillable() as $campo) {
                $table->text($campo)->nullable();
            }
            $table->timestamps();
        });
        Schema::create('convenios_compromisos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('convenio_id');
            $table->string('tipo');
            $table->text('compromiso');
            $table->unsignedInteger('orden');
            $table->timestamps();
        });
        Schema::create('actividades_pnte', function (Blueprint $table) {
            $table->id();
            $table->string('tema');
            $table->string('slug');
            $table->text('fechas')->nullable();
            $table->softDeletes();
        });
        Schema::create('convenios_planes_trabajo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('compromiso_id')->constrained('convenios_compromisos')->restrictOnDelete();
            $table->foreignId('actividad_id')->nullable();
            foreach (['tipo', 'parte', 'tipo_capacitacion', 'fecha', 'hora', 'tema', 'pautas', 'modalidad', 'direccion', 'descripcion', 'medio', 'enlace'] as $campo) {
                $table->text($campo)->nullable();
            }
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('convenios_plan_evidencias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('convenios_planes_trabajo')->restrictOnDelete();
            $table->string('nombre_original');
            $table->string('ruta');
            $table->string('mime');
            $table->unsignedBigInteger('tamano');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
        foreach (['convenios_contactos', 'convenios_adendas', 'convenios_gestion'] as $tabla) {
            Schema::create($tabla, function (Blueprint $table) use ($tabla) {
                $table->id();
                $table->foreignId('convenio_id');
                if ($tabla === 'convenios_adendas') {
                    $table->date('hasta');
                }
            });
        }

        Sanctum::actingAs((new User)->forceFill(['id' => self::USER_ID]));
    }

    private function convenioConCompromiso(): Convenio
    {
        $convenio = Convenio::create(['nombre_convenio' => 'Convenio de prueba', 'institucion' => 'Institución']);
        $convenio->compromisos()->create(['tipo' => 'produce', 'compromiso' => 'Organizar actividades', 'orden' => 1]);

        return $convenio;
    }

    public function test_registra_y_lista_los_tres_tipos_por_compromiso_con_descarga_de_evidencia(): void
    {
        $convenio = $this->convenioConCompromiso();
        $compromiso = $convenio->compromisos()->firstOrFail();
        $actividad = DB::table('actividades_pnte')->insertGetId(['tema' => 'Capacitación para MYPE', 'slug' => 'capacitacion-prueba']);
        $url = "/api/convenio/{$convenio->id}/compromisos/{$compromiso->id}/planes";
        $seguimiento = "/api/convenio/{$convenio->id}/planes/seguimiento";
        $this->getJson($seguimiento)->assertOk()
            ->assertJsonPath('data.compromisos.0.id', $compromiso->id)
            ->assertJsonCount(0, 'data.compromisos.0.planes_trabajo');
        $this->getJson("/api/convenio/{$convenio->id}/planes")
            ->assertOk()->assertJsonPath('data.compromisos.0.id', $compromiso->id);
        $this->getJson('/api/convenio/actividades-planes?q=MYPE')
            ->assertOk()->assertJsonPath('data.0.id', $actividad);

        $casos = [
            'capacitacion' => ['tipo_capacitacion' => 'Taller', 'actividad_id' => $actividad],
            'reunion' => ['fecha' => '2026-12-03', 'hora' => '10:25', 'tema' => 'Coordinación', 'pautas' => 'Definir el calendario', 'modalidad' => 'virtual', 'enlace' => 'https://example.org/reunion', 'direccion' => 'No corresponde'],
            'difusion' => ['fecha' => '2026-12-03', 'hora' => '12:00', 'descripcion' => 'Publicación de la convocatoria', 'medio' => 'instagram', 'enlace' => 'https://example.org/publicacion'],
        ];
        foreach ($casos as $tipo => $campos) {
            $respuesta = $this->post($url, $campos + [
                'tipo' => $tipo, 'parte' => 'partes', 'evidencias' => [UploadedFile::fake()->image('evidencia.png')],
            ], ['Accept' => 'application/json'])->assertCreated()
                ->assertJsonPath('data.tipo', $tipo)->assertJsonPath('data.parte', 'partes')
                ->assertJsonMissingPath('data.evidencias.0.ruta');
            if ($tipo === 'reunion') {
                $respuesta->assertJsonMissingPath('data.direccion');
            }
            $evidencia = $respuesta->json('data.evidencias.0.id');
            $plan = $respuesta->json('data.id');
            $this->get("{$url}/{$plan}/evidencias/{$evidencia}")->assertDownload('evidencia.png');
        }

        $this->getJson($url)->assertOk()->assertJsonCount(3, 'data');
        $this->getJson($seguimiento)->assertOk()->assertJsonCount(3, 'data.compromisos.0.planes_trabajo')
            ->assertJsonPath('data.compromisos.0.planes_trabajo.0.evidencias.0.nombre_original', 'evidencia.png');
        $otroConvenio = $this->convenioConCompromiso();
        $this->getJson("/api/convenio/{$otroConvenio->id}/compromisos/{$compromiso->id}/planes")->assertNotFound();
    }

    public function test_registra_al_usuario_de_la_sesion_y_elimina_plan_y_evidencias_sin_borrar_archivos(): void
    {
        $convenio = $this->convenioConCompromiso();
        $compromiso = $convenio->compromisos()->firstOrFail();
        $otroCompromiso = $convenio->compromisos()->create(['tipo' => 'produce', 'compromiso' => 'Otro', 'orden' => 2]);
        $url = "/api/convenio/{$convenio->id}/compromisos/{$compromiso->id}/planes";
        $respuesta = $this->post("/api/convenio/{$convenio->id}/planes", [
            'compromisos' => [$compromiso->id, $otroCompromiso->id],
            'user_id' => 999,
            'tipo' => 'difusion', 'fecha' => '2026-12-03', 'hora' => '12:00',
            'descripcion' => 'Convocatoria', 'medio' => 'instagram', 'enlace' => 'https://example.org/publicacion',
            'evidencias' => [UploadedFile::fake()->image('publicacion.png')],
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.0.user_id', self::USER_ID)
            ->assertJsonPath('data.0.evidencias.0.user_id', self::USER_ID);
        $plan = $compromiso->planesTrabajo()->findOrFail($respuesta->json('data.0.id'));
        $archivo = $plan->evidencias()->firstOrFail();
        $otroPlan = $respuesta->json('data.1.id');

        $this->deleteJson("/api/convenio/{$convenio->id}/compromisos/{$otroCompromiso->id}/planes/{$plan->id}")->assertNotFound();
        $this->deleteJson("{$url}/{$plan->id}")->assertOk();
        $this->assertSoftDeleted($plan);
        $this->assertSoftDeleted($archivo);
        $this->assertNotSoftDeleted('convenios_planes_trabajo', ['id' => $otroPlan]);
        Storage::disk('local')->assertExists($archivo->ruta);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("{$url}/{$plan->id}/evidencias/{$archivo->id}")->assertNotFound();
    }

    public function test_seguimiento_ubica_los_planes_en_los_cortes_semestrales_con_adenda(): void
    {
        $convenio = $this->convenioConCompromiso();
        $convenio->update(['inicio_vigencia' => '2026-03-01', 'vencimiento' => '2026-06-30']);
        DB::table('convenios_adendas')->insert(['convenio_id' => $convenio->id, 'hasta' => '2026-10-04']);
        $compromiso = $convenio->compromisos()->firstOrFail();
        $datos = ['parte' => 'produce'];
        $primero = $compromiso->planesTrabajo()->create($datos + ['tipo' => 'reunion', 'fecha' => '2026-06-30']);
        $segundo = $compromiso->planesTrabajo()->create($datos + ['tipo' => 'difusion', 'fecha' => '2026-07-01']);
        $actividad = DB::table('actividades_pnte')->insertGetId([
            'tema' => 'Capacitación', 'slug' => 'capacitacion-corte', 'fechas' => json_encode(['2026-07-10', '2026-06-29']),
        ]);
        $capacitacion = $compromiso->planesTrabajo()->create($datos + ['tipo' => 'capacitacion', 'actividad_id' => $actividad]);

        $respuesta = $this->getJson("/api/convenio/{$convenio->id}/planes/seguimiento")->assertOk()
            ->assertJsonCount(2, 'data.cortes')
            ->assertJsonPath('data.cortes.0.hasta', '2026-06-30')
            ->assertJsonPath('data.cortes.1.desde', '2026-07-01')
            ->assertJsonPath('data.cortes.1.hasta', '2026-12-31');
        $planes = collect($respuesta->json('data.compromisos.0.planes_trabajo'))->keyBy('id');
        $this->assertSame(1, $planes[$primero->id]['corte']);
        $this->assertSame(2, $planes[$segundo->id]['corte']);
        $this->assertSame(1, $planes[$capacitacion->id]['corte']);
        $this->assertSame('2026-06-29', $planes[$capacitacion->id]['fecha_seguimiento']);
    }

    public function test_guarda_en_varios_compromisos_y_rechaza_una_seleccion_de_otro_convenio(): void
    {
        $convenio = $this->convenioConCompromiso();
        $pnte = $convenio->compromisos()->firstOrFail();
        $aliado = $convenio->compromisos()->create(['tipo' => 'contraparte', 'compromiso' => 'Convocar', 'orden' => 1]);
        $ajeno = $this->convenioConCompromiso()->compromisos()->firstOrFail();
        $url = "/api/convenio/{$convenio->id}/planes";
        $payload = fn (array $ids) => [
            'compromisos' => $ids, 'tipo' => 'difusion', 'fecha' => '2026-12-03', 'hora' => '12:00',
            'descripcion' => 'Convocatoria', 'medio' => 'instagram', 'enlace' => 'https://example.org/publicacion',
            'evidencias' => [UploadedFile::fake()->image('publicacion.png')],
        ];

        $this->post($url, $payload([$pnte->id, $ajeno->id]), ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('compromisos');
        $this->assertDatabaseCount('convenios_planes_trabajo', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->post($url, $payload([$pnte->id, $aliado->id]), ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.compromiso_id', $pnte->id)->assertJsonPath('data.0.parte', 'produce')
            ->assertJsonPath('data.1.compromiso_id', $aliado->id)->assertJsonPath('data.1.parte', 'contraparte');
        $this->assertCount(2, Storage::disk('local')->allFiles());
        $query = http_build_query(['compromisos' => [$pnte->id, $aliado->id]]);
        $this->getJson("{$url}/seleccion?{$query}")->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_valida_modalidad_y_conserva_el_plan_al_editar_el_compromiso(): void
    {
        $convenio = $this->convenioConCompromiso();
        $compromiso = $convenio->compromisos()->firstOrFail();
        $url = "/api/convenio/{$convenio->id}/compromisos/{$compromiso->id}/planes";
        $this->postJson($url, [
            'tipo' => 'reunion', 'parte' => 'produce', 'fecha' => '2026-12-03', 'hora' => '10:25',
            'tema' => 'Coordinación', 'pautas' => 'Acordar el calendario', 'modalidad' => 'presencial',
        ])->assertUnprocessable()->assertJsonValidationErrors(['direccion', 'evidencias']);

        $plan = $compromiso->planesTrabajo()->create(['tipo' => 'reunion', 'parte' => 'produce']);
        $datos = [
            'nombreConvenio' => 'Convenio de prueba', 'institucion' => 'Institución', 'objeto' => 'Colaboración',
            'fechaEmision' => '2026-12-01', 'inicioVigencia' => '2026-12-01', 'vencimiento' => '2027-12-01',
            'tipoRenovacion' => 'automatico', 'plazoRenovacionAnios' => 1,
        ];
        $this->putJson("/api/convenio/{$convenio->id}", $datos + [
            'compromisos' => ['produce' => [['id' => $compromiso->id, 'texto' => 'Coordinar nuevas actividades']]],
        ])->assertOk();
        $this->assertSame('Coordinar nuevas actividades', $compromiso->fresh()->compromiso);
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.id', $plan->id);

        $this->putJson("/api/convenio/{$convenio->id}", $datos + ['compromisos' => ['produce' => []]])
            ->assertUnprocessable()->assertJsonValidationErrors(['compromisos']);
        $this->assertDatabaseHas('convenios_planes_trabajo', ['id' => $plan->id, 'compromiso_id' => $compromiso->id]);
    }
}
