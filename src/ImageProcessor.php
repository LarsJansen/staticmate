<?php
declare(strict_types=1);

namespace StaticMate;

final class ImageProcessor
{
    public function __construct(private readonly int $maxBytes = 5242880, private readonly int $maxPixels = 24000000)
    {
        if ($maxBytes < 1 || $maxBytes > 20971520 || $maxPixels < 1 || $maxPixels > 80000000) {
            throw new Problem('Image byte or pixel limit is out of range.');
        }
    }

    public function normalize(string $bytes): array
    {
        if (!extension_loaded('gd') || !function_exists('getimagesizefromstring') || !function_exists('imagecreatefromstring')) {
            throw new Problem('Image uploads require the PHP GD extension.');
        }
        if ($bytes === '' || strlen($bytes) > $this->maxBytes) {
            throw new Problem("Image exceeds the $this->maxBytes compressed bytes limit.");
        }
        $info = @getimagesizefromstring($bytes);
        if (!is_array($info)) {
            if (strlen($bytes) < 32) {
                throw new Problem('Image is malformed or truncated.');
            }
            throw new Problem('Upload must be a JPEG, PNG or WebP image.');
        }
        $width = $info[0] ?? 0;
        $height = $info[1] ?? 0;
        $mime = $info['mime'] ?? '';
        $formats = [
            'image/jpeg' => ['jpg', 'imagejpeg'],
            'image/png' => ['png', 'imagepng'],
            'image/webp' => ['webp', 'imagewebp'],
        ];
        if (!isset($formats[$mime])) {
            throw new Problem('Upload must be a JPEG, PNG or WebP image.');
        }
        if (!is_int($width) || !is_int($height) || $width < 1 || $height < 1
            || $width > intdiv($this->maxPixels, $height)) {
            throw new Problem("Image exceeds the $this->maxPixels decoded pixels limit.");
        }
        [$extension, $encoder] = $formats[$mime];
        if (!function_exists($encoder)) {
            throw new Problem("PHP GD does not support encoding $mime images.");
        }
        $image = @imagecreatefromstring($bytes);
        if (!$image instanceof \GdImage) {
            throw new Problem('Image is malformed or could not be decoded safely.');
        }
        try {
            if ($mime === 'image/png' || $mime === 'image/webp') {
                imagealphablending($image, false);
                imagesavealpha($image, true);
            }
            ob_start();
            $ok = match ($mime) {
                'image/jpeg' => imagejpeg($image, null, 90),
                'image/png' => imagepng($image, null, 6),
                'image/webp' => imagewebp($image, null, 85),
            };
            $normalized = ob_get_clean();
            if (!$ok || !is_string($normalized) || $normalized === '' || strlen($normalized) > $this->maxBytes) {
                throw new Problem("Normalized image exceeds the $this->maxBytes compressed bytes limit.");
            }
        } finally {
            imagedestroy($image);
            if (ob_get_level() > 0 && !isset($normalized)) {
                ob_end_clean();
            }
        }
        return ['bytes' => $normalized, 'mime' => $mime, 'extension' => $extension, 'width' => $width,
            'height' => $height, 'size' => strlen($normalized), 'sha256' => hash('sha256', $normalized)];
    }
}
