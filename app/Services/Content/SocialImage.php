<?php

namespace App\Services\Content;

use App\Models\Media;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Builds the image used when a story is shared on social media: a 1200×630 JPEG
 * (the size Facebook, WhatsApp, X and LinkedIn recommend), cropped to fill the
 * frame and compressed to stay well under WhatsApp's preview size limit.
 * WebP is deliberately not used because several platforms ignore it in link previews.
 */
class SocialImage
{
    public const WIDTH = 1200;

    public const HEIGHT = 630;

    private const QUALITY = 82;

    /**
     * Public URL of the share image, generating it on first use if it does not exist yet.
     * Returns null when the media is not a readable image (callers fall back to the site default).
     */
    public function url(Media $media): ?string
    {
        $path = $this->ensure($media);

        return $path ? Storage::disk($media->disk)->url($path) : null;
    }

    /**
     * Make sure the share image exists, creating it when missing. Returns its storage path.
     */
    public function ensure(Media $media): ?string
    {
        $disk = Storage::disk($media->disk);
        $existing = $media->variants['og'] ?? null;

        if ($existing && $disk->exists($existing)) {
            return $existing;
        }

        if (! $media->isImage() || ! $disk->exists($media->path)) {
            return null;
        }

        try {
            $source = @imagecreatefromstring($disk->get($media->path));
        } catch (Throwable) {
            $source = false;
        }

        if ($source === false) {
            Log::warning('SocialImage: unreadable image', ['media' => $media->id]);

            return null;
        }

        $path = pathinfo($media->path, PATHINFO_DIRNAME).'/variants/'.pathinfo($media->path, PATHINFO_FILENAME).'-og.jpg';
        $disk->put($path, $this->render($source), ['visibility' => 'public']);
        imagedestroy($source);

        $media->forceFill(['variants' => array_merge($media->variants ?? [], ['og' => $path])])->saveQuietly();

        return $path;
    }

    /**
     * Centre-crop the source to 1200:630 and encode it as a progressive JPEG.
     */
    private function render(\GdImage $source): string
    {
        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $targetRatio = self::WIDTH / self::HEIGHT;

        if ($sourceWidth / $sourceHeight > $targetRatio) {
            $cropHeight = $sourceHeight;
            $cropWidth = (int) round($sourceHeight * $targetRatio);
        } else {
            $cropWidth = $sourceWidth;
            $cropHeight = (int) round($sourceWidth / $targetRatio);
        }

        $cropX = (int) round(($sourceWidth - $cropWidth) / 2);
        $cropY = (int) round(($sourceHeight - $cropHeight) / 2);

        $canvas = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, $cropX, $cropY, self::WIDTH, self::HEIGHT, $cropWidth, $cropHeight);
        imageinterlace($canvas, true);

        ob_start();
        imagejpeg($canvas, null, self::QUALITY);
        $binary = (string) ob_get_clean();
        imagedestroy($canvas);

        return $binary;
    }
}
