<?php

namespace Tests\Feature\Evaluaciones;

use App\Domains\Evaluaciones\DTOs\PreguntaData;
use App\Domains\Evaluaciones\Models\Pregunta;
use App\Domains\Evaluaciones\Services\PreguntaService;
use App\Models\User;
use Database\Seeders\RolesAndUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Academico\HabilitacionPrecedenciasD06Test;
use Tests\Feature\Resultados\FijacionIntentoContractTest as Fixture;
use Tests\TestCase;

class Inc03BancoProtegidoTest extends TestCase
{
    use RefreshDatabase { refreshDatabase as private refreshMemory; }

    public function refreshDatabase(): void
    {
        HabilitacionPrecedenciasD06Test::guardMemory();
        $this->refreshMemory();
    }

    public static function payload(Pregunta $q): array
    {
        return [...$q->getAttributes(), 'id_mat' => $q->tema?->area?->id_mat, 'id_area' => $q->tema?->id_area,
            'alternativas' => $q->alternativas()->orderBy('id_alt')->get()->map(fn ($a) => $a->only(['id_alt', 'texto_alt', 'letra_alt', 'es_correcta_alt', 'orden_alt', 'estado_alt']))->all()];
    }

    private function local(array $f, string $epoch): Pregunta
    {
        $q = $f['questions'][0];
        // Fixture de apoyo SQLite; PG exige procedencia prospectiva mediante trigger nativo.
        DB::table('pregunta_procedencias')->insert(['id_preg' => $q->id_preg, 'cobertura_id' => $epoch, 'protocolo_version' => 'H01-B-v0.2.2', 'registrada_at' => now(), 'origen_controlado' => 'fixture_sqlite']);

        return $q;
    }

    public function test_t01_incremental_edit_preserves_ids_without_global_non_use_claim(): void
    {
        $epoch = Fixture::epoch();
        $f = Fixture::fixture();
        $q = $this->local($f, $epoch);
        $p = self::payload($q);
        $ids = array_column($p['alternativas'], 'id_alt');
        $p['alternativas'][0]['texto_alt'] = 'Ajuste ficticio local';
        $updated = app(PreguntaService::class)->update($q, PreguntaData::fromArray($p));
        $this->assertSame($q->id_preg, $updated->id_preg);
        $this->assertSame($ids, $updated->alternativas->pluck('id_alt')->all());
        $this->assertSame('Ajuste ficticio local', $updated->alternativas->first()->texto_alt);
    }

    public function test_t01_new_and_omitted_alternatives_are_differential(): void
    {
        $epoch = Fixture::epoch();
        $f = Fixture::fixture();
        $q = $this->local($f, $epoch);
        $p = self::payload($q);
        $removed = array_pop($p['alternativas']);
        $p['estado_preg'] = 'inactivo';
        $new = [...$removed, 'texto_alt' => 'Alternativa nueva'];
        unset($new['id_alt']);
        $p['alternativas'][] = $new;
        $updated = app(PreguntaService::class)->update($q, PreguntaData::fromArray($p));
        $this->assertSame(array_slice(array_column(self::payload($q)['alternativas'], 'id_alt'), 0, 4), $updated->alternativas->take(4)->pluck('id_alt')->all());
        $this->assertDatabaseMissing('alternativas', ['id_alt' => $removed['id_alt']]);
        $this->assertSame(5, $updated->alternativas->count());
    }

    public function test_t02_t03_used_or_indeterminate_semantics_create_new_version(): void
    {
        $f = Fixture::fixture();
        $q = $f['questions'][0];
        $old = self::payload($q);
        $p = $old;
        $p['enunciado_preg'] = 'Nueva redacción para futuros instrumentos';
        $version = app(PreguntaService::class)->update($q, PreguntaData::fromArray($p));
        $this->assertNotSame($q->id_preg, $version->id_preg);
        $this->assertSame($q->id_preg, $version->version_de_id);
        $this->assertSame($old['enunciado_preg'], $q->fresh()->enunciado_preg);
        $this->assertSame(array_column($old['alternativas'], 'id_alt'), $q->alternativas()->pluck('id_alt')->all());
        $this->assertTrue($f['plan']->preguntas()->where('preguntas.id_preg', $q->id_preg)->exists());
        $this->assertFalse($f['plan']->preguntas()->where('preguntas.id_preg', $version->id_preg)->exists());
    }

    public function test_foreign_alternative_is_rejected_before_version_creation(): void
    {
        $f = Fixture::fixture();
        $q = $f['questions'][0];
        $p = self::payload($q);
        $p['alternativas'][0]['id_alt'] = $f['questions'][1]->alternativas()->first()->id_alt;
        $count = Pregunta::count();
        try {
            app(PreguntaService::class)->update($q, PreguntaData::fromArray($p));
            $this->fail('Debe rechazar pertenencia.');
        } catch (ValidationException) {
            $this->assertSame($count, Pregunta::count());
        }
    }

    public function test_identical_payload_does_not_create_version_or_replace_ids(): void
    {
        $f = Fixture::fixture();
        $q = $f['questions'][0];
        $p = self::payload($q);
        $updated = app(PreguntaService::class)->update($q, PreguntaData::fromArray($p));
        $this->assertSame($q->id_preg, $updated->id_preg);
        $this->assertSame(array_column($p['alternativas'], 'id_alt'), $updated->alternativas->pluck('id_alt')->all());
    }

    public function test_t02_http_version_and_foreign_id_validation(): void
    {
        $this->withoutVite();
        $this->seed(RolesAndUsersSeeder::class);
        $admin = User::role('Administrador')->firstOrFail();
        $f = Fixture::fixture();
        $q = $f['questions'][0];
        $p = self::payload($q);
        $p['alternativas'][0]['id_alt'] = $f['questions'][1]->alternativas()->first()->id_alt;
        $this->actingAs($admin)->putJson(route('preguntas.update', $q), $p)->assertUnprocessable();
        $p = self::payload($q);
        $p['enunciado_preg'] = 'Versión vía HTTP ficticia';
        $response = $this->actingAs($admin)->put(route('preguntas.update', $q), $p);
        $version = Pregunta::where('version_de_id', $q->id_preg)->sole();
        $response->assertRedirect(route('preguntas.edit',$version));
        $this->assertNotSame($p['enunciado_preg'],$q->fresh()->enunciado_preg);
    }
}
