<?php

namespace Tests\Feature\Web;

use App\Http\Controllers\Web\GameImportController;
use App\Models\Edition;
use App\Models\Game;
use App\Models\Platform;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class GameImportControllerTest extends TestCase
{
    use RefreshDatabase;

    /**
     * store() persiste el CSV en el disco 'local' (ver
     * GameImportController::store()/Jobs\ImportGamesFromCsv) antes de
     * despacharlo: sin fingir el disco, cada corrida de los tests escribiría
     * en el storage real de desarrollo, igual que Storage::fake('public') ya
     * evita eso para las carátulas en otros tests de este controlador.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    private function csvFile(string $content, string $name = 'games.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    /**
     * store() ya no deja el resultado listo en la propia redirección (ver
     * Jobs\ImportGamesFromCsv): dispara la importación y hay que consultar
     * /games/import/status/{id} para verlo. QUEUE_CONNECTION=sync en
     * phpunit.xml hace que el job ya haya terminado para cuando llega aquí.
     */
    private function importStatus(TestResponse $storeResponse): TestResponse
    {
        $importId = $storeResponse->getSession()->get('importId');

        return $this->getJson("/games/import/status/{$importId}");
    }

    public function test_guest_cannot_access_the_import_form(): void
    {
        $this->get('/games/import')->assertRedirect('/login');
    }

    public function test_guest_is_redirected_to_login_from_every_other_import_route(): void
    {
        $this->post('/games/import')->assertRedirect('/login');
        $this->postJson('/games/import/preview')->assertUnauthorized();
        $this->get('/games/import/template')->assertRedirect('/login');
    }

    public function test_import_form_can_be_rendered(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/games/import')->assertOk();
    }

    public function test_template_can_be_downloaded(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/games/import/template');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $response->assertSee('Título', false);
    }

    public function test_user_can_import_games_creating_missing_platform_and_edition(): void
    {
        $user = User::factory()->create();

        $csv = "Título,Plataforma,Edición,Propiedad,Estado de juego,Conservación\r\n"
             ."Celeste,Nintendo Switch,Coleccionista,En colección,Terminado,5\r\n";

        $response = $this->actingAs($user)->post('/games/import', [
            'file' => $this->csvFile($csv),
        ]);

        $response->assertRedirect(route('web.games.import'));
        $status = $this->importStatus($response);
        $status->assertJsonPath('done', true);
        $status->assertJsonPath('imported', 1);
        $status->assertJsonPath('createdPlatforms', 1);
        $status->assertJsonPath('createdEditions', 1);

        $platform = Platform::where('name', 'Nintendo Switch')->firstOrFail();
        $edition = Edition::where('name', 'Coleccionista')->firstOrFail();

        $this->assertDatabaseHas('games', [
            'user_id' => $user->id,
            'title' => 'Celeste',
            'platform_id' => $platform->id,
            'edition_id' => $edition->id,
            'status' => 'owned',
            'play_status' => 'finished',
            'rating' => 5,
        ]);
    }

    public function test_import_reuses_an_existing_platform_instead_of_duplicating_it(): void
    {
        $user = User::factory()->create();
        $platform = Platform::factory()->for($user)->create(['name' => 'Nintendo Switch']);

        $csv = "Título,Plataforma\r\nHollow Knight,nintendo switch\r\n";

        $response = $this->actingAs($user)->post('/games/import', ['file' => $this->csvFile($csv)]);
        $this->importStatus($response)->assertJsonPath('createdPlatforms', 0);

        $this->assertDatabaseHas('games', ['title' => 'Hollow Knight', 'platform_id' => $platform->id]);
        $this->assertSame(1, Platform::where('name', 'Nintendo Switch')->count());
    }

    /**
     * Catálogo por cuenta (issue #175): una plataforma con el mismo nombre en
     * otra cuenta no debe reutilizarse — el import tiene que crear (y
     * quedarse con) su propia copia, no la ajena.
     */
    public function test_import_does_not_reuse_another_users_platform_with_the_same_name(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $othersPlatform = Platform::factory()->for($otherUser)->create(['name' => 'Nintendo Switch']);

        $csv = "Título,Plataforma\r\nHollow Knight,nintendo switch\r\n";

        $response = $this->actingAs($user)->post('/games/import', ['file' => $this->csvFile($csv)]);
        $this->importStatus($response)->assertJsonPath('createdPlatforms', 1);

        $ownPlatform = Platform::where('user_id', $user->id)->where('name', 'nintendo switch')->firstOrFail();
        $this->assertNotSame($othersPlatform->id, $ownPlatform->id);
        $this->assertDatabaseHas('games', ['title' => 'Hollow Knight', 'platform_id' => $ownPlatform->id]);
    }

    /**
     * Issue #184: al terminar la importación, la pantalla ofrece un enlace
     * directo a "Identificar carátulas" para la plataforma recién importada
     * en vez de tener que ir al Panel a buscarla otra vez en el desplegable.
     * La wishlist se excluye a propósito: "Identificar en bloque" nunca la
     * toca (ver Jobs\IdentifyMissingGameCovers), así que no tendría sentido
     * ofrecer el enlace para una plataforma que solo tiene juegos ahí.
     */
    public function test_import_status_reports_the_platforms_imported_excluding_wishlist_only_ones(): void
    {
        $user = User::factory()->create();

        $csv = "Título,Plataforma,Propiedad\r\n"
             ."Hollow Knight,Nintendo Switch,En colección\r\n"
             ."Celeste,Nintendo Switch,En colección\r\n"
             ."Silksong,PS5,Lista de deseos\r\n";

        $response = $this->actingAs($user)->post('/games/import', ['file' => $this->csvFile($csv)]);
        $status = $this->importStatus($response);

        $status->assertJsonPath('imported', 3);

        $switch = Platform::where('name', 'Nintendo Switch')->firstOrFail();
        $this->assertSame([$switch->id], $status->json('platformIds'));
    }

    /**
     * Regresión (issue #185, auditoría de rendimiento del 2026-09-10): antes
     * de memoizar, cada fila disparaba su propia consulta
     * whereRaw('LOWER(name) = ?') aunque repitiera la plataforma/edición ya
     * resuelta en una fila anterior del mismo fichero — una colección real
     * de varios cientos de juegos son, en la práctica, un puñado de
     * plataformas/ediciones distintas repetidas una y otra vez.
     */
    public function test_import_only_queries_a_repeated_platform_and_edition_once(): void
    {
        $user = User::factory()->create();
        Platform::factory()->create(['name' => 'Nintendo Switch']);
        Edition::factory()->create(['name' => 'Estándar', 'format' => Edition::FORMAT_PHYSICAL_DISC]);

        $rows = collect(range(1, 20))
            ->map(fn (int $i) => "Juego {$i},Nintendo Switch,Estándar")
            ->implode("\r\n");
        $csv = "Título,Plataforma,Edición\r\n{$rows}\r\n";

        DB::enableQueryLog();
        $response = $this->actingAs($user)->post('/games/import', ['file' => $this->csvFile($csv)]);
        $this->importStatus($response)->assertJsonPath('imported', 20);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $platformLookups = collect($queries)
            ->filter(fn (array $q) => str_contains($q['query'], 'LOWER(name)') && str_contains($q['query'], 'platforms'))
            ->count();
        $editionLookups = collect($queries)
            ->filter(fn (array $q) => str_contains($q['query'], 'LOWER(name)') && str_contains($q['query'], 'editions'))
            ->count();

        $this->assertSame(1, $platformLookups);
        $this->assertSame(1, $editionLookups);
    }

    /**
     * Regresión (#142 + import real de #128): "Normal" existe a la vez en
     * varios soportes (cartucho/disco/diskette), así que buscarla solo por
     * nombre es ambigua sin una columna de formato en el CSV — se prefiere
     * la de disco, con diferencia el soporte más habitual entre las
     * plataformas que se importan por CSV.
     */
    public function test_import_prefers_the_physical_disc_edition_when_the_name_is_ambiguous_across_formats(): void
    {
        $user = User::factory()->create();
        // Nombre propio del test, no "Normal": la migración
        // seed_normal_edition ya deja de fábrica una "Normal" en disco, y
        // reusar ese nombre aquí dejaría dos ediciones válidas en disco
        // entre las que elegir, sin que la aserción sepa cuál de las dos
        // esperar.
        $cartridge = Edition::factory()->for($user)->create(['name' => 'Edición Ambigua', 'format' => Edition::FORMAT_PHYSICAL_CARTRIDGE]);
        $disc = Edition::factory()->for($user)->create(['name' => 'Edición Ambigua', 'format' => Edition::FORMAT_PHYSICAL_DISC]);

        $csv = "Título,Plataforma,Edición\r\nHalo 3,Xbox 360,Edición Ambigua\r\n";

        $response = $this->actingAs($user)->post('/games/import', ['file' => $this->csvFile($csv)]);
        $this->importStatus($response)->assertJsonPath('createdEditions', 0);

        $this->assertDatabaseHas('games', ['title' => 'Halo 3', 'edition_id' => $disc->id]);
        $this->assertDatabaseMissing('games', ['title' => 'Halo 3', 'edition_id' => $cartridge->id]);
    }

    public function test_import_skips_rows_without_a_title_and_reports_them_as_errors(): void
    {
        $user = User::factory()->create();

        $csv = "Título,Plataforma\r\nHollow Knight,\r\n,Nintendo Switch\r\n";

        $response = $this->actingAs($user)->post('/games/import', ['file' => $this->csvFile($csv)]);

        $status = $this->importStatus($response);
        $status->assertJsonPath('imported', 1);
        $this->assertCount(1, $status->json('errors'));
        $this->assertDatabaseCount('games', 1);
    }

    public function test_import_maps_manual_not_included_separately_from_missing(): void
    {
        $user = User::factory()->create();

        $csv = "Título,Manual\r\nGravity Rush,NT\r\nTearaway,No incluido\r\nKillzone,Sin manual\r\n";

        $response = $this->actingAs($user)->post('/games/import', ['file' => $this->csvFile($csv)]);

        $this->importStatus($response)->assertJsonPath('imported', 3);
        $this->assertDatabaseHas('games', ['title' => 'Gravity Rush', 'manual_status' => 'not_included']);
        $this->assertDatabaseHas('games', ['title' => 'Tearaway', 'manual_status' => 'not_included']);
        $this->assertDatabaseHas('games', ['title' => 'Killzone', 'manual_status' => 'missing']);
    }

    public function test_import_supports_semicolon_delimited_files(): void
    {
        $user = User::factory()->create();

        $csv = "Título;Plataforma;Precio pagado\r\nCeleste;Nintendo Switch;19,99\r\n";

        $response = $this->actingAs($user)->post('/games/import', ['file' => $this->csvFile($csv)]);

        $this->importStatus($response)->assertJsonPath('imported', 1);
        $this->assertDatabaseHas('games', ['title' => 'Celeste', 'price_paid' => 19.99]);
    }

    public function test_import_requires_a_title_column(): void
    {
        $user = User::factory()->create();

        $csv = "Plataforma\r\nNintendo Switch\r\n";

        $this->actingAs($user)->post('/games/import', ['file' => $this->csvFile($csv)])
            ->assertSessionHasErrors('file');

        $this->assertDatabaseCount('games', 0);
    }

    public function test_import_requires_a_csv_file(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/games/import', [])
            ->assertSessionHasErrors('file');
    }

    public function test_import_deletes_the_stored_csv_after_processing(): void
    {
        $user = User::factory()->create();
        $csv = "Título\r\nCeleste\r\n";

        $this->actingAs($user)->post('/games/import', ['file' => $this->csvFile($csv)]);

        // Solo hacía falta mientras Jobs\ImportGamesFromCsv la procesaba (ver
        // su comentario): no debe quedar huérfana en el disco.
        Storage::disk('local')->assertDirectoryEmpty('imports');
    }

    public function test_import_status_reports_in_progress_before_the_job_runs(): void
    {
        // A diferencia del resto de tests (QUEUE_CONNECTION=sync deja el job
        // ya terminado para cuando llega la respuesta), esto comprueba el
        // estado que deja store() antes de despachar el job — el que vería
        // un sondeo real contra un worker de cola de verdad.
        $user = User::factory()->create();
        $importId = (string) Str::uuid();
        Cache::put(
            GameImportController::cacheKey($importId),
            ['user_id' => $user->id, 'done' => false],
            now()->addHour(),
        );

        $this->actingAs($user)->getJson("/games/import/status/{$importId}")
            ->assertOk()
            ->assertJsonPath('done', false);
    }

    /**
     * Complementario a #119: el TTL más largo por sí solo no evita que el
     * sondeo del navegador (ver initImportStatusPolling en app.js) siga
     * indefinidamente si el job muere sin escribir nunca el resultado final
     * — el aviso de "esto está tardando más de lo normal" (pasados los
     * SLOW_IMPORT_WARNING_MS del JS) es lo que informa al usuario en ese
     * caso, en vez de dejarlo sondeando en silencio. Aquí solo se comprueba
     * que el marcado existe y empieza oculto; la lógica de cuándo mostrarlo
     * vive en JS, sin cobertura de tests (el proyecto no tiene runner JS).
     */
    public function test_import_page_includes_a_hidden_slow_import_warning(): void
    {
        $user = User::factory()->create();
        $csv = "Título\r\nCeleste\r\n";

        $this->actingAs($user)->post('/games/import', ['file' => $this->csvFile($csv)]);

        $response = $this->get('/games/import');

        $response->assertOk();
        $response->assertSee('id="import-status-slow-warning" class="hidden', false);
    }

    /**
     * Regresión (#119): con el TTL de una hora de antes, una importación que
     * tardara más en pasar por la cola (servidor cargado, colección real de
     * 1000+ juegos) perdía su entrada de caché mientras seguía en curso de
     * verdad, y el sondeo veía un 404 indistinguible de un fallo real. El
     * TTL ahora es de un día (ver GameImportController::cacheTtl()).
     */
    public function test_import_status_still_reports_the_result_more_than_an_hour_after_finishing(): void
    {
        $user = User::factory()->create();
        $csv = "Título\r\nCeleste\r\n";

        // QUEUE_CONNECTION=sync (phpunit.xml) deja el job ya terminado —y su
        // resultado en caché con el nuevo TTL— para cuando llega aquí.
        $response = $this->actingAs($user)->post('/games/import', ['file' => $this->csvFile($csv)]);

        Carbon::setTestNow(now()->addHours(2));

        try {
            $this->importStatus($response)
                ->assertOk()
                ->assertJsonPath('done', true)
                ->assertJsonPath('imported', 1);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_import_status_returns_404_for_an_unknown_import_id(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/games/import/status/does-not-exist')
            ->assertNotFound();
    }

    public function test_import_status_is_not_visible_to_another_user(): void
    {
        $owner = User::factory()->create();
        $csv = "Título\r\nCeleste\r\n";

        $response = $this->actingAs($owner)->post('/games/import', ['file' => $this->csvFile($csv)]);
        $importId = $response->getSession()->get('importId');

        $this->actingAs(User::factory()->create())
            ->getJson("/games/import/status/{$importId}")
            ->assertNotFound();
    }

    public function test_import_status_requires_authentication(): void
    {
        $this->getJson('/games/import/status/some-id')->assertUnauthorized();
    }

    public function test_preview_reports_matched_and_unmatched_columns_with_sample_rows(): void
    {
        $user = User::factory()->create();

        $csv = "Título,Plataforma\r\nCeleste,Nintendo Switch\r\nHollow Knight,Nintendo Switch\r\n";

        $response = $this->actingAs($user)->postJson('/games/import/preview', [
            'file' => $this->csvFile($csv),
        ]);

        $response->assertOk();
        $response->assertJsonPath('matchedColumns', ['Título', 'Plataforma']);
        $this->assertContains('EAN', $response->json('unmatchedColumns'));
        $this->assertCount(2, $response->json('rows'));
        $response->assertJsonPath('rows.0.titulo', 'Celeste');
        $response->assertJsonPath('rows.0.plataforma', 'Nintendo Switch');
    }

    public function test_preview_does_not_import_anything(): void
    {
        $user = User::factory()->create();

        $csv = "Título,Plataforma\r\nCeleste,Nintendo Switch\r\n";

        $this->actingAs($user)->postJson('/games/import/preview', ['file' => $this->csvFile($csv)])
            ->assertOk();

        $this->assertDatabaseCount('games', 0);
        $this->assertDatabaseCount('platforms', 0);
    }

    public function test_preview_requires_a_title_column(): void
    {
        $user = User::factory()->create();

        $csv = "Plataforma\r\nNintendo Switch\r\n";

        $this->actingAs($user)->postJson('/games/import/preview', ['file' => $this->csvFile($csv)])
            ->assertStatus(422);
    }

    /**
     * #143: preview() escanea el CSV completo (no solo las 5 filas de
     * ejemplo) en busca de filas que coincidan con un juego ya existente por
     * título+plataforma+edición, sin distinguir mayúsculas.
     */
    public function test_preview_reports_a_duplicate_row_matching_title_platform_and_edition(): void
    {
        $user = User::factory()->create();
        $platform = Platform::factory()->for($user)->create(['name' => 'Nintendo Switch']);
        $edition = Edition::factory()->for($user)->create(['name' => 'Normal']);
        $existing = Game::factory()->for($user)->create([
            'title' => 'Celeste', 'platform_id' => $platform->id, 'edition_id' => $edition->id,
        ]);

        $csv = "Título,Plataforma,Edición\r\ncelestE,nintendo switch,normal\r\n";

        $response = $this->actingAs($user)->postJson('/games/import/preview', ['file' => $this->csvFile($csv)]);

        $response->assertOk();
        $this->assertCount(1, $response->json('duplicates'));
        $response->assertJsonPath('duplicates.0.row', 2);
        $response->assertJsonPath('duplicates.0.existingGameId', $existing->id);
        $this->assertDatabaseCount('games', 1);
        $this->assertDatabaseCount('platforms', 1);
        $this->assertDatabaseCount('editions', 1);
    }

    /**
     * Misma plataforma y título, pero edición distinta: no es el mismo
     * duplicado (una Coleccionista no es la misma copia que una Normal).
     */
    public function test_preview_does_not_report_a_row_with_a_different_edition_as_a_duplicate(): void
    {
        $user = User::factory()->create();
        $platform = Platform::factory()->for($user)->create(['name' => 'Nintendo Switch']);
        Edition::factory()->for($user)->create(['name' => 'Normal']);
        Game::factory()->for($user)->create([
            'title' => 'Celeste', 'platform_id' => $platform->id, 'edition_id' => null,
        ]);

        $csv = "Título,Plataforma,Edición\r\nCeleste,Nintendo Switch,Coleccionista\r\n";

        $response = $this->actingAs($user)->postJson('/games/import/preview', ['file' => $this->csvFile($csv)]);

        $response->assertOk();
        $this->assertCount(0, $response->json('duplicates'));
    }

    public function test_add_mode_overwrites_an_existing_duplicate_when_chosen(): void
    {
        $user = User::factory()->create();
        $platform = Platform::factory()->for($user)->create(['name' => 'Nintendo Switch']);
        $existing = Game::factory()->for($user)->create([
            'title' => 'Celeste', 'platform_id' => $platform->id, 'edition_id' => null, 'rating' => 2,
        ]);

        $csv = "Título,Plataforma,Conservación\r\nCeleste,Nintendo Switch,5\r\n";

        $response = $this->actingAs($user)->post('/games/import', [
            'file' => $this->csvFile($csv),
            'duplicate_decisions' => json_encode([2 => 'overwrite']),
        ]);

        $status = $this->importStatus($response);
        $status->assertJsonPath('duplicatesOverwritten', 1);
        $status->assertJsonPath('duplicatesSkipped', 0);
        $status->assertJsonPath('imported', 0);
        $this->assertDatabaseCount('games', 1);
        $this->assertSame(5, $existing->fresh()->rating);
    }

    public function test_add_mode_skips_an_existing_duplicate_by_default(): void
    {
        $user = User::factory()->create();
        $platform = Platform::factory()->for($user)->create(['name' => 'Nintendo Switch']);
        $existing = Game::factory()->for($user)->create([
            'title' => 'Celeste', 'platform_id' => $platform->id, 'edition_id' => null, 'rating' => 2,
        ]);

        $csv = "Título,Plataforma,Conservación\r\nCeleste,Nintendo Switch,5\r\n";

        // Sin duplicate_decisions: el import real vuelve a comprobar por su
        // cuenta y, sin decisión, omite (nunca crea un duplicado sin que
        // nadie lo pida).
        $response = $this->actingAs($user)->post('/games/import', ['file' => $this->csvFile($csv)]);

        $status = $this->importStatus($response);
        $status->assertJsonPath('duplicatesSkipped', 1);
        $status->assertJsonPath('imported', 0);
        $this->assertDatabaseCount('games', 1);
        $this->assertSame(2, $existing->fresh()->rating);
    }

    public function test_replace_mode_soft_deletes_the_whole_collection_before_importing(): void
    {
        $user = User::factory()->create();
        $oldGame = Game::factory()->for($user)->create(['title' => 'Old Game']);

        $csv = "Título\r\nNew Game\r\n";

        $response = $this->actingAs($user)->post('/games/import', [
            'file' => $this->csvFile($csv),
            'mode' => 'replace',
            'confirm' => 'BORRAR',
        ]);

        $this->importStatus($response)->assertJsonPath('imported', 1);
        $this->assertSoftDeleted($oldGame);
        $this->assertDatabaseHas('games', ['title' => 'New Game', 'deleted_at' => null]);
    }

    public function test_replace_mode_scoped_to_a_platform_only_deletes_that_platforms_games(): void
    {
        $user = User::factory()->create();
        $switch = Platform::factory()->for($user)->create(['name' => 'Nintendo Switch']);
        $ps5 = Platform::factory()->for($user)->create(['name' => 'PS5']);
        $switchGame = Game::factory()->for($user)->create(['title' => 'Old Switch Game', 'platform_id' => $switch->id]);
        $ps5Game = Game::factory()->for($user)->create(['title' => 'Old PS5 Game', 'platform_id' => $ps5->id]);

        // La fila de PS5 no pertenece al alcance elegido (Switch): se omite
        // y se reporta, no se importa ni se borra nada de PS5.
        $csv = "Título,Plataforma\r\nNew Switch Game,Nintendo Switch\r\nNew PS5 Game,PS5\r\n";

        $response = $this->actingAs($user)->post('/games/import', [
            'file' => $this->csvFile($csv),
            'mode' => 'replace',
            'scope_platform_id' => (string) $switch->id,
            'confirm' => 'Nintendo Switch',
        ]);

        $status = $this->importStatus($response);
        $status->assertJsonPath('imported', 1);
        $status->assertJsonPath('skippedScope', 1);
        $this->assertSoftDeleted($switchGame);
        $this->assertDatabaseHas('games', ['id' => $ps5Game->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('games', ['title' => 'New Switch Game', 'platform_id' => $switch->id, 'deleted_at' => null]);
        $this->assertDatabaseMissing('games', ['title' => 'New PS5 Game']);
    }

    public function test_replace_mode_rejects_a_confirmation_that_does_not_match_and_deletes_nothing(): void
    {
        $user = User::factory()->create();
        $game = Game::factory()->for($user)->create();

        $csv = "Título\r\nNew Game\r\n";

        $response = $this->actingAs($user)->post('/games/import', [
            'file' => $this->csvFile($csv),
            'mode' => 'replace',
            'confirm' => 'algo distinto',
        ]);

        $response->assertSessionHasErrors('confirm');
        $this->assertDatabaseHas('games', ['id' => $game->id, 'deleted_at' => null]);
        $this->assertDatabaseMissing('games', ['title' => 'New Game']);
    }
}
