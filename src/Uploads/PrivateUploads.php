<?php

namespace Brume\Uploads;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PrivateUploads
{
    public static function enabled(string $disk): bool
    {
        return in_array($disk, config('brume.uploads.private_disks', []), true);
    }

    private static function identity(): array
    {
        $guard = config('brume.auth.guard');

        return [config('brume.app'), $guard, Auth::guard($guard)->id()];
    }

    public static function url(string $disk, string $path): ?string
    {
        $identity = self::identity();
        if ($identity[2] === null || ! UploadArchiver::isSafePath($path)) {
            return null;
        }
        $ticket = Crypt::encryptString(json_encode(['brume.private.v1', $identity, $disk, $path, now()->addMinutes(10)->timestamp], JSON_THROW_ON_ERROR));

        return route('brume.uploads.download', ['ticket' => $ticket]);
    }

    public static function download(mixed $ticket): StreamedResponse
    {
        abort_unless(is_string($ticket) && strlen($ticket) <= 8192, 404);
        try {
            $payload = json_decode(Crypt::decryptString($ticket), true, 8, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            abort(404);
        }
        abort_unless(is_array($payload) && array_is_list($payload) && count($payload) === 5 && $payload[0] === 'brume.private.v1', 404);
        [, $identity, $disk, $path, $expires] = $payload;
        $user = Auth::guard(config('brume.auth.guard'))->user();
        abort_unless($user && $identity === self::identity() && $expires > now()->timestamp &&
            self::enabled($disk) && UploadArchiver::isSafePath($path) && ! str_starts_with($path, 'brume-tmp/') &&
            Gate::has('brume.download') && Gate::forUser($user)->allows('brume.download', [$disk, $path]), 404);
        $storage = Storage::disk($disk);
        abort_unless($storage->exists($path), 404);

        $image = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            default => null,
        };

        return $storage->response($path, basename($path), [
            'Content-Type' => $image ?? 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'", 'Cache-Control' => 'private, no-store',
        ], $image ? 'inline' : 'attachment');
    }

    /** Verify exactly the bytes being sent, even if a remote object changes during the request. */
    public static function read(TempUpload $row)
    {
        if (self::enabled($row->disk) && ! $row->sha256) {
            return false;
        }
        $source = Storage::disk($row->disk)->readStream($row->path);
        if (! is_resource($source) || ! $row->sha256) {
            return $source;
        }
        $buffer = tmpfile();
        try {
            if ($buffer && stream_copy_to_stream($source, $buffer, $row->size + 1) === $row->size) {
                rewind($buffer);
                $hash = hash_init('sha256');
                hash_update_stream($hash, $buffer);
                if (hash_equals($row->sha256, hash_final($hash))) {
                    rewind($buffer);

                    return $buffer;
                }
            }
            if ($buffer) {
                fclose($buffer);
            }

            return false;
        } finally {
            fclose($source);
        }
    }
}
