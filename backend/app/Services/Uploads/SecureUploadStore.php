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

    /** Largest wallpaper picture (Settings > Branding): kept exactly as chosen, so a large photo keeps its full quality. */
    public const WALLPAPER_MAX_BYTES = 25 * 1024 * 1024;

    /** Largest side of a wallpaper picture in pixels (16K); bigger pictures cost every browser memory for nothing. */
    public const WALLPAPER_MAX_SIDE = 16384;

    /**
     * Stores the wallpaper picture of Settings > Branding (PNG, JPEG or WebP, at most 25 MB) under the branding kind and
     * returns its path and size in pixels. The file is kept exactly as uploaded, never re-encoded.
     *
     * @return array{path:string,width:int,height:int}
     */
    public function storeWallpaper(UploadedFile $file, string $field = 'wallpaper_file'): array
    {
        $message = 'Choose a PNG, JPEG or WebP picture of at most 25 MB.';
        $mime = strtolower((string) $file->getMimeType());
        $extension = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$mime] ?? null;
        if ($extension === null || $file->getSize() > self::WALLPAPER_MAX_BYTES) {
            throw ValidationException::withMessages([$field => $message]);
        }
        $info = @getimagesize((string) $file->getRealPath());
        $width = (int) ($info[0] ?? 0);
        $height = (int) ($info[1] ?? 0);
        if ($width < 1 || $height < 1 || max($width, $height) > self::WALLPAPER_MAX_SIDE) {
            throw ValidationException::withMessages([$field => $message]);
        }

        return ['path' => $this->storeImageAs($file, 'branding', 'wallpaper', $extension), 'width' => $width, 'height' => $height];
    }

    /** Deletes a picture this store kept under /uploads/branding/ (an older wallpaper); anything else is left alone. */
    public function deleteBranding(?string $path): void
    {
        $file = is_string($path) && str_starts_with($path, '/uploads/branding/') ? substr($path, strlen('/uploads/branding/')) : '';
        $found = $file !== '' ? $this->resolve('branding', $file) : null;
        if ($found !== null) {
            @unlink($found['path']);
        }
    }

    private function storeImageAs(UploadedFile $file, string $kind, string $prefix, string $extension): string
    {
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

    /** @var array<string,string> MIME type => extension for private (signed-in only) attachments. No HTML, SVG, scripts or archives. */
    public const ATTACHMENT_TYPES = [
        'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp',
        'application/pdf' => 'pdf', 'text/plain' => 'txt',
    ];

    /**
     * Stores a private attachment under storage/app/private/{kind} with a generated name and a server-derived extension.
     * It is never web-served from a public path; the owning controller streams it after an authorisation check.
     *
     * @return array{stored_name:string,mime:string,size:int}
     */
    public function storePrivateFile(UploadedFile $file, string $kind, string $field = 'file', int $maxBytes = 5 * 1024 * 1024): array
    {
        if (! preg_match('/^[a-z0-9-]{3,40}$/', $kind)) {
            throw new \InvalidArgumentException('Unknown upload kind.');
        }
        $mime = strtolower((string) $file->getMimeType());
        $extension = self::ATTACHMENT_TYPES[$mime] ?? null;
        if ($extension === null || $file->getSize() > $maxBytes) {
            throw ValidationException::withMessages([$field => 'Only PNG, JPEG, GIF, WebP, PDF or plain-text files up to '.intdiv($maxBytes, 1048576).' MB are accepted.']);
        }
        $directory = $this->privateDirectory($kind);
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
        $name = date('YmdHis').'-'.Str::lower(Str::random(24)).'.'.$extension;
        $size = (int) $file->getSize();
        $file->move($directory, $name);

        return ['stored_name' => $name, 'mime' => $mime, 'size' => $size];
    }

    public function privateDirectory(string $kind): string
    {
        return storage_path('app'.DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.$kind);
    }

    public function resolvePrivate(string $kind, string $storedName): ?string
    {
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,150}$/', $storedName) || str_contains($storedName, '..')) {
            return null;
        }
        $path = $this->privateDirectory($kind).DIRECTORY_SEPARATOR.$storedName;

        return is_file($path) ? $path : null;
    }
}
