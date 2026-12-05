<?php

namespace App\Services\Imaging;

use App\Models\Imaging\ImagingFile;
use Illuminate\Support\Facades\Cache;
use Throwable;
use ZipArchive;

/**
 * Turns a complete upload into a usable file: computes the SHA-256 of the whole file and of every chunk (so downloads can resume
 * and verify piece by piece), then reads what it can from the contents (WIM images, boot signer, drivers in a pack). A file that
 * fails any check is marked failed with the reason and is never used.
 */
class ImagingFileProcessor
{
    public function __construct(
        private readonly ImagingStorage $storage,
        private readonly WimReader $wimReader,
        private readonly WimInspector $inspector,
    ) {
    }

    public function process(ImagingFile $file): ImagingFile
    {
        $lock = Cache::lock('imaging-file-'.$file->id, 3600);
        if (! $lock->get()) {
            return $file;
        }
        try {
            $file->refresh();
            if ($file->status !== ImagingFile::STATUS_HASHING) {
                return $file;
            }
            try {
                $path = $this->storage->absolute((string) $file->storage_path);
                clearstatcache(true, $path);
                if (! is_file($path) || filesize($path) !== (int) $file->expected_bytes) {
                    throw new ImagingException('The stored file is missing or does not have the expected size.');
                }
                [$sha256, $chunks] = $this->hash($path, (int) ($file->chunk_size ?: config('imaging.chunk_bytes')));
                if ($file->origin === 'capture' && $file->client_fingerprint !== null && ! hash_equals($file->client_fingerprint, $sha256)) {
                    throw new ImagingException('The capture arrived damaged: its SHA-256 differs from the one the PC computed.');
                }
                $metadata = $this->inspect($file, $path);
                $file->forceFill([
                    'sha256' => $sha256,
                    'chunk_size' => (int) ($file->chunk_size ?: config('imaging.chunk_bytes')),
                    'chunk_hashes' => $chunks,
                    'metadata' => $metadata,
                    'status' => ImagingFile::STATUS_READY,
                    'hashed_at' => now(),
                    'error' => null,
                ])->save();
            } catch (ImagingException $e) {
                $file->forceFill(['status' => ImagingFile::STATUS_FAILED, 'error' => mb_substr($e->getMessage(), 0, 500)])->save();
            } catch (Throwable $e) {
                report($e);
                $file->forceFill(['status' => ImagingFile::STATUS_FAILED, 'error' => 'The file could not be processed.'])->save();
            }

            if ($file->origin === 'capture') {
                // A reference PC's capture becomes a draft version of its image (or fails its deployment).
                try {
                    app(ImageCaptureService::class)->onCaptureFileProcessed($file);
                } catch (Throwable $e) {
                    report($e);
                }
            }

            return $file;
        } finally {
            $lock->release();
        }
    }

    /** @return array{0:string,1:list<string>} whole-file hash and one hash per chunk */
    private function hash(string $path, int $chunkBytes): array
    {
        $chunkBytes = max(1024 * 1024, $chunkBytes);
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new ImagingException('The stored file could not be read.');
        }
        $whole = hash_init('sha256');
        $chunks = [];
        try {
            while (! feof($handle)) {
                $chunk = hash_init('sha256');
                $remaining = $chunkBytes;
                $any = false;
                while ($remaining > 0 && ! feof($handle)) {
                    $buffer = fread($handle, min(1024 * 1024, $remaining));
                    if ($buffer === false || $buffer === '') {
                        break;
                    }
                    $any = true;
                    hash_update($whole, $buffer);
                    hash_update($chunk, $buffer);
                    $remaining -= strlen($buffer);
                }
                if ($any) {
                    $chunks[] = hash_final($chunk);
                }
            }
        } finally {
            fclose($handle);
        }

        return [hash_final($whole), $chunks];
    }

    /** @return array<string,mixed> */
    private function inspect(ImagingFile $file, string $path): array
    {
        return match ($file->kind) {
            ImagingFile::KIND_IMAGE => $this->inspectImage($path),
            ImagingFile::KIND_BOOT_WIM => $this->inspectBootWim($path),
            ImagingFile::KIND_BOOT_SDI => $this->inspectSdi($path),
            ImagingFile::KIND_DRIVER_PACK => $this->inspectDriverPack($path),
            default => [],
        };
    }

    /** @return array<string,mixed> */
    private function inspectImage(string $path): array
    {
        $wim = $this->wimReader->read($path);
        if ($wim['parts'] !== 1) {
            throw new ImagingException('Split WIM files (.swm) are not accepted. Upload the single, unsplit WIM.');
        }
        if ($wim['images'] === []) {
            throw new ImagingException('The WIM file contains no image.');
        }
        foreach ($wim['images'] as $i => $image) {
            if ($image['installation_type'] !== null && ! in_array(strtolower($image['installation_type']), ['client', 'server'], true)) {
                // WindowsPE and similar images are boot environments, not something to install on a PC.
                $wim['images'][$i]['not_installable'] = true;
            }
            $wim['images'][$i]['inspection'] = $this->inspector->inspect($path, (int) $image['index']);
        }
        $wim['inspected_with_wimlib'] = $this->inspector->available();

        return $wim;
    }

    /** @return array<string,mixed> */
    private function inspectBootWim(string $path): array
    {
        $wim = $this->wimReader->read($path);
        $first = $wim['images'][0] ?? null;
        if ($first === null) {
            throw new ImagingException('The boot WIM contains no image.');
        }
        if ($first['installation_type'] !== null && strtolower($first['installation_type']) !== 'windowspe') {
            throw new ImagingException('This is not a WinPE boot image (its installation type is '.$first['installation_type'].'). Upload the boot.wim that "dmsfreeze recovery build-winpe" produced.');
        }

        return $wim;
    }

    /** @return array<string,mixed> */
    private function inspectSdi(string $path): array
    {
        $head = (string) file_get_contents($path, false, null, 0, 8);
        if (! str_starts_with($head, '$SDI')) {
            throw new ImagingException('This is not a boot.sdi file (from the ADK folder Media\\Boot).');
        }

        return ['format' => 'sdi'];
    }

    /** @return array<string,mixed> */
    private function inspectDriverPack(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new ImagingException('The driver pack is not a readable zip file.');
        }
        try {
            $inf = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (str_contains($name, '..') || str_starts_with($name, '/') || preg_match('/^[A-Za-z]:/', $name) === 1) {
                    throw new ImagingException('The driver pack contains an unsafe path ('.mb_substr($name, 0, 80).').');
                }
                if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'inf') {
                    $inf++;
                }
            }
            if ($inf === 0) {
                throw new ImagingException('The driver pack contains no .inf driver file. Zip the extracted driver folders, not an installer.');
            }

            return ['files' => $zip->numFiles, 'inf_files' => $inf];
        } finally {
            $zip->close();
        }
    }
}
