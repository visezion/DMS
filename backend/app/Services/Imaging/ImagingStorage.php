<?php

namespace App\Services\Imaging;

use Illuminate\Support\Facades\Storage;

/** Where Imaging files live below storage/app, and the checks that keep every path inside it. */
class ImagingStorage
{
    public function root(): string
    {
        return trim((string) config('imaging.storage_dir', 'imaging'), '/');
    }

    public function incoming(): string
    {
        return trim((string) config('imaging.incoming_dir', 'imaging/incoming'), '/');
    }

    /** Relative path (disk "local") of a new file: imaging/<kind>/<id>_<name>. */
    public function newPath(string $kind, string $id, string $fileName): string
    {
        return $this->root().'/'.$kind.'/'.$id.'_'.$fileName;
    }

    public function absolute(string $relative): string
    {
        return Storage::disk('local')->path($relative);
    }

    public function ensureDirectory(string $relative): void
    {
        $dir = dirname($this->absolute($relative));
        if (! is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
    }

    /** A file name safe to store and to show: letters, digits, dot, dash and underscore only. */
    public static function safeFileName(string $name, string $fallback = 'file.bin'): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $safe = trim((string) preg_replace('/[^0-9A-Za-z._-]+/', '-', $base), '-.');

        return $safe !== '' ? mb_substr($safe, 0, 120) : $fallback;
    }

    /**
     * A path an operator gives to register a file already copied to the server. It must sit inside the incoming folder, exist,
     * and must not climb out of it.
     */
    public function assertIncoming(string $relativePath): string
    {
        $relative = ltrim(str_replace('\\', '/', trim($relativePath)), '/');
        if (! str_starts_with($relative, $this->incoming().'/')) {
            $relative = $this->incoming().'/'.$relative;
        }
        if (str_contains($relative, '..') || str_contains($relative, "\0") || preg_match('#/\.#', $relative) === 1) {
            throw new ImagingException('The file must be inside storage/app/'.$this->incoming().'/.');
        }
        if (! Storage::disk('local')->exists($relative) || ! is_file($this->absolute($relative))) {
            throw new ImagingException('There is no file storage/app/'.$relative.' on the server.');
        }

        return $relative;
    }
}
