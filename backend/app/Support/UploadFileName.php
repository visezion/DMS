<?php

namespace App\Support;


class UploadFileName
{
    public function safeUploadFileName(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $base = preg_replace('/[^A-Za-z0-9._-]+/', '_', $base) ?? 'upload.bin';
        $base = ltrim($base, '.');

        return $base !== '' ? substr($base, -120) : 'upload.bin';
    }
}
