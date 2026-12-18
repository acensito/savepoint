<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Game;
use App\Services\GameLookup\GameLookupInterface;
use App\Services\GameLookup\GameLookupResult;
use App\Services\GameLookup\TitleMatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\View\View;

class SearchController extends Controller
{
    /**
     * La paleta de búsqueda rápida (Ctrl+K) solo necesita un puñado de
     * coincidencias para saltar directamente a un juego, no el listado
     * completo con paginación.
     */
    private const MAX_RESULTS = 8;

    /**
     * Por debajo de esta longitud no merece la pena consultar el catálogo
     * externo: recorta las primeras pulsaciones mientras el usuario todavía
     * está escribiendo un título (un EAN escaneado siempre la supera de
     * sobra, son 8+ dígitos).
     */
    private const MIN_EXTERNAL_QUERY_LENGTH = 3;

    /**
     * Con coincidencias locales ya a la vista, CEX pasa a ser un
     * complemento por si hay una entrega nueva que añadir (#108) — se
     * recorta a un par para no competir en espacio con el resultado
     * principal, que ya es útil de por sí.
     */
    private const MAX_EXTERNAL_SUGGESTIONS_WITH_LOCAL_MATCHES = 2;

    public function __construct(
        private readonly GameLookupInterface $gameLookup,
        private readonly TitleMatcher $titleMatcher,
    ) {}

    /**
     * Resultados en vivo para la búsqueda rápida (Ctrl+K): mismo criterio de
     * coincidencia que el buscador de la colección (título o EAN exacto),
     * acotado al usuario autenticado, y admite los mismos filtros
     * (plataforma/estado de juego) que el listado paginado. Devuelve
     * un fragmento Blade (no JSON) para poder reutilizar los mismos
     * componentes de carátula/chip/estrellas que el resto de la app.
     *
     * Cuando el juego no está en la colección, se ofrecen además sugerencias
     * de un catálogo externo (ver GameLookupInterface) para autorrellenar el
     * alta: es una ayuda opcional, nunca sustituye a "dar de alta a mano".
     */
    public function quick(Request $request): View
    {
        $query = trim((string) $request->input('q', ''));
        $platformId = (string) $request->input('platform_id', '');
        $playStatus = (string) $request->input('play_status', '');
        $hasFilters = $platformId !== '' || $playStatus !== '';

        // Un mismo producto circula con el código en varias longitudes (UPC-A
        // de 12 dígitos, EAN-13 con un 0 delante...) según lo que lea el
        // escáner o cómo se guardase; CEX solo lo encuentra con la suya.
        $isEan = ctype_digit($query) && strlen($query) >= 8;
        $codes = $isEan ? $this->barcodeVariants($query) : [$query];

        $games = ($query === '' && ! $hasFilters)
            ? collect()
            : Game::where('user_id', auth()->id())
                ->select(['id', 'title', 'cover', 'platform_id', 'rating', 'price_paid', 'status'])
                ->with([
                    'platform:id,name,label,bg_color,text_color,border_color,manufacturer_id',
                    'platform.manufacturer:id,bg_color,text_color,border_color',
                ])
                ->when($query !== '', fn ($q) => $q->where(function ($w) use ($query, $isEan, $codes) {
                    $w->search($query);
                    if ($isEan) {
                        $w->orWhereIn('ean', $codes);
                    }
                }))
                ->when($platformId !== '', fn ($q) => $q->where('platform_id', $platformId))
                ->when($playStatus !== '', fn ($q) => $q->where('play_status', $playStatus))
                // Ajuste "Excluir la wishlist" de Ajustes (ver
                // PanelController::updateSettings): desactivado por defecto,
                // así que por defecto sigue apareciendo como hasta ahora. Si
                // además la sección "Lista de deseos" está desactivada
                // (issue #32), se excluye igualmente aunque ese ajuste esté
                // en no: no tiene sentido ofrecer desde aquí una sección que
                // el propio sidebar ya no muestra.
                ->when(
                    auth()->user()->quick_search_exclude_wishlist || ! auth()->user()->section_wishlist_enabled,
                    fn ($q) => $q->where('status', '!=', 'wishlist')
                )
                ->orderBy('title')
                ->limit(self::MAX_RESULTS)
                ->get();

        // $isEan (calculado arriba): un código escaneado (o tecleado) que
        // parece un EAN/UPC real, para decidir qué campo del alta de juego
        // rellenar cuando no hay resultados: EAN si parece un código de
        // barras, título en cualquier otro caso.

        // Solo tiene sentido consultar CEX por texto: no hay forma de buscar
        // ahí "juegos de PS2 pendientes de jugar", solo título/EAN. Se
        // consulta siempre que haya texto suficiente, haya o no coincidencias
        // locales (#108: antes, tener "Resident Evil" y "Resident Evil 2" ya
        // en la colección dejaba sin sugerencias de CEX al buscar para dar de
        // alta "Resident Evil 3").
        $externalResults = [];
        if ($query !== '' && mb_strlen($query) >= self::MIN_EXTERNAL_QUERY_LENGTH) {
            foreach ($codes as $code) {
                $externalResults = $this->gameLookup->search($code);
                if ($externalResults !== []) {
                    break;
                }
            }
        }

        // Escaneo de un EAN: la ficha de precios sale del resultado de CEX que
        // corresponde a ese código (antes de que el filtro de más abajo
        // descarte los títulos ya poseídos, que es justo el caso que
        // interesa aquí). Si no hay ninguno con ese EAN exacto, el primero
        // es lo más parecido que CEX ha devuelto para el código.
        $scanMatch = $isEan
            ? (collect($externalResults)->first(fn (GameLookupResult $r) => in_array($r->ean, $codes, true)) ?? ($externalResults[0] ?? null))
            : null;

        // CEX no conoce ese código pero el juego sí está en la colección: se
        // busca por su título para poder enseñar igualmente los precios.
        if ($isEan && $scanMatch === null && $games->isNotEmpty()) {
            $ownedTitle = $games->first()->title;
            $scanMatch = collect($this->gameLookup->search($ownedTitle))
                ->first(fn (GameLookupResult $r) => $this->titleMatcher->matches($ownedTitle, $r->title));
        }

        // El EAN cambia según la región/edición (PAL-ES, PAL-DE, PAL-UK...) y
        // muchas altas ni lo llevan (CSV, alta rápida): un escaneo puede no
        // encontrar por código un juego que sí se tiene. Si no hay
        // coincidencia exacta, se busca por título parecido al que CEX da
        // para ese EAN. Solo son "posibles" coincidencias: la vista enseña la
        // región de cada copia para que el usuario confirme si es la misma.
        $titleMatches = ($isEan && $games->isEmpty() && $scanMatch !== null)
            ? $this->possibleTitleMatches($scanMatch->title)
            : collect();

        if ($games->isNotEmpty() && ! empty($externalResults)) {
            // Con coincidencias locales, CEX es solo un complemento: se
            // descartan las sugerencias que ya son un título que el usuario
            // tiene (no tiene sentido "sugerir añadir" algo ya poseído) y se
            // recorta a un par para no competir en espacio con el resultado
            // principal.
            $ownedTitles = $games->pluck('title')
                ->map(fn (string $title) => Str::lower($title))
                ->all();

            $externalResults = collect($externalResults)
                ->reject(fn (GameLookupResult $result) => in_array(Str::lower($result->title), $ownedTitles, true))
                ->take(self::MAX_EXTERNAL_SUGGESTIONS_WITH_LOCAL_MATCHES)
                ->values()
                ->all();
        }

        // Enlace a la colección paginada con la misma búsqueda/filtros ya
        // aplicados, para cuando el resultado se queda corto en el modal
        // (limitado a MAX_RESULTS, sin orden ni paginación).
        $viewAllUrl = route('web.games.index', array_filter([
            'q' => $query ?: null,
            'platform_id' => $platformId ?: null,
            'play_status' => $playStatus ?: null,
        ]));

        return view('games._quick-search-results', compact(
            'games', 'query', 'isEan', 'externalResults', 'hasFilters', 'viewAllUrl', 'scanMatch', 'titleMatches',
        ));
    }

    /**
     * Longitudes con las que puede aparecer el mismo código de barras
     * (8, 12 o 13 dígitos, rellenando con ceros por la izquierda), el
     * original primero.
     *
     * @return array<int, string>
     */
    private function barcodeVariants(string $code): array
    {
        $stripped = ltrim($code, '0');
        $variants = [$code];

        if ($stripped !== '') {
            foreach ([8, 12, 13] as $length) {
                if (strlen($stripped) <= $length) {
                    $variants[] = str_pad($stripped, $length, '0', STR_PAD_LEFT);
                }
            }
        }

        return array_values(array_unique($variants));
    }

    /**
     * Juegos de la colección (no de la lista de deseos) cuyo título se parece
     * al de CEX. Se compara en PHP, no en SQL: el filtro por similitud de
     * texto de Postgres (pg_trgm) no existe en SQLite, que es lo que usan
     * los tests, y una colección de unos pocos miles de títulos no
     * justifica la complejidad.
     *
     * @return Collection<int, Game>
     */
    private function possibleTitleMatches(string $cexTitle): Collection
    {
        return Game::where('user_id', auth()->id())
            ->where('status', '!=', 'wishlist')
            ->select(['id', 'title', 'cover', 'platform_id', 'rating', 'price_paid', 'status', 'region', 'ean'])
            ->with([
                'platform:id,name,label,bg_color,text_color,border_color,manufacturer_id',
                'platform.manufacturer:id,bg_color,text_color,border_color',
            ])
            ->get()
            ->filter(fn (Game $game) => $this->titleMatcher->matches($game->title, $cexTitle))
            ->sortByDesc(fn (Game $game) => $this->titleMatcher->similarity($game->title, $cexTitle))
            ->take(self::MAX_RESULTS)
            ->values();
    }
}
