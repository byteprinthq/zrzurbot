<?php

declare(strict_types=1);

namespace ZrzurBot;

/** Text from the panel, a game or a person on its way into a chat. It never pings anybody, formats nothing and stays short. */
final class Text
{
    private const string GAP = "\u{200B}";

    /** A name or a short text inside a sentence. */
    public static function name(string $text, int $most = 60): string
    {
        $text = self::cut(trim((string) preg_replace('/\s+/u', ' ', self::clean($text))), $most);
        $text = (string) preg_replace('/([\\\\`*_~|>#\[\]()])/u', '\\\\$1', self::calm($text));

        return $text === '' ? '?' : $text;
    }

    /** For titles of cards: Zrzur shows them as they are, only :emoji: and the like would become something else. */
    public static function title(string $text, int $most = 100): string
    {
        return self::calm(self::label($text, $most));
    }

    /** For places that show plain text: buttons, choices, lists. */
    public static function label(string $text, int $most = 80): string
    {
        $text = self::cut(trim((string) preg_replace('/\s+/u', ' ', self::clean($text))), $most);

        return $text === '' ? '?' : $text;
    }

    /**
     * Lines of a console as a block of code. The newest lines stay when it is too long.
     *
     * @param  list<string>  $lines
     */
    public static function block(array $lines, int $most = 3500): string
    {
        $kept = [];
        $size = 0;
        foreach (array_reverse($lines) as $line) {
            $line = self::cut(rtrim(self::clean($line)), 300);
            // Three of them would end the block.
            $line = str_replace('`', '`'.self::GAP, self::calm($line));
            $size += mb_strlen($line) + 1;
            if ($size > $most) {
                break;
            }
            array_unshift($kept, $line);
        }

        return trim(implode('', $kept)) === '' ? '' : "```\n".implode("\n", $kept)."\n```";
    }

    /**
     * Lines of a console in parts that fit into one message, the newest part first. Nothing is lost between two parts.
     *
     * @param  list<string>  $lines
     * @return list<list<string>>
     */
    public static function parts(array $lines, int $each = 25, int $most = 3400): array
    {
        $parts = [];
        $part = [];
        $size = 0;
        foreach (array_reverse($lines) as $line) {
            // As block() counts them: cut to 300, and a mark after each quote.
            $long = min(300, mb_strlen($line)) + mb_substr_count($line, '`') + 8;
            if ($part !== [] && (count($part) === $each || $size + $long > $most)) {
                $parts[] = array_reverse($part);
                $part = [];
                $size = 0;
            }
            $part[] = $line;
            $size += $long;
        }
        if ($part !== []) {
            $parts[] = array_reverse($part);
        }

        return $parts;
    }

    /** Text somebody wrote for a message: it keeps its formatting, but mentions nobody. */
    public static function quiet(string $text): string
    {
        return (string) preg_replace(['/@(?=everyone|online|here)/u', '/<(?=[@%])/u'], ['@'.self::GAP, '<'.self::GAP], self::clean($text));
    }

    public static function cut(string $text, int $most): string
    {
        return mb_strlen($text) > $most ? rtrim(mb_substr($text, 0, $most - 1)).'…' : $text;
    }

    /** Without colours of a terminal, control characters and marks that turn the direction of the text around. */
    private static function clean(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = (string) preg_replace('/\x1B(?:\[[0-?]*[ -\/]*[@-~]|\][^\x07\x1B]*(?:\x07|\x1B\\\\)?|[@-Z\\\\-_])/u', '', $text);

        return (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F\x{80}-\x{9F}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', str_replace(["\r\n", "\r"], "\n", $text));
    }

    /** @everyone, <@id>, <%id>, <#id>, <t:…>, :emoji: and addresses become plain text. */
    private static function calm(string $text): string
    {
        return (string) preg_replace(['/@/u', '/<(?=[@%#:ta])/u', '/:(?=[0-9A-Z]{26}:)/u', '~://~u'], ['@'.self::GAP, '<'.self::GAP, ':'.self::GAP, ':'.self::GAP.'//'], $text);
    }
}
