{{--
    Precios de CEX de un producto: venta en tienda, compra a cambio de vale y
    compra en efectivo (ver App\Services\GameLookup\CexPrices). Un precio a
    null se pinta como "—" (CEX no lo ofrece, p. ej. no compra ese título).
    "tiles" para la ficha del escaneo, "inline" para una línea compacta en las
    sugerencias.
--}}
@props(['prices', 'variant' => 'tiles'])

@php
    $format = fn (?float $value) => $value === null ? '—' : number_format($value, 2, ',', '.').' €';
    $items = [
        ['label' => 'Venta en tienda', 'short' => 'Tienda', 'value' => $prices?->sell, 'color' => 'text-slate-100'],
        ['label' => 'Compra en vale', 'short' => 'Vale', 'value' => $prices?->exchange, 'color' => 'text-emerald-400'],
        ['label' => 'Compra en efectivo', 'short' => 'Efectivo', 'value' => $prices?->cash, 'color' => 'text-emerald-400'],
    ];
@endphp

@if($variant === 'inline')
    <span {{ $attributes->merge(['class' => 'text-[11px] text-slate-500 tabular-nums']) }}>
        @foreach($items as $item)
            {{ $item['short'] }} <span class="{{ $item['value'] === null ? 'text-slate-600' : 'text-slate-300' }}">{{ $format($item['value']) }}</span>@if(! $loop->last) · @endif
        @endforeach
    </span>
@else
    <dl {{ $attributes->merge(['class' => 'grid grid-cols-3 gap-2']) }}>
        @foreach($items as $item)
            <div class="rounded-lg bg-slate-800/60 border border-slate-800 px-2 py-2 text-center">
                <dt class="text-[10px] uppercase tracking-wide text-slate-500">{{ $item['label'] }}</dt>
                <dd class="mt-1 text-sm font-semibold tabular-nums {{ $item['value'] === null ? 'text-slate-600' : $item['color'] }}">{{ $format($item['value']) }}</dd>
            </div>
        @endforeach
    </dl>
@endif
