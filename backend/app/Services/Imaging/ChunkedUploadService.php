<?php

namespace App\Services\Imaging;

use App\Jobs\ProcessImagingFile;
use App\Models\Imaging\ImagingFile;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Receives multi-gigabyte files in resumable chunks: start (or resume) an upload, append chunks strictly in order (each one at most
 * imaging.chunk_bytes, so it passes a 100 MB proxy limit), and hand the complete file to the background hashing. Nothing about a
 * file is trusted from the client: its size, hash and contents are established by the server.
 */
class ChunkedUploadService
{
    /** @var array<string,list<string>> allowed extensions per kind */
    private const EXTENSIONS = [
        ImagingFile::KIND_IMAGE => ['wim'],
        ImagingFile::KIND_BOOT_WIM => ['wim'],
        ImagingFile::KIND_BOOT_SDI => ['sdi'],
        ImagingFile::KIND_DRIVER_PACK => ['zip'],
    ];

    /** @var array<string,int> per-kind size caps below the global maximum */
    private const KIND_MAX_BYTES = [
        ImagingFile::KIND_BOOT_WIM => 4 * 1024 * 1024 * 1024,
        ImagingFile::KIND_BOOT_SDI => 16 * 1024 * 1024,
        ImagingFile::KIND_DRIVER_PACK => 8 * 1024 * 1024 * 1024,
    ];

    public function __construct(private readonly ImagingStorage $storage, private readonly AuditLogger $audit)
    {
    }

    /** The chunk size, kept 1 MiB under PHP's post_max_size when that is lower (Laravel refuses larger request bodies). */
    public function chunkBytes(): int
    {
        $configured = max(1024 * 1024, (int) config('imaging.chunk_bytes', 64 * 1024 * 1024));
        $postMax = self::iniBytes((string) ini_get('post_max_size'));

        return $postMax > 0 ? max(1024 * 1024, min($configured, $postMax - 1024 * 1024)) : $configured;
    }

    /** "64M", "1G", "8388608" -> bytes; 0 means no limit. */
    public static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '0') {
            return 0;
        }
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /**
     * Starts an upload, or returns the unfinished upload of the same file by the same person so the browser can continue where it
     * stopped (matched by kind, name, size and the client's fingerprint of the first MiB).
     */
    public function start(string $kind, string $fileName, int $size, ?string $fingerprint, ?int $userId): ImagingFile
    {
        $name = $this->validateName($kind, $fileName);
        $this->validateSize($kind, $size);
        $fingerprint = $fingerprint !== null && preg_match('/^[0-9a-f]{64}$/', $fingerprint) === 1 ? $fingerprint : null;

        if ($fingerprint !== null) {
            $existing = ImagingFile::query()->where('status', ImagingFile::STATUS_UPLOADING)->where('kind', $kind)
                ->where('file_name', $name)->where('expected_bytes', $size)->where('client_fingerprint', $fingerprint)
                ->where('created_by', $userId)->latest()->first();
            if ($existing !== null && $this->repairLength($existing)) {
                return $existing;
            }
        }

        $id = (string) Str::orderedUuid();
        $relative = $this->storage->newPath($kind, $id, $name);
        $this->storage->ensureDirectory($relative);
        if (file_put_contents($this->storage->absolute($relative), '') === false) {
            throw new ImagingException('The server could not create the file. Check that storage/app/'.$this->storage->root().' is writable.', 500);
        }

        $file = ImagingFile::query()->create([
            'id' => $id,
            'kind' => $kind,
            'origin' => 'upload',
            'file_name' => $name,
            'storage_path' => $relative,
            'expected_bytes' => $size,
            'received_bytes' => 0,
            'client_fingerprint' => $fingerprint,
            'status' => ImagingFile::STATUS_UPLOADING,
            'chunk_size' => $this->chunkBytes(),
            'created_by' => $userId,
        ]);
        $this->audit->log('imaging.upload.started', 'imaging_file', $file->id, null, ['kind' => $kind, 'file_name' => $name, 'size' => $size], $userId);

        return $file;
    }

    /**
     * Appends one chunk read from $body. $start must equal the bytes already received (otherwise the caller gets the right offset
     * back with HTTP 409), and the chunk must not pass the announced size. Returns the file, hashing when the last chunk arrived.
     *
     * @param  resource  $body
     */
    public function append(ImagingFile $file, int $start, int $length, int $total, $body): ImagingFile
    {
        if ($file->status !== ImagingFile::STATUS_UPLOADING) {
            throw new ImagingException('This upload is already complete.', 409, (int) $file->received_bytes);
        }
        if ($total !== (int) $file->expected_bytes) {
            throw new ImagingException('The total size does not match the size announced when the upload started.', 422);
        }
        if ($start !== (int) $file->received_bytes) {
            throw new ImagingException('Continue at byte '.$file->received_bytes.'.', 409, (int) $file->received_bytes);
        }
        if ($length <= 0 || $length > $this->chunkBytes() || $start + $length > $total) {
            throw new ImagingException('A chunk must be between 1 byte and '.$this->chunkBytes().' bytes and must not pass the end of the file.', 422);
        }

        $path = $this->storage->absolute((string) $file->storage_path);
        $out = @fopen($path, 'cb');
        if ($out === false || ! flock($out, LOCK_EX)) {
            throw new ImagingException('The upload is busy or the file could not be opened. Try again.', 409, (int) $file->received_bytes);
        }
        try {
            // Re-read the offset under the lock: two requests for the same chunk must not both write.
            $file->refresh();
            if ($start !== (int) $file->received_bytes) {
                throw new ImagingException('Continue at byte '.$file->received_bytes.'.', 409, (int) $file->received_bytes);
            }
            ftruncate($out, $start); // drops a partial write left by an interrupted request
            fseek($out, $start);
            $written = stream_copy_to_stream($body, $out, $length + 1);
            fflush($out);
            if ($written !== $length) {
                ftruncate($out, $start);
                throw new ImagingException('The chunk was '.(int) $written.' bytes instead of '.$length.'. Send it again from byte '.$start.'.', 422, $start);
            }
            $file->forceFill(['received_bytes' => $start + $length])->save();
        } finally {
            flock($out, LOCK_UN);
            fclose($out);
        }

        if ((int) $file->received_bytes === (int) $file->expected_bytes) {
            $this->complete($file);
        }

        return $file->refresh();
    }

    /**
     * Starts the upload of a reference PC's capture (device-authenticated). The SHA-256 the runner computed is kept, and the file fails
     * its checks when the server's hash differs (a capture damaged on the way is never added to the library).
     */
    public function startCapture(string $fileName, int $size, string $expectedSha256, string $deviceId): ImagingFile
    {
        $name = $this->validateName(ImagingFile::KIND_IMAGE, $fileName);
        $this->validateSize(ImagingFile::KIND_IMAGE, $size);
        if (preg_match('/^[0-9a-f]{64}$/', $expectedSha256) !== 1) {
            throw new ImagingException('A SHA-256 of the capture is required.');
        }
        $id = (string) Str::orderedUuid();
        $relative = $this->storage->newPath(ImagingFile::KIND_IMAGE, $id, $name);
        $this->storage->ensureDirectory($relative);
        if (file_put_contents($this->storage->absolute($relative), '') === false) {
            throw new ImagingException('The server could not create the file.', 500);
        }

        return ImagingFile::query()->create([
            'id' => $id, 'kind' => ImagingFile::KIND_IMAGE, 'origin' => 'capture', 'file_name' => $name, 'storage_path' => $relative,
            'expected_bytes' => $size, 'received_bytes' => 0, 'client_fingerprint' => $expectedSha256,
            'status' => ImagingFile::STATUS_UPLOADING, 'chunk_size' => $this->chunkBytes(), 'captured_from_device_id' => $deviceId,
        ]);
    }

    /** Registers a file an operator already copied into storage/app/imaging/incoming. It is moved into the library and hashed. */
    public function registerExisting(string $kind, string $relativePath, ?int $userId): ImagingFile
    {
        $relative = $this->storage->assertIncoming($relativePath);
        $name = $this->validateName($kind, basename($relative));
        $size = (int) filesize($this->storage->absolute($relative));
        $this->validateSize($kind, $size);

        $id = (string) Str::orderedUuid();
        $target = $this->storage->newPath($kind, $id, $name);
        $this->storage->ensureDirectory($target);
        if (! @rename($this->storage->absolute($relative), $this->storage->absolute($target))) {
            throw new ImagingException('The file could not be moved into the library folder.', 500);
        }

        $file = ImagingFile::query()->create([
            'id' => $id, 'kind' => $kind, 'origin' => 'registered', 'file_name' => $name, 'storage_path' => $target,
            'expected_bytes' => $size, 'received_bytes' => $size, 'status' => ImagingFile::STATUS_UPLOADING,
            'chunk_size' => $this->chunkBytes(), 'created_by' => $userId,
        ]);
        $this->audit->log('imaging.file.registered', 'imaging_file', $file->id, null, ['kind' => $kind, 'file_name' => $name, 'size' => $size, 'from' => $relative], $userId);
        $this->complete($file);

        return $file->refresh();
    }

    /** Cancels an unfinished (or failed) upload and deletes what was received. */
    public function abort(ImagingFile $file, ?int $userId): void
    {
        if (! in_array($file->status, [ImagingFile::STATUS_UPLOADING, ImagingFile::STATUS_FAILED], true)) {
            throw new ImagingException('Only an unfinished or failed upload can be cancelled here.', 409);
        }
        $this->deleteStored($file);
        $this->audit->log('imaging.upload.cancelled', 'imaging_file', $file->id, ['file_name' => $file->file_name, 'received' => $file->received_bytes], null, $userId);
        $file->delete();
    }

    /** Deletes uploads nobody continued for imaging.abandon_after_hours. Returns how many. */
    public function sweepAbandoned(): int
    {
        $hours = max(1, (int) config('imaging.abandon_after_hours', 48));
        $count = 0;
        foreach (ImagingFile::query()->where('status', ImagingFile::STATUS_UPLOADING)->where('origin', 'upload')
            ->where('updated_at', '<', now()->subHours($hours))->get() as $file) {
            $this->deleteStored($file);
            $file->delete();
            $count++;
        }

        return $count;
    }

    public function deleteStored(ImagingFile $file): void
    {
        if ($file->storage_path !== null && Storage::disk('local')->exists($file->storage_path)) {
            Storage::disk('local')->delete($file->storage_path);
        }
    }

    private function complete(ImagingFile $file): void
    {
        $file->forceFill(['status' => ImagingFile::STATUS_HASHING, 'error' => null])->save();
        // With a real queue the hash starts at once; with the "sync" queue (small installs) the scheduled dms:imaging:process
        // picks it up within a minute, so a multi-gigabyte hash never runs inside the upload request.
        if (config('queue.default') !== 'sync') {
            ProcessImagingFile::dispatch($file->id);
        }
    }

    /** Makes the stored length match received_bytes (a crash may have left extra bytes); false when the file is gone. */
    private function repairLength(ImagingFile $file): bool
    {
        $path = $file->storage_path !== null ? $this->storage->absolute($file->storage_path) : null;
        if ($path === null || ! is_file($path)) {
            return false;
        }
        clearstatcache(true, $path);
        if (filesize($path) !== (int) $file->received_bytes) {
            $h = fopen($path, 'cb');
            if ($h === false) {
                return false;
            }
            ftruncate($h, (int) $file->received_bytes);
            fclose($h);
        }

        return true;
    }

    private function validateName(string $kind, string $fileName): string
    {
        if (! isset(self::EXTENSIONS[$kind])) {
            throw new ImagingException('Unknown file kind.');
        }
        $name = ImagingStorage::safeFileName($fileName);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (! in_array($extension, self::EXTENSIONS[$kind], true)) {
            throw new ImagingException('This needs a .'.implode(' or .', self::EXTENSIONS[$kind]).' file.');
        }

        return $name;
    }

    private function validateSize(string $kind, int $size): void
    {
        $max = min((int) config('imaging.max_file_bytes'), self::KIND_MAX_BYTES[$kind] ?? PHP_INT_MAX);
        if ($size <= 0 || $size > $max) {
            throw new ImagingException('The file must be between 1 byte and '.self::humanBytes($max).'.');
        }
    }

    public static function humanBytes(int $bytes): string
    {
        foreach (['TB' => 1 << 40, 'GB' => 1 << 30, 'MB' => 1 << 20, 'KB' => 1 << 10] as $unit => $factor) {
            if ($bytes >= $factor) {
                return rtrim(rtrim(number_format($bytes / $factor, 1), '0'), '.').' '.$unit;
            }
        }

        return $bytes.' bytes';
    }
}
