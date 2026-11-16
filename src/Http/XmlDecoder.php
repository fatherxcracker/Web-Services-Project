<?php
declare(strict_types=1);

namespace App\Http;

use App\Errors\ApiException;
use DOMDocument;
use DOMElement;
use DOMText;

// turns an XML request body into the same PHP array a JSON body gives, so the controllers don't change:
//   <request><title>Alien</title><releaseYear>1979</releaseYear></request>  -> ["title" => "Alien", "releaseYear" => 1979]
//   <posterUrl nil="true"/>                                                  -> ["posterUrl" => null]
//
// XML has no number type (everything is text), so only the fields the API stores as numbers become ints.
// Everything else stays text: a movie titled <title>1984</title> is still the string "1984".
//
// Safety:
//   - a DOCTYPE is refused, which blocks external entities (XXE) and entity bombs ("billion laughs")
//   - LIBXML_NONET: the parser never goes on the network
//   - a size limit, and only flat <field>value</field> elements (no nesting, no duplicates)
final class XmlDecoder
{
    public const MAX_BYTES = 65536; // 64 KB is far more than any movie, review or login needs

    private const INT_FIELDS = ['releaseYear', 'runtimeMinutes', 'rating', 'movieId'];

    public static function decode(string $xml): array
    {
        if (strlen($xml) > self::MAX_BYTES) {
            throw ApiException::badRequest('XML request body is too large (max 64 KB)');
        }
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw ApiException::badRequest('XML request body must not contain a DOCTYPE or entities');
        }

        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$ok || $doc->documentElement === null) {
            throw ApiException::badRequest('Request body is not valid XML');
        }

        // any root name works; the docs use <request>
        $data = [];
        foreach ($doc->documentElement->childNodes as $node) {
            if ($node instanceof DOMText) {
                if (trim($node->textContent) !== '') {
                    throw ApiException::badRequest('XML request body must only contain field elements, like <title>Alien</title>');
                }
                continue;
            }
            if (!$node instanceof DOMElement) {
                continue; // comments
            }

            $name = $node->nodeName;
            if (array_key_exists($name, $data)) {
                throw ApiException::badRequest("XML field <{$name}> appears more than once");
            }
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    throw ApiException::badRequest("XML field <{$name}> must hold plain text, not other elements");
                }
            }

            $data[$name] = self::value($name, $node);
        }

        return $data;
    }

    private static function value(string $name, DOMElement $node): string|int|null
    {
        if ($node->getAttribute('nil') === 'true') {
            return null;
        }

        $text = $node->textContent;

        // only known number fields, and only when the text really is a whole number;
        // anything else stays text so the controller's normal validation gives a 422
        if (in_array($name, self::INT_FIELDS, true) && preg_match('/^\s*-?\d{1,9}\s*$/', $text)) {
            return (int) trim($text);
        }

        return $text;
    }
}
