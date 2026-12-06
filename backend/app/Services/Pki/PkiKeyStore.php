<?php

namespace App\Services\Pki;

use Illuminate\Support\Facades\Crypt;
use RuntimeException;

/**
 * Private keys of the internal PKI. Same scheme as the signing/trust-root keys: `enc1:` + APP_KEY-encrypted PEM,
 * one file per key, directory 0700, files 0600. Callers pass a bare file name; paths are never taken from user input.
 */
class PkiKeyStore
{
    private const PREFIX = 'enc1:';

    public function directory(): string
    {
        $dir = config('dms.pki.dir');

        return is_string($dir) && trim($dir) !== '' ? rtrim($dir, '/\\') : storage_path('app/pki');
    }

    public function put(string $name, string $pem): string
    {
        $name = $this->safeName($name);
        $dir = $this->directory();
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Cannot create the PKI key directory.');
        }
        @chmod($dir, 0700);
        $path = $dir.DIRECTORY_SEPARATOR.$name;
        file_put_contents($path, self::PREFIX.Crypt::encryptString($pem), LOCK_EX);
        @chmod($path, 0600);

        return $name;
    }

    /** Null when the file is missing, not encrypted, or APP_KEY changed. */
    public function get(?string $name): ?string
    {
        if ($name === null || $name === '') {
            return null;
        }
        $path = $this->directory().DIRECTORY_SEPARATOR.$this->safeName($name);
        if (! is_file($path)) {
            return null;
        }
        $contents = trim((string) file_get_contents($path));
        if (! str_starts_with($contents, self::PREFIX)) {
            return null;
        }
        try {
            return Crypt::decryptString(substr($contents, strlen(self::PREFIX)));
        } catch (\Throwable) {
            return null;
        }
    }

    public function forget(?string $name): void
    {
        if ($name === null || $name === '') {
            return;
        }
        $path = $this->directory().DIRECTORY_SEPARATOR.$this->safeName($name);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function safeName(string $name): string
    {
        if (! preg_match('/^[A-Za-z0-9._-]{1,120}$/', $name) || str_contains($name, '..')) {
            throw new RuntimeException('Invalid key file name.');
        }

        return $name;
    }
}
