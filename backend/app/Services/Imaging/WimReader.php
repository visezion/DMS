<?php

namespace App\Services\Imaging;

/**
 * Reads what a WIM file says about itself without any external tool: the 208-byte header and the XML description that WIM files
 * keep uncompressed (image index, name, edition, build, architecture, the size once applied). Works the same on Linux and Windows.
 *
 * Layout (Microsoft WIM format): "MSWIM\0\0\0", header size, version, flags, chunk size, GUID, part number, total parts, image
 * count, then resource headers for the lookup table, the XML data, the boot metadata, the boot index and the integrity table.
 * A resource header is 7 bytes of stored size, 1 byte of flags, 8 bytes of offset and 8 bytes of original size.
 */
class WimReader
{
    private const MAGIC = "MSWIM\0\0\0";

    private const HEADER_BYTES = 208;

    private const MAX_XML_BYTES = 16 * 1024 * 1024;

    /** @var array<int,string> */
    private const ARCHITECTURES = [0 => 'x86', 5 => 'arm', 9 => 'amd64', 12 => 'arm64'];

    /**
     * @return array{parts:int,part:int,image_count:int,has_integrity:bool,images:list<array{index:int,name:string,description:?string,edition_id:?string,installation_type:?string,architecture:?string,build:?string,version:?string,languages:list<string>,expanded_bytes:int}>}
     */
    public function read(string $path): array
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new ImagingException('The file could not be opened.');
        }
        try {
            $header = fread($handle, self::HEADER_BYTES);
            if (! is_string($header) || strlen($header) < self::HEADER_BYTES || substr($header, 0, 8) !== self::MAGIC) {
                throw new ImagingException('This is not a WIM file (the "MSWIM" header is missing). Export an ESD with "dism /Export-Image ... /Compress:max" to get a WIM.');
            }
            $part = unpack('v', substr($header, 40, 2))[1];
            $parts = unpack('v', substr($header, 42, 2))[1];
            $imageCount = unpack('V', substr($header, 44, 4))[1];
            $xml = $this->resource(substr($header, 72, 24));
            $integrity = $this->resource(substr($header, 124, 24));

            if ($xml['original'] <= 0 || $xml['original'] > self::MAX_XML_BYTES) {
                throw new ImagingException('The WIM file has no readable description (XML data).');
            }
            if (fseek($handle, $xml['offset']) !== 0) {
                throw new ImagingException('The WIM file is truncated (the description is past its end).');
            }
            $raw = fread($handle, $xml['original']);
            if (! is_string($raw) || strlen($raw) !== $xml['original']) {
                throw new ImagingException('The WIM file is truncated (the description is incomplete).');
            }
        } finally {
            fclose($handle);
        }

        return [
            'parts' => (int) $parts,
            'part' => (int) $part,
            'image_count' => (int) $imageCount,
            'has_integrity' => $integrity['original'] > 0,
            'images' => $this->images($raw),
        ];
    }

    /** @return array{offset:int,original:int} */
    private function resource(string $bytes): array
    {
        // Offset and original size are 64-bit little-endian; PHP integers are 64-bit on every supported server.
        return ['offset' => unpack('P', substr($bytes, 8, 8))[1], 'original' => unpack('P', substr($bytes, 16, 8))[1]];
    }

    /** @return list<array<string,mixed>> */
    private function images(string $raw): array
    {
        if (str_starts_with($raw, "\xFF\xFE")) {
            $raw = substr($raw, 2);
        }
        $text = mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE');
        $text = trim((string) preg_replace('/^\x{FEFF}/u', '', $text));
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $text) === 1) {
            throw new ImagingException('The WIM description contains a document type declaration, which is not allowed.');
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $doc = simplexml_load_string($text, \SimpleXMLElement::class, LIBXML_NONET);
        } finally {
            libxml_use_internal_errors($previous);
        }
        if ($doc === false || $doc->getName() !== 'WIM') {
            throw new ImagingException('The WIM description could not be read.');
        }

        $images = [];
        foreach ($doc->IMAGE as $image) {
            $windows = $image->WINDOWS;
            $version = $windows->VERSION ?? null;
            $build = $version !== null && (string) $version->BUILD !== ''
                ? ((string) $version->MAJOR).'.'.((string) $version->MINOR).'.'.((string) $version->BUILD).((string) $version->SPBUILD !== '' ? '.'.((string) $version->SPBUILD) : '')
                : null;
            $arch = (string) ($windows->ARCH ?? '');
            $languages = [];
            foreach ($windows->LANGUAGES->LANGUAGE ?? [] as $language) {
                $languages[] = mb_substr((string) $language, 0, 20);
            }

            $images[] = [
                'index' => (int) $image['INDEX'],
                'name' => mb_substr(trim((string) $image->NAME), 0, 200),
                'description' => ($d = trim((string) $image->DESCRIPTION)) !== '' ? mb_substr($d, 0, 300) : null,
                'edition_id' => ($e = trim((string) ($windows->EDITIONID ?? ''))) !== '' ? mb_substr($e, 0, 80) : null,
                'installation_type' => ($t = trim((string) ($windows->INSTALLATIONTYPE ?? ''))) !== '' ? mb_substr($t, 0, 40) : null,
                'architecture' => $arch !== '' ? (self::ARCHITECTURES[(int) $arch] ?? 'unknown') : null,
                'build' => $build,
                'version' => $build !== null ? ((string) $version->MAJOR).'.'.((string) $version->MINOR) : null,
                'languages' => $languages,
                'expanded_bytes' => (int) (string) $image->TOTALBYTES,
            ];
        }

        return array_values(array_filter($images, fn (array $i) => $i['index'] > 0));
    }
}
