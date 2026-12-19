<?php

namespace App\Bot;

/**
 * A numbered list of choices sent as text (#30): the resident answers with
 * the number or with (part of) the option's name. Real WhatsApp buttons
 * and lists wait for the Cloud API (#25).
 */
final class Options
{
    /**
     * @param  list<string>  $labels
     */
    public static function render(string $title, array $labels): string
    {
        $lines = [$title];
        foreach (array_values($labels) as $index => $label) {
            $lines[] = ($index + 1)." - {$label}";
        }

        return implode("\n", $lines);
    }

    /**
     * Index of the chosen option, or null. Accepts the number, the name or
     * an alias, ignoring case and accents, or a piece of a single name
     * ("salão" for "Salão de festas").
     *
     * @param  list<string>  $labels
     * @param  array<int, list<string>>  $aliases  extra words per option index
     */
    public static function pick(Input $input, array $labels, array $aliases = []): ?int
    {
        $answer = $input->normalized();
        if ($answer === '') {
            return null;
        }

        if (ctype_digit($answer)) {
            $index = (int) $answer - 1;

            return array_key_exists($index, $labels) ? $index : null;
        }

        $names = array_map(fn ($label) => Input::normalize($label), $labels);

        foreach ($names as $index => $name) {
            if ($answer === $name || in_array($answer, array_map(Input::normalize(...), $aliases[$index] ?? []), true)) {
                return $index;
            }
        }

        if (mb_strlen($answer) < 3) {
            return null;
        }

        $matches = array_keys(array_filter($names, fn ($name) => str_contains($name, $answer)));

        return count($matches) === 1 ? $matches[0] : null;
    }
}
