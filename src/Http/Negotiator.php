<?php
declare(strict_types=1);

namespace App\Http;

// reads the Accept header and decides which format to answer in
// returns 'json', 'xml', 'yaml', or null when we can't produce anything the client accepts (-> 406)
final class Negotiator
{
    public const JSON = 'json';
    public const XML  = 'xml';
    public const YAML = 'yaml';

    // media type -> our format; wildcards mean "anything is fine", so we use JSON (the default)
    private const TYPES = [
        'application/json' => self::JSON,
        'application/xml'  => self::XML,
        'text/xml'         => self::XML,
        'application/yaml' => self::YAML,   // RFC 9512
        'text/yaml'        => self::YAML,   // older names some tools still send
        'application/x-yaml' => self::YAML,
        'application/*'    => self::JSON,
        '*/*'              => self::JSON,
    ];

    public static function pick(string $accept): ?string
    {
        // no Accept header: client takes anything, default to JSON
        if (trim($accept) === '') {
            return self::JSON;
        }

        // browsers (address bar) send "text/html,...,application/xml;q=0.9,*/*;q=0.8".
        // they would get XML by the rules below, so treat a browser as wanting JSON
        if (str_contains($accept, 'text/html')) {
            return self::JSON;
        }

        $best = null;
        $bestQ = 0.0;

        // e.g. "application/xml;q=0.9, application/json;q=0.5"
        foreach (explode(',', $accept) as $part) {
            $pieces = array_map('trim', explode(';', $part));
            $type = strtolower(array_shift($pieces));

            $q = 1.0;
            foreach ($pieces as $param) {
                if (str_starts_with($param, 'q=')) {
                    $q = (float) substr($param, 2);
                }
            }

            // q=0 means "never send me this"; keep the first type that has the highest q
            if ($q > 0 && isset(self::TYPES[$type]) && $q > $bestQ) {
                $best = self::TYPES[$type];
                $bestQ = $q;
            }
        }

        return $best;
    }

    public static function contentType(string $format): string
    {
        return match ($format) {
            self::XML => 'application/xml',
            self::YAML => 'application/yaml',
            default => 'application/json',
        };
    }

    // the response body in the chosen format, from the array a controller (or the ErrorHandler) built
    public static function encode(array $data, string $format): string
    {
        return match ($format) {
            self::XML => XmlEncoder::encode($data),
            self::YAML => YamlEncoder::encode($data),
            default => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        };
    }
}
