<?php

namespace App\Support;

use DOMDocument;
use InvalidArgumentException;

/**
 * Loads untrusted XML without network access or document type declarations (no external entities, no entity expansion).
 * UTF-16 with a byte order mark is converted to UTF-8 first; a UTF-8 byte order mark is dropped. The caller checks the root.
 */
final class SafeXml
{
    /**
     * @throws InvalidArgumentException with a plain message
     */
    public static function load(string $xml, int $maxBytes, string $what): DOMDocument
    {
        if ($xml === '' || strlen($xml) > $maxBytes) {
            throw new InvalidArgumentException('The '.$what.' must be between 1 byte and '.intdiv($maxBytes, 1024).' KB.');
        }
        if (str_starts_with($xml, "\xFF\xFE") || str_starts_with($xml, "\xFE\xFF")) {
            $xml = (string) mb_convert_encoding(substr($xml, 2), 'UTF-8', str_starts_with($xml, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
            $xml = (string) preg_replace('/^(<\?xml[^>]*encoding=)(["\'])[^"\']*\2/', '$1"UTF-8"', $xml, 1);
        } elseif (str_starts_with($xml, "\xEF\xBB\xBF")) {
            $xml = substr($xml, 3);
        }
        // A NUL byte means UTF-16/32 without a byte order mark (or binary): libxml would detect that encoding on its own and the
        // DOCTYPE check below would not see the declaration, so such input is refused.
        if (! mb_check_encoding($xml, 'UTF-8') || str_contains($xml, "\0")) {
            throw new InvalidArgumentException('The '.$what.' is not UTF-8 or UTF-16 text.');
        }
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw new InvalidArgumentException('The '.$what.' contains a document type declaration, which is not allowed.');
        }
        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $ok || $doc->documentElement === null) {
            throw new InvalidArgumentException('The '.$what.' is not valid XML.');
        }
        if ($doc->doctype !== null) {
            throw new InvalidArgumentException('The '.$what.' contains a document type declaration, which is not allowed.');
        }

        return $doc;
    }
}
