<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\Uploads\SecureUploadStore;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class UploadedAssetController extends Controller
{
    public function show(SecureUploadStore $store, string $kind, string $file): BinaryFileResponse
    {
        $resolved = $store->resolve($kind, $file);
        abort_if($resolved === null, 404);

        return response()->file($resolved['path'], [
            'Content-Type' => $resolved['content_type'],
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'none'; sandbox",
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }
}
