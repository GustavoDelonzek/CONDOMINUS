<?php

namespace App\Bot;

/**
 * A message from the resident, as the engine sees it.
 */
final class Input
{
    public readonly string $text;

    public function __construct(string $text)
    {
        $this->text = trim($text);
    }

    /** Lower case, for matching commands and yes/no answers. */
    public function normalized(): string
    {
        return mb_strtolower($this->text);
    }
}
