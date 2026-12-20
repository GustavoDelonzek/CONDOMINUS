<?php

namespace App\Bot;

use Illuminate\Support\Str;

/**
 * A message from the resident, as the engine sees it.
 */
final class Input
{
    public readonly string $text;

    /**
     * @param  string  $type  text, or the kind of media (image, audio, sticker...)
     * @param  ?string  $messageId  provider id of the message, to download its media (#11)
     */
    public function __construct(
        string $text,
        public readonly string $type = 'text',
        public readonly ?string $messageId = null,
    ) {
        $this->text = trim($text);
    }

    public function isText(): bool
    {
        return $this->type === 'text';
    }

    /** Lower case without accents, for matching commands and options. */
    public function normalized(): string
    {
        return self::normalize($this->text);
    }

    public static function normalize(string $text): string
    {
        return Str::lower(Str::ascii(trim($text)));
    }

    /**
     * A greeting or small talk alone ("oi", "Olá, bom dia!", "oi tudo
     * bem?"): the resident is saying hello, not answering (#86).
     */
    public function isGreeting(): bool
    {
        if (! $this->isText()) {
            return false;
        }

        $words = preg_split('/[^a-z0-9]+/', $this->normalized(), -1, PREG_SPLIT_NO_EMPTY);
        $text = ' '.implode(' ', $words).' ';

        // Opening words first, then only more of them or small talk.
        $opening = '(?:o+i+e*|ola+|opa+|eae|e ai|bom dia|boa tarde|boa noite|hello|hi)';
        $smallTalk = '(?:tudo bem|tudo bom|td bem|td bom|blz|beleza|como vai|tudo certo|pessoal|gente)';

        return $words !== []
            && preg_match("/^ {$opening}(?: (?:{$opening}|{$smallTalk}))* $/", $text) === 1;
    }

    /** What message_logs shows for it. */
    public function forLog(): string
    {
        if ($this->isText()) {
            return $this->text;
        }

        return "[{$this->type}]".($this->text !== '' ? " {$this->text}" : '');
    }
}
