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
     * Index of the chosen option, or null. Accepts, ignoring case and
     * accents: the position in the list; the whole name or an alias; or,
     * when only one option fits, a word of its name or the start of one
     * ("salão" or "festa" for "Salão de festas", "101" for "Bloco A - 101").
     * Pieces from the middle of a word do not count ("ent" picks nothing).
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

        if (ctype_digit($answer) && array_key_exists((int) $answer - 1, $labels)) {
            return (int) $answer - 1;
        }

        $names = array_map(Input::normalize(...), $labels);

        foreach ($names as $index => $name) {
            if ($answer === $name || in_array($answer, array_map(Input::normalize(...), $aliases[$index] ?? []), true)) {
                return $index;
            }
        }

        $matches = array_keys(array_filter($names, function (string $name) use ($answer) {
            if (str_starts_with($name, $answer) && mb_strlen($answer) >= 3) {
                return true;
            }

            foreach (preg_split('/[^a-z0-9]+/', $name, -1, PREG_SPLIT_NO_EMPTY) as $word) {
                if ($word === $answer || (mb_strlen($answer) >= 3 && str_starts_with($word, $answer))) {
                    return true;
                }
            }

            return false;
        }));

        return count($matches) === 1 ? $matches[0] : null;
    }
}
