<?php

namespace App\Support;

use App\Models\PatronVerificationCapture;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class VerificationPhotoSaver
{
    /** Largest photo the kiosk may send, in bytes. */
    protected const MAX_IMAGE_BYTES = 3145728;

    /** Checks a photo sent by the browser. Returns bytes and extension, or null if it is not a real JPEG/PNG. */
    public static function decode(string $dataUrl): ?array
    {
        if (! preg_match('/^data:image\/(?:jpeg|jpg|png);base64,/', $dataUrl)) {
            return null;
        }

        $bytes = base64_decode(substr($dataUrl, strpos($dataUrl, ',') + 1), true);

        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_IMAGE_BYTES) {
            return null;
        }

        // The bytes must really be a JPEG or PNG, whatever the data URL claims.
        $info = @getimagesizefromstring($bytes);

        if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            return null;
        }

        return ['bytes' => $bytes, 'extension' => $info[2] === IMAGETYPE_PNG ? 'png' : 'jpg'];
    }

    /** Stores a decoded photo and its database row. Returns null if anything fails. */
    public static function save(array $patron, string $action, array $photo, bool $faceDetected): ?PatronVerificationCapture
    {
        $patronId = (string) ($patron['patron_id'] ?? '');
        $path = 'patron-verification-captures/verification-' . ($patronId !== '' ? $patronId : 'unknown')
            . '-' . now()->format('Ymd-His') . '-' . Str::random(6) . '.' . $photo['extension'];
        $disk = Storage::disk(config('kiosk.photo_disk'));

        try {
            if (! $disk->put($path, $photo['bytes'])) {
                return null;
            }

            return PatronVerificationCapture::create([
                'patron_id' => $patronId,
                'cardnumber' => $patron['cardnumber'] ?? null,
                'patron_name' => $patron['name'] ?? null,
                'action' => $action,
                'photo_path' => $path,
                'face_detected' => $faceDetected,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Could not save the verification photo: ' . $e->getMessage());
            try { $disk->delete($path); } catch (\Throwable $ignored) {}

            return null;
        }
    }

    /** Removes a photo that was saved but not used, for example when the cart had expired. */
    public static function discard(?PatronVerificationCapture $capture): void
    {
        if (! $capture) {
            return;
        }

        try {
            Storage::disk(config('kiosk.photo_disk'))->delete($capture->photo_path);
            $capture->delete();
        } catch (\Throwable $e) {
            Log::warning('Could not discard the verification photo: ' . $e->getMessage());
        }
    }
}