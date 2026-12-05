<?php

namespace Tests\Feature\Imaging\Concerns;

/** Small, valid WIM files for tests: the 208-byte header, filler resources and the UTF-16 XML description. */
trait BuildsWimFiles
{
    /**
     * @param  list<string>  $names  one Windows image per name
     */
    protected function wimBytes(array $names, int $parts = 1, string $installationType = 'Client', int $padding = 5000, int $arch = 9): string
    {
        $xml = '<WIM><TOTALBYTES>123</TOTALBYTES>';
        foreach ($names as $i => $name) {
            $xml .= '<IMAGE INDEX="'.($i + 1).'"><TOTALBYTES>21474836480</TOTALBYTES><WINDOWS><ARCH>'.$arch.'</ARCH><EDITIONID>Education</EDITIONID>'
                .'<INSTALLATIONTYPE>'.$installationType.'</INSTALLATIONTYPE><LANGUAGES><LANGUAGE>en-US</LANGUAGE></LANGUAGES>'
                .'<VERSION><MAJOR>10</MAJOR><MINOR>0</MINOR><BUILD>26100</BUILD><SPBUILD>1742</SPBUILD></VERSION></WINDOWS>'
                .'<NAME>'.htmlspecialchars($name).'</NAME><DESCRIPTION>'.htmlspecialchars($name).'</DESCRIPTION></IMAGE>';
        }
        $xml .= '</WIM>';
        $xmlBytes = "\xFF\xFE".mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');
        $filler = str_repeat("\x5A", $padding);
        $resource = fn (int $size, int $offset, int $original): string => substr(pack('P', $size), 0, 7)."\x00".pack('P', $offset).pack('P', $original);

        $header = "MSWIM\0\0\0".pack('V', 208).pack('V', 0x10D00).pack('V', 0).pack('V', 32768).str_repeat("\0", 16)
            .pack('v', 1).pack('v', $parts).pack('V', count($names))
            .str_repeat("\0", 24)
            .$resource(strlen($xmlBytes), 208 + strlen($filler), strlen($xmlBytes))
            .str_repeat("\0", 24)
            .pack('V', 0)
            .str_repeat("\0", 24)
            .str_repeat("\0", 60);

        return $header.$filler.$xmlBytes;
    }
}
