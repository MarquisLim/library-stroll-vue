<?php

namespace App\Services\AiService;

use GdImage;
use InvalidArgumentException;
use RuntimeException;

final class VisionImageInput
{
    public const VERSION = 'oriented-jpeg-1024-v1';

    public function prepare(string $originalPath): array
    {
        $size = is_file($originalPath) ? filesize($originalPath) : false;
        if ($size === false || $size < 1 || $size > 32 * 1024 * 1024) {
            throw new InvalidArgumentException('Invalid Vision input size');
        }
        $bytes = file_get_contents($originalPath);
        $info = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
        if ($info === false || ! in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)
            || $info[0] * $info[1] > 40_000_000) {
            throw new InvalidArgumentException('Unsupported Vision input');
        }
        $image = @imagecreatefromstring($bytes);
        if (! $image) {
            throw new InvalidArgumentException('Corrupt Vision input');
        }
        // Read orientation from exactly the bytes being hashed and decoded.
        $exif = [];
        if ($info['mime'] === 'image/jpeg') {
            $stream = fopen('php://memory', 'w+b');
            fwrite($stream, $bytes);
            rewind($stream);
            $exif = @exif_read_data($stream, 'IFD0') ?: [];
            fclose($stream);
        }
        $orientation = (int) ($exif['Orientation'] ?? 1);
        $image = $this->orient($image, $orientation);
        $scale = min(1.0, 1024 / max(imagesx($image), imagesy($image)));
        $width = max(1, (int) round(imagesx($image) * $scale));
        $height = max(1, (int) round(imagesy($image) * $scale));
        $target = imagecreatetruecolor($width, $height);
        imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
        $stream = fopen('php://memory', 'w+b');
        $encoded = imagejpeg($target, $stream, 89);
        rewind($stream);
        $input = stream_get_contents($stream);
        fclose($stream);
        if (! $encoded || ! $input) {
            throw new RuntimeException('Cannot encode Vision input');
        }

        return ['bytes' => $input, 'original_sha256' => hash('sha256', $bytes), 'input_sha256' => hash('sha256', $input),
            'original_dimensions' => [$info[0], $info[1]], 'original_mime' => $info['mime'],
            'input_dimensions' => [$width, $height], 'orientation' => $orientation, 'preparation_version' => self::VERSION];
    }

    private function orient(GdImage $image, int $orientation): GdImage
    {
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }
        $angle = match ($orientation) {
            3 => 180, 5, 8 => 90, 6, 7 => 270, default => 0,
        };

        return $angle === 0 ? $image : imagerotate($image, $angle, 0);
    }
}
