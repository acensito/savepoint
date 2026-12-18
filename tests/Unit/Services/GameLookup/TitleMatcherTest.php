<?php

namespace Tests\Unit\Services\GameLookup;

use App\Services\GameLookup\TitleMatcher;
use PHPUnit\Framework\TestCase;

class TitleMatcherTest extends TestCase
{
    public function test_matches_the_same_game_written_differently(): void
    {
        $matcher = new TitleMatcher;

        $this->assertTrue($matcher->matches('ZELDA BREATH OF THE WILD', 'Legend of Zelda: Breath of the Wild'));
        $this->assertTrue($matcher->matches('Hollow Knight', 'hollow knight'));
        $this->assertTrue($matcher->matches('Pokémon Escarlata', 'Pokemon Escarlata'));
    }

    public function test_does_not_match_different_games(): void
    {
        $matcher = new TitleMatcher;

        $this->assertFalse($matcher->matches('Hollow Knight', 'Legend of Zelda: Breath of the Wild'));
        $this->assertFalse($matcher->matches('Super Mario Odyssey', 'Super Mario Party'));
    }

    public function test_a_single_significant_word_only_matches_an_exact_title(): void
    {
        $matcher = new TitleMatcher;

        $this->assertFalse($matcher->matches('Zelda', 'Zelda Breath of the Wild'));
        $this->assertTrue($matcher->matches('Celeste', 'CELESTE'));
    }
}
