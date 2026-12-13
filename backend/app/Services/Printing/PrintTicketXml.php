<?php

namespace App\Services\Printing;

use App\Support\SafeXml;
use DOMElement;
use InvalidArgumentException;

/**
 * Checks a Windows PrintTicket before DMS stores or sends it (docs/strategy/PRINTING.md, field print_ticket): at most 256 KB,
 * no DTD, root psf:PrintTicket in the Print Schema framework namespace, only Print Schema framework elements below it, at most
 * 4000 elements and 12 levels. Returns the document as UTF-8 XML, which is what the agent receives.
 */
final class PrintTicketXml
{
    public const FRAMEWORK = 'http://schemas.microsoft.com/windows/2003/08/printing/printschemaframework';
    public const MAX_BYTES = 262144;
    private const MAX_ELEMENTS = 4000;
    private const MAX_DEPTH = 12;
    private const ELEMENTS = ['PrintTicket', 'Feature', 'Option', 'ParameterInit', 'ParameterRef', 'Property', 'ScoredProperty', 'Value'];

    /**
     * @throws InvalidArgumentException with a plain message
     */
    public static function clean(string $xml): string
    {
        $doc = SafeXml::load($xml, self::MAX_BYTES, 'PrintTicket file');
        $root = $doc->documentElement;
        if ($root->localName !== 'PrintTicket' || $root->namespaceURI !== self::FRAMEWORK) {
            throw new InvalidArgumentException('This is not a Windows PrintTicket (the root must be psf:PrintTicket). Save one with Get-PrintConfiguration or read it from a PC.');
        }
        $count = 0;
        self::walk($root, 1, $count);
        $out = $doc->saveXML($doc->documentElement);
        if ($out === false || strlen($out) > self::MAX_BYTES) {
            throw new InvalidArgumentException('The PrintTicket file is too large.');
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'."\n".$out;
    }

    private static function walk(DOMElement $element, int $depth, int &$count): void
    {
        if ($depth > self::MAX_DEPTH || ++$count > self::MAX_ELEMENTS) {
            throw new InvalidArgumentException('The PrintTicket file is nested too deeply or has too many elements.');
        }
        if ($element->namespaceURI !== self::FRAMEWORK || ! in_array($element->localName, self::ELEMENTS, true)) {
            throw new InvalidArgumentException('The PrintTicket file contains an element that is not part of the Print Schema: "'.mb_substr((string) $element->nodeName, 0, 60).'".');
        }
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                self::walk($child, $depth + 1, $count);
            } elseif ($child->nodeType === XML_PI_NODE) {
                throw new InvalidArgumentException('The PrintTicket file contains a processing instruction, which is not allowed.');
            } elseif ($child->nodeType === XML_ENTITY_REF_NODE) {
                throw new InvalidArgumentException('The PrintTicket file contains a document type declaration, which is not allowed.');
            }
        }
    }
}
