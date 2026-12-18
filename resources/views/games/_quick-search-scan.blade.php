<!-- Ficha de un código de barras escaneado: qué producto es según CEX, si ya lo
     tienes en la colección (por EAN, o por un título parecido cuando el alta
     no llevaba EAN) y sus precios en CEX. Solo se pinta cuando la búsqueda es
     un EAN y CEX lo conoce (ver SearchController::quick). -->
@if($isEan && $scanMatch)
    <div class="px-4 pt-4 pb-3 border-b border-slate-800">
        <div class="flex items-start gap-3">
            @if($scanMatch->coverUrl)
                <img src="{{ $scanMatch->coverUrl }}" alt="" class="w-12 h-12 object-cover rounded-lg border border-slate-700 shrink-0">
            @endif
            <div class="flex-1 min-w-0">
                <div class="text-sm font-semibold text-slate-100">{{ $scanMatch->title }}</div>
                <div class="mt-0.5 flex items-center gap-2 text-xs text-slate-500">
                    @if($scanMatch->platform)
                        <span class="text-[10px] font-semibold uppercase tracking-wide text-indigo-400 bg-indigo-500/10 border border-indigo-500/20 rounded px-1.5 py-0.5">{{ $scanMatch->platform }}</span>
                    @endif
                    <span>EAN {{ $query }}</span>
                </div>

                @if($games->isNotEmpty())
                    <p class="mt-2 inline-flex items-center gap-1 text-xs font-semibold text-emerald-400">
                        <x-gicon name="check_circle" class="text-[14px]" /> Lo tienes en tu colección
                    </p>
                @elseif($titleMatches->isNotEmpty())
                    <p class="mt-2 inline-flex items-center gap-1 text-xs font-semibold text-amber-400">
                        <x-gicon name="info" class="text-[14px]" /> Posible coincidencia por título (puede ser otra región)
                    </p>
                @else
                    <p class="mt-2 inline-flex items-center gap-1 text-xs font-semibold text-slate-400">
                        <x-gicon name="add_circle" class="text-[14px]" /> No lo tienes en tu colección
                    </p>
                @endif
            </div>
        </div>

        @if($scanMatch->prices)
            <x-cex-prices :prices="$scanMatch->prices" class="mt-3" />
            <p class="mt-1.5 text-[10px] text-slate-600">Precios de CEX en este momento; pueden variar y no son una oferta.</p>
        @else
            <p class="mt-3 text-xs text-slate-500">CEX no muestra precios para este producto.</p>
        @endif

        {{-- Alta con los datos de CEX; con el código escaneado, no el de CEX,
             que puede ser el de otra región. Disponible también si ya lo
             tienes (otra copia/edición). --}}
        <a href="{{ route('web.games.create', array_filter(['title' => $scanMatch->title, 'ean' => $query, 'cover_url' => $scanMatch->coverUrl])) }}"
            class="mt-3 inline-flex items-center gap-1.5 {{ $games->isEmpty() ? 'bg-(--color-navbar) text-white hover:bg-(--color-navbar-hover)' : 'bg-slate-800 text-slate-200 hover:bg-slate-700' }} px-4 py-2 rounded-lg text-sm font-medium transition-colors">
            <x-gicon name="add_circle" class="text-[16px]" />
            {{ $games->isEmpty() ? 'Dar de alta' : 'Dar de alta otra copia' }}
        </a>

        @if($games->isEmpty() && $titleMatches->isNotEmpty())
            <ul class="mt-3 -mx-4 border-t border-slate-800 pt-1">
                @foreach($titleMatches as $game)
                    <li>
                        <a href="{{ route('web.games.show', $game->id) }}" class="flex items-center gap-3 px-4 py-2 hover:bg-slate-800 transition-colors">
                            <x-game-cover :game="$game" size="sm" />
                            <div class="flex-1 min-w-0">
                                <div class="text-sm font-medium text-slate-100 truncate">{{ $game->title }}</div>
                                <div class="mt-1 flex items-center gap-2">
                                    <x-platform-chip :platform="$game->platform" class="!px-1.5 !py-0.5 !text-[10px]" />
                                    <span class="text-[11px] text-slate-400">{{ $game->region ?? 'Región sin indicar' }}</span>
                                    @if($game->ean && $game->ean !== $query)
                                        <span class="text-[11px] text-slate-500">EAN {{ $game->ean }}</span>
                                    @endif
                                </div>
                            </div>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
@endif
