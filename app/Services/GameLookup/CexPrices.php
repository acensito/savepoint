<?php

namespace App\Services\GameLookup;

/**
 * Precios de un producto en CEX (webuy.com), en euros. Cada uno es null
 * cuando CEX no lo ofrece (p. ej. no compra ese título): no se confunde con
 * un 0, que no es un precio real.
 */
final class CexPrices
{
    public function __construct(
        /** Lo que cuesta comprarlo en tienda (sellPrice). */
        public readonly ?float $sell = null,
        /** Lo que dan por él a cambio de vale de compra (exchangePriceCalculated). */
        public readonly ?float $exchange = null,
        /** Lo que dan por él en efectivo (cashPriceCalculated). */
        public readonly ?float $cash = null,
    ) {}

    public function hasAny(): bool
    {
        return $this->sell !== null || $this->exchange !== null || $this->cash !== null;
    }
}
