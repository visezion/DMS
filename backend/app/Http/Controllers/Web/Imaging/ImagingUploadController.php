<?php

namespace App\Http\Controllers\Web\Imaging;

use App\Http\Controllers\Controller;
use App\Models\Imaging\ImagingFile;
use App\Services\Imaging\ChunkedUploadService;
use App\Services\Imaging\ImagingException;
use App\Services\Imaging\ImagingFileResponder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The browser side of resumable uploads (JSON): start or resume, send chunks in order with Content-Range, ask where to continue,
 * cancel. Also registering a file copied to the server by hand, and downloading a checked file (for a USB kit).
 */
class ImagingUploadController extends Controller
{
    public function start(Request $request, ChunkedUploadService $uploads): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'string', 'in:'.implode(',', ImagingFile::KINDS)],
            'file_name' => ['required', 'string', 'max:255'],
            'size_bytes' => ['required', 'integer', 'min:1'],
            'fingerprint' => ['nullable', 'string', 'size:64'],
        ]);
        try {
            $file = $uploads->start($data['kind'], $data['file_name'], (int) $data['size_bytes'], $data['fingerprint'] ?? null, $request->user()?->id);
        } catch (ImagingException $e) {
            return $this->error($e);
        }

        return response()->json($this->state($file) + ['chunk_bytes' => $uploads->chunkBytes()], 201);
    }

    public function show(ImagingFile $file): JsonResponse
    {
        return response()->json($this->state($file));
    }

    /** One chunk: raw body, header "Content-Range: bytes <start>-<end>/<total>". */
    public function append(Request $request, ImagingFile $file, ChunkedUploadService $uploads): JsonResponse
    {
        if ($file->created_by !== null && $file->created_by !== $request->user()?->id) {
            return response()->json(['message' => 'Only the person who started this upload can continue it.'], 403);
        }
        if (preg_match('/^bytes (\d+)-(\d+)\/(\d+)$/', (string) $request->header('Content-Range'), $m) !== 1 || (int) $m[2] < (int) $m[1]) {
            return response()->json(['message' => 'Send the chunk with a header "Content-Range: bytes <start>-<end>/<total>".'], 400);
        }
        $start = (int) $m[1];
        $length = (int) $m[2] - $start + 1;
        // A stream, not a string: a 64 MB chunk is copied to disk without being held in memory twice.
        $body = $request->getContent(true);
        if (! is_resource($body)) {
            return response()->json(['message' => 'The chunk could not be read.'], 400);
        }
        try {
            $file = $uploads->append($file, $start, $length, (int) $m[3], $body);
        } catch (ImagingException $e) {
            return $this->error($e);
        } finally {
            fclose($body);
        }

        return response()->json($this->state($file));
    }

    public function abort(Request $request, ImagingFile $file, ChunkedUploadService $uploads): JsonResponse|RedirectResponse
    {
        try {
            $uploads->abort($file, $request->user()?->id);
        } catch (ImagingException $e) {
            return $request->expectsJson() ? $this->error($e) : back()->withErrors(['imaging' => $e->getMessage()]);
        }

        return $request->expectsJson() ? response()->json(['deleted' => true]) : back()->with('status', 'Upload cancelled and deleted.');
    }

    public function register(Request $request, ChunkedUploadService $uploads): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'string', 'in:'.implode(',', ImagingFile::KINDS)],
            'path' => ['required', 'string', 'max:400'],
        ]);
        try {
            $file = $uploads->registerExisting($data['kind'], $data['path'], $request->user()?->id);
        } catch (ImagingException $e) {
            return back()->withInput()->withErrors(['imaging' => $e->getMessage()]);
        }

        return back()->with('status', '"'.$file->file_name.'" was moved into the library. DMS checks it now (a large image takes a minute or two); then you can use it.');
    }

    public function download(ImagingFile $file, ImagingFileResponder $responder): Response
    {
        try {
            return $responder->respond($file);
        } catch (ImagingException $e) {
            abort($e->status, $e->getMessage());
        }
    }

    /** @return array<string,mixed> */
    private function state(ImagingFile $file): array
    {
        return [
            'id' => $file->id,
            'kind' => $file->kind,
            'file_name' => $file->file_name,
            'status' => $file->status,
            'received_bytes' => (int) $file->received_bytes,
            'expected_bytes' => (int) $file->expected_bytes,
            'sha256' => $file->sha256,
            'error' => $file->error,
        ];
    }

    private function error(ImagingException $e): JsonResponse
    {
        return response()->json(array_filter(['message' => $e->getMessage(), 'offset' => $e->offset], fn ($v) => $v !== null), $e->status);
    }
}
