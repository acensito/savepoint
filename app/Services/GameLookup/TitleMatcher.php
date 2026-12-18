<?php

namespace App\Services\GameLookup;

use Illuminate\Support\Str;

/**
 * Comparación difusa de títulos para reconocer que un juego de CEX
 * («Legend of Zelda: Breath of the Wild») es el mismo que uno de la
 * colección escrito a mano («ZELDA BREATH OF THE WILD»). Coincidencia
 * orientativa, no exacta: quien la usa tiene que presentarla como "posible
 * coincidencia" para que el usuario la confirme.
 */
class TitleMatcher
{
    /**
     * Palabras que no distinguen un juego de otro y que cada fuente escribe
     * distinto (con o sin artículo, "edition"/"edición"...).
     */
    private const STOPWORDS = [
        'the', 'of', 'a', 'an', 'and', 'y', 'de', 'del', 'la', 'el', 'los', 'las',
        'edition', 'edicion',
    ];

    /**
     * Mínimo de similitud (Jaccard sobre palabras significativas) para
     * considerar dos títulos el mismo juego.
     */
    private const THRESHOLD = 0.6;

    /**
     * Con una sola palabra significativa ("Zelda", "Sonic") casi cualquier
     * entrega encaja, así que no se compara por debajo de este mínimo.
     */
    private const MIN_TOKENS = 2;

    public function similarity(string $a, string $b): float
    {
        $tokensA = $this->tokens($a);
        $tokensB = $this->tokens($b);

        if (count($tokensA) < self::MIN_TOKENS || count($tokensB) < self::MIN_TOKENS) {
            return Str::lower(trim($a)) === Str::lower(trim($b)) ? 1.0 : 0.0;
        }

        $union = count(array_unique(array_merge($tokensA, $tokensB)));

        return $union === 0 ? 0.0 : count(array_intersect($tokensA, $tokensB)) / $union;
    }

    public function matches(string $a, string $b): bool
    {
        return $this->similarity($a, $b) >= self::THRESHOLD;
    }

    /**
     * @return array<int, string>
     */
    private function tokens(string $title): array
    {
        $normalized = preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($title))) ?? '';

        return array_values(array_unique(array_filter(
            explode(' ', trim($normalized)),
            fn (string $word) => $word !== '' && ! in_array($word, self::STOPWORDS, true),
        )));
    }
}
