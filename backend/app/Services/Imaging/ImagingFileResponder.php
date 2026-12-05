<?php

namespace App\Services\Imaging;

use App\Models\Imaging\ImagingFile;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Sends a stored Imaging file. Behind nginx (imaging.x_accel_prefix set) PHP only authorizes and nginx streams the file, so a
 * 10 GB download never holds a PHP worker; otherwise PHP sends it with Range support, so an interrupted download resumes.
 * The caller has already checked who may download what.
 */
class ImagingFileResponder
{
    public function __construct(private readonly ImagingStorage $storage)
    {
    }

    public function respond(ImagingFile $file): Response
    {
        if (! $file->isReady() || $file->storage_path === null || ! is_file($this->storage->absolute($file->storage_path))) {
            throw new ImagingException('The file is not available.', 404);
        }

        $headers = [
            'X-Content-SHA256' => (string) $file->sha256,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];

        $prefix = trim((string) config('imaging.x_accel_prefix', ''));
        if ($prefix !== '') {
            $root = $this->storage->root().'/';
            $inner = str_starts_with($file->storage_path, $root) ? substr($file->storage_path, strlen($root)) : $file->storage_path;
            $disposition = (new ResponseHeaderBag())->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $file->file_name);

            return new Response('', 200, $headers + [
                'X-Accel-Redirect' => rtrim($prefix, '/').'/'.implode('/', array_map('rawurlencode', explode('/', $inner))),
                'X-Accel-Buffering' => 'no',
                'Content-Type' => 'application/octet-stream',
                'Content-Disposition' => $disposition,
            ]);
        }

        $response = new BinaryFileResponse($this->storage->absolute($file->storage_path), 200, $headers + ['Content-Type' => 'application/octet-stream'], false, ResponseHeaderBag::DISPOSITION_ATTACHMENT, false, true);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $file->file_name);
        $response->setEtag((string) $file->sha256);

        return $response;
    }
}
