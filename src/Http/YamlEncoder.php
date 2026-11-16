<?php
declare(strict_types=1);

namespace App\Http;

// turns the JSON array a controller built into YAML (application/yaml, RFC 9512)
// so the same data can be returned as JSON, XML or YAML.
//
// Rules, chosen so every value reads back exactly the same type:
// - objects become "key: value" lines, lists become "- item" lines, indented 2 spaces per level
// - strings are always double-quoted (json_encode gives valid YAML escapes), so text like
//   "yes", "null", "8.5" or "12:30" stays a string and never turns into a boolean, null or number
// - null -> null, true/false -> true/false, numbers as they are
// - empty list -> [], empty object -> {}
final class YamlEncoder
{
    public static function encode(array $data): string
    {
        return "---\n" . self::block($data, 0);
    }

    private static function block(array $data, int $level): string
    {
        if ($data === []) {
            return str_repeat('  ', $level) . "[]\n";
        }

        $pad = str_repeat('  ', $level);
        $out = '';

        if (array_is_list($data)) {
            foreach ($data as $item) {
                if (is_array($item) && $item !== []) {
                    // "- " then the item's first line on the same line, the rest indented under it
                    $inner = self::block($item, $level + 1);
                    $out .= $pad . '- ' . ltrim($inner);
                } else {
                    $out .= $pad . '- ' . self::scalar($item) . "\n";
                }
            }
            return $out;
        }

        foreach ($data as $key => $value) {
            $out .= $pad . self::key((string) $key) . ':';
            if (is_array($value) && $value !== []) {
                $out .= "\n" . self::block($value, $level + 1);
            } else {
                $out .= ' ' . self::scalar($value) . "\n";
            }
        }
        return $out;
    }

    // our keys are plain names (id, title, releaseYear...); anything else is quoted to be safe
    private static function key(string $key): string
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) ? $key : self::quote($key);
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            $value === true => 'true',
            $value === false => 'false',
            $value === [] => '[]',
            is_int($value) => (string) $value,
            is_float($value) => json_encode($value),
            default => self::quote((string) $value),
        };
    }

    private static function quote(string $text): string
    {
        return json_encode($text, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
