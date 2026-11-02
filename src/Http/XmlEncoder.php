<?php
declare(strict_types=1);

namespace App\Http;

use XMLWriter;

// turns the same PHP array we send as JSON into XML, so both formats carry the same data:
//   {"id":1,"title":"Star Wars"}            -> <response><id>1</id><title>Star Wars</title></response>
//   {"data":[{"id":1},{"id":2}]}            -> <response><data><item><id>1</id></item>...</data></response>
//   {"posterUrl":null}                      -> <posterUrl nil="true"/>
final class XmlEncoder
{
    public static function encode(array $data, string $root = 'response'): string
    {
        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString('  ');
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement($root);
        self::writeArray($xml, $data, 'item');
        $xml->endElement();
        $xml->endDocument();

        return $xml->outputMemory();
    }

    private static function writeArray(XMLWriter $xml, array $data, string $itemName): void
    {
        // a JSON list [..] has no keys, so each entry gets the item name
        $isList = array_is_list($data);

        foreach ($data as $key => $value) {
            $name = $isList ? $itemName : self::elementName((string) $key);
            $xml->startElement($name);

            if (is_array($value)) {
                self::writeArray($xml, $value, self::itemNameFor($name));
            } elseif ($value === null) {
                $xml->writeAttribute('nil', 'true');
            } elseif (is_bool($value)) {
                $xml->text($value ? 'true' : 'false');
            } else {
                $xml->text((string) $value);
            }

            $xml->endElement();
        }
    }

    // what to call the entries of a list: "details" -> "detail", "data" -> "item"
    private static function itemNameFor(string $listName): string
    {
        if ($listName !== 'data' && strlen($listName) > 1 && str_ends_with($listName, 's')) {
            return substr($listName, 0, -1);
        }
        return 'item';
    }

    // XML element names can't contain spaces/symbols or start with a digit
    private static function elementName(string $key): string
    {
        $name = preg_replace('/[^A-Za-z0-9_.-]/', '_', $key);
        return ($name === '' || preg_match('/^[0-9.-]/', $name)) ? '_' . $name : $name;
    }
}
