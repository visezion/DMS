<?php

namespace App\Services\Uploads;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Stores user-supplied images (avatars, branding) OUTSIDE public/ with a generated name and a server-derived
 * extension, so an upload can never be served by a PHP-executing web root. Files are served by
 * UploadedAssetController at the same /uploads/{kind}/{file} URL the old public files used.
 */
class SecureUploadStore
{
    /** @var array<string,string> MIME type => extension. SVG is intentionally absent (script-capable). */
    public const IMAGE_TYPES = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/x-icon' => 'ico',
        'image/vnd.microsoft.icon' => 'ico',
    ];

    public const KINDS = ['avatars', 'branding'];

    public function storeImage(UploadedFile $file, string $kind, string $prefix, string $field = 'image'): string
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Unknown upload kind.');
        }

        $mime = strtolower((string) $file->getMimeType());
        $extension = self::IMAGE_TYPES[$mime] ?? null;
        if ($extension === null || $file->getSize() > 2 * 1024 * 1024) {
            throw ValidationException::withMessages([$field => 'Only PNG, JPEG, GIF, WebP or ICO images up to 2 MB are accepted.']);
        }

        $directory = $this->directory($kind);
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        $name = Str::slug($prefix).'-'.date('YmdHis').'-'.Str::lower(Str::random(16)).'.'.$extension;
        $file->move($directory, $name);

        return '/uploads/'.$kind.'/'.$name;
    }

    public function directory(string $kind): string
    {
        return storage_path('app'.DIRECTORY_SEPARATOR.'uploads'.DIRECTORY_SEPARATOR.$kind);
    }

    /**
     * @return array{path:string,content_type:string}|null
     */
    public function resolve(string $kind, string $file): ?array
    {
        if (! in_array($kind, self::KINDS, true) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,150}$/', $file) || str_contains($file, '..')) {
            return null;
        }

        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $contentType = array_search($extension, self::IMAGE_TYPES, true);
        if ($contentType === false) {
            return null;
        }

        $path = $this->directory($kind).DIRECTORY_SEPARATOR.$file;

        return is_file($path) ? ['path' => $path, 'content_type' => (string) $contentType] : null;
    }
}
