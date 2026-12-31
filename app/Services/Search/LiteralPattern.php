<?php

namespace App\Services\Search;

final class LiteralPattern
{
    /** Bind the result to LIKE ? ESCAPE '!' so user input stays literal. */
    public static function contains(string $text): string
    {
        return '%'.strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }
}
