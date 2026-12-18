<?php

namespace Tests\Feature\Web;

use App\Models\Game;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SearchControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_use_the_quick_search(): void
    {
        Http::fake();

        $this->getJson('/search/quick?q=Celeste')->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_quick_shows_local_matches_and_still_offers_external_suggestions(): void
    {
        // #108: antes, tener ya "Resident Evil" en la colección dejaba sin
        // ninguna sugerencia de CEX al buscar para dar de alta una entrega
        // nueva ("Resident Evil 3") con el mismo título de partida.
        Http::fake([
            'search.webuy.io/*' => Http::response([
                'hits' => [[
                    'boxName' => 'Resident Evil 3',
                    'boxId' => '5060146467999',
                    'imageUrls' => ['large' => 'https://es.static.webuy.com/re3_l.jpg'],
                ]],
            ], 200),
        ]);
        $user = User::factory()->create();
        Game::factory()->for($user)->create(['title' => 'Resident Evil']);

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => 'Resident Evil']));

        $response->assertOk();
        $response->assertSee('Resident Evil');
        $response->assertSee('Sugerencias de CEX');
        $response->assertSee('Resident Evil 3');
    }

    public function test_quick_caps_external_suggestions_to_two_when_there_is_a_local_match(): void
    {
        Http::fake([
            'search.webuy.io/*' => Http::response([
                'hits' => [
                    ['boxName' => 'Resident Evil 2', 'boxId' => '1'],
                    ['boxName' => 'Resident Evil 3', 'boxId' => '2'],
                    ['boxName' => 'Resident Evil 4', 'boxId' => '3'],
                ],
            ], 200),
        ]);
        $user = User::factory()->create();
        Game::factory()->for($user)->create(['title' => 'Resident Evil']);

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => 'Resident Evil']));

        $response->assertOk();
        $this->assertSame(2, substr_count($response->getContent(), 'js-cex-result'));
    }

    public function test_quick_does_not_suggest_a_title_already_owned_alongside_a_local_match(): void
    {
        Http::fake([
            'search.webuy.io/*' => Http::response([
                'hits' => [
                    ['boxName' => 'Resident Evil', 'boxId' => '1'],
                    ['boxName' => 'Resident Evil 3', 'boxId' => '2'],
                ],
            ], 200),
        ]);
        $user = User::factory()->create();
        Game::factory()->for($user)->create(['title' => 'Resident Evil']);

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => 'Resident Evil']));

        $response->assertOk();
        $this->assertSame(1, substr_count($response->getContent(), 'js-cex-result'));
        $response->assertSee('Resident Evil 3');
    }

    public function test_quick_does_not_query_the_external_service_for_very_short_queries(): void
    {
        Http::fake();
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => 'ho']));

        $response->assertOk();
        Http::assertNothingSent();
    }

    public function test_quick_shows_external_suggestions_when_there_is_no_local_match(): void
    {
        Http::fake([
            'search.webuy.io/*' => Http::response([
                'hits' => [[
                    'boxName' => 'Hollow Knight',
                    'boxId' => '5060146467315',
                    'imageUrls' => ['large' => 'https://es.static.webuy.com/hk_l.jpg'],
                ]],
            ], 200),
        ]);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => 'Hollow Knight']));

        $response->assertOk();
        $response->assertSee('Sugerencias de CEX');
        $response->assertSee('Hollow Knight');
        $response->assertSee('5060146467315');
        $response->assertSee('data-cover="https://es.static.webuy.com/hk_l.jpg"', false);
    }

    public function test_quick_still_offers_the_manual_add_link_when_the_external_service_finds_nothing(): void
    {
        Http::fake(['search.webuy.io/*' => Http::response(['hits' => []], 200)]);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => 'Un juego inventado']));

        $response->assertOk();
        $response->assertDontSee('Sugerencias de CEX');
        $response->assertSee('Prueba a acortar el título o revisar cómo está escrito.');
        $response->assertSee('Dar de alta «Un juego inventado» a mano');
    }

    public function test_quick_does_not_query_the_external_service_when_the_query_is_blank(): void
    {
        Http::fake();
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('web.search.quick'));

        $response->assertOk();
        Http::assertNothingSent();
    }

    /**
     * Regresión (#37): CexGameLookupService usa una clave Algolia de
     * INSTANCIA, no por cuenta — un solo usuario scripteando un bucle contra
     * esta ruta podía agotar la cuota o hacer que CEX la bloquee para todos
     * los usuarios de la instancia, sin ningún freno hasta ahora.
     */
    public function test_quick_is_rate_limited(): void
    {
        Http::fake();
        $user = User::factory()->create();

        for ($i = 0; $i < 30; $i++) {
            $this->actingAs($user)->get(route('web.search.quick', ['q' => 'ho']));
        }

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => 'ho']));

        $response->assertStatus(429);
    }

    public function test_quick_includes_wishlist_games_by_default(): void
    {
        $user = User::factory()->create();
        Game::factory()->for($user)->create(['title' => 'Silksong', 'status' => 'wishlist']);

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => 'Silksong']));

        $response->assertOk();
        $response->assertSee('Silksong');
    }

    public function test_quick_marks_a_wishlist_game_as_en_lista_deseos(): void
    {
        $user = User::factory()->create();
        Game::factory()->for($user)->create(['title' => 'Silksong', 'status' => 'wishlist']);

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => 'Silksong']));

        $response->assertOk();
        $response->assertSee('En lista deseos');
    }

    public function test_quick_does_not_mark_an_owned_game_as_en_lista_deseos(): void
    {
        $user = User::factory()->create();
        Game::factory()->for($user)->create(['title' => 'Silksong', 'status' => 'owned']);

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => 'Silksong']));

        $response->assertOk();
        $response->assertDontSee('En lista deseos');
    }

    public function test_quick_excludes_wishlist_games_when_the_setting_is_enabled(): void
    {
        // Sin match local (se excluye la wishlist a propósito), se
        // consultaría CEX: se falsea para no salir a la red desde el test.
        Http::fake(['search.webuy.io/*' => Http::response(['hits' => []], 200)]);
        $user = User::factory()->create(['quick_search_exclude_wishlist' => true]);
        $game = Game::factory()->for($user)->create(['title' => 'Silksong', 'status' => 'wishlist']);

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => 'Silksong']));

        $response->assertOk();
        // No basta con assertDontSee('Silksong'): el enlace "Dar de alta a
        // mano" repite el texto de la búsqueda aunque no haya match local.
        $response->assertDontSee(route('web.games.show', $game->id), false);
        $response->assertSee('Sin resultados para');
    }

    /**
     * Hit de CEX con los tres precios, tal como los devuelve su índice
     * (los "...Calculated" son los de compra; los planos vienen a 0).
     *
     * @return array<string, mixed>
     */
    private function zeldaHit(): array
    {
        return [
            'boxName' => 'Legend of Zelda: Breath of the Wild',
            'boxId' => '045496420079',
            'categoryFriendlyName' => 'Switch Juegos',
            'sellPrice' => 48,
            'exchangePriceCalculated' => 29,
            'cashPriceCalculated' => 21,
            'cashBuyPrice' => 0,
            'exchangePrice' => 0,
            'boxSaleAllowed' => 1,
            'boxBuyAllowed' => 1,
        ];
    }

    public function test_scanning_an_ean_of_an_owned_game_shows_it_is_owned_with_the_three_cex_prices(): void
    {
        Http::fake(['search.webuy.io/*' => Http::response(['hits' => [$this->zeldaHit()]], 200)]);
        $user = User::factory()->create();
        Game::factory()->for($user)->create(['title' => 'Zelda BOTW', 'ean' => '045496420079']);

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => '045496420079']));

        $response->assertOk();
        $response->assertSee('Lo tienes en tu colección');
        $response->assertSee('Venta en tienda');
        $response->assertSee('48,00 €');
        $response->assertSee('Compra en vale');
        $response->assertSee('29,00 €');
        $response->assertSee('Compra en efectivo');
        $response->assertSee('21,00 €');
    }

    public function test_scanning_an_ean13_with_a_leading_zero_still_finds_the_upc_in_cex_and_the_owned_game(): void
    {
        // CEX y la colección guardan el UPC de 12 dígitos; el escáner lo lee
        // como EAN-13 con un 0 delante, que CEX no encuentra.
        Http::fake(function ($request) {
            $hits = str_contains($request->body(), '045496420079') && ! str_contains($request->body(), '0045496420079')
                ? [$this->zeldaHit()]
                : [];

            return Http::response(['hits' => $hits], 200);
        });
        $user = User::factory()->create();
        Game::factory()->for($user)->create(['title' => 'Zelda BOTW', 'ean' => '045496420079']);

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => '0045496420079']));

        $response->assertOk();
        $response->assertSee('Lo tienes en tu colección');
        $response->assertSee('48,00 €');
    }

    public function test_scanning_an_owned_ean_cex_does_not_know_falls_back_to_the_owned_title_for_prices(): void
    {
        Http::fake(function ($request) {
            $hits = str_contains($request->body(), 'Zelda') ? [$this->zeldaHit()] : [];

            return Http::response(['hits' => $hits], 200);
        });
        $user = User::factory()->create();
        Game::factory()->for($user)->create(['title' => 'Zelda Breath of the Wild', 'ean' => '9999999999999']);

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => '9999999999999']));

        $response->assertOk();
        $response->assertSee('Lo tienes en tu colección');
        $response->assertSee('48,00 €');
    }

    public function test_scanning_an_ean_finds_a_game_added_without_ean_by_similar_title(): void
    {
        Http::fake(['search.webuy.io/*' => Http::response(['hits' => [$this->zeldaHit()]], 200)]);
        $user = User::factory()->create();
        $game = Game::factory()->for($user)->create(['title' => 'ZELDA BREATH OF THE WILD', 'ean' => null]);
        Game::factory()->for($user)->create(['title' => 'Hollow Knight', 'ean' => null]);

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => '045496420079']));

        $response->assertOk();
        $response->assertSee('Posible coincidencia por título');
        $response->assertSee(route('web.games.show', $game->id), false);
        $response->assertDontSee('Hollow Knight');
        $response->assertSee('48,00 €');
    }

    public function test_scanning_another_regions_ean_finds_the_owned_copy_by_title_and_shows_its_region(): void
    {
        // El EAN escaneado es el de la edición PAL-UK; la copia que se tiene
        // es la PAL-DE, con otro EAN: solo se puede reconocer por título.
        Http::fake(['search.webuy.io/*' => Http::response(['hits' => [$this->zeldaHit()]], 200)]);
        $user = User::factory()->create();
        Game::factory()->for($user)->create([
            'title' => 'Zelda Breath of the Wild',
            'ean' => '0045496420123',
            'region' => 'PAL-DE',
        ]);

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => '045496420079']));

        $response->assertSee('Posible coincidencia por título');
        $response->assertSee('PAL-DE');
        $response->assertSee('EAN 0045496420123');
    }

    public function test_scanning_an_ean_not_in_the_collection_says_so_and_still_shows_prices(): void
    {
        Http::fake(['search.webuy.io/*' => Http::response(['hits' => [$this->zeldaHit()]], 200)]);
        $user = User::factory()->create();
        Game::factory()->for($user)->create(['title' => 'Hollow Knight', 'ean' => null]);

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => '045496420079']));

        $response->assertOk();
        $response->assertSee('No lo tienes en tu colección');
        $response->assertDontSee('Posible coincidencia por título');
        $response->assertSee('48,00 €');
    }

    public function test_scan_card_offers_to_add_the_game_with_cex_data_and_no_duplicate_suggestions(): void
    {
        Http::fake(['search.webuy.io/*' => Http::response(['hits' => [$this->zeldaHit()]], 200)]);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => '045496420079']));

        $response->assertOk();
        $response->assertSee('No lo tienes en tu colección');
        $response->assertSee('Dar de alta');
        $response->assertSee(e(route('web.games.create', ['title' => 'Legend of Zelda: Breath of the Wild', 'ean' => '045496420079'])), false);
        $response->assertDontSee('Sugerencias de CEX');
        $response->assertDontSee('a mano');
        $response->assertDontSee('js-cex-result', false);
    }

    public function test_scan_card_of_an_owned_game_offers_adding_another_copy(): void
    {
        Http::fake(['search.webuy.io/*' => Http::response(['hits' => [$this->zeldaHit()]], 200)]);
        $user = User::factory()->create();
        Game::factory()->for($user)->create(['title' => 'Zelda BOTW', 'ean' => '045496420079']);

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => '045496420079']));

        $response->assertSee('Lo tienes en tu colección');
        $response->assertSee('Dar de alta otra copia');
        $response->assertDontSee('Sugerencias de CEX');
    }

    public function test_quick_search_matches_several_words_in_any_order_not_only_the_exact_phrase(): void
    {
        Http::fake(['search.webuy.io/*' => Http::response(['hits' => []], 200)]);
        $user = User::factory()->create();
        Game::factory()->for($user)->create(['title' => 'The Legend of Zelda: Breath of the Wild']);
        Game::factory()->for($user)->create(['title' => 'Hollow Knight']);

        foreach (['zelda wild', 'WILD   zelda', 'breath legend'] as $q) {
            $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => $q]));
            $response->assertSee('Breath of the Wild');
            $response->assertDontSee('Hollow Knight');
        }

        $this->actingAs($user)->get(route('web.search.quick', ['q' => 'zelda knight']))
            ->assertDontSee('Breath of the Wild')
            ->assertDontSee('Hollow Knight');
    }

    public function test_collection_search_matches_several_words_in_any_order(): void
    {
        $user = User::factory()->create();
        Game::factory()->for($user)->create(['title' => 'The Legend of Zelda: Breath of the Wild']);
        Game::factory()->for($user)->create(['title' => 'Hollow Knight']);

        $this->actingAs($user)->get(route('web.games.index', ['q' => 'wild zelda']))
            ->assertSee('Breath of the Wild')
            ->assertDontSee('Hollow Knight');
    }

    public function test_scan_title_match_ignores_wishlist_games(): void
    {
        Http::fake(['search.webuy.io/*' => Http::response(['hits' => [$this->zeldaHit()]], 200)]);
        $user = User::factory()->create();
        Game::factory()->for($user)->create(['title' => 'ZELDA BREATH OF THE WILD', 'ean' => null, 'status' => 'wishlist']);

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => '045496420079']));

        $response->assertSee('No lo tienes en tu colección');
    }

    public function test_scan_shows_a_dash_for_prices_cex_does_not_offer(): void
    {
        $hit = $this->zeldaHit();
        $hit['boxBuyAllowed'] = 0;
        Http::fake(['search.webuy.io/*' => Http::response(['hits' => [$hit]], 200)]);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => '045496420079']));

        $response->assertSee('48,00 €');
        $response->assertDontSee('29,00 €');
        $response->assertDontSee('21,00 €');
    }

    public function test_a_text_search_does_not_show_the_scan_card(): void
    {
        Http::fake(['search.webuy.io/*' => Http::response(['hits' => [$this->zeldaHit()]], 200)]);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('web.search.quick', ['q' => 'Zelda']));

        $response->assertDontSee('Venta en tienda');
        $response->assertDontSee('No lo tienes en tu colección');
    }
}
