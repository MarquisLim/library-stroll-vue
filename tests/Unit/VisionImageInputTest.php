<?php

namespace Tests\Unit;

use App\Services\AiService\VisionImageInput;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class VisionImageInputTest extends TestCase
{
    public function test_jpeg_orientation_is_applied_before_scaling_and_bytes_are_stable(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'vision-original-');
        try {
            $image = imagecreatetruecolor(1300, 650);
            imagefill($image, 0, 0, imagecolorallocate($image, 40, 80, 120));
            imagejpeg($image, $path);
            $jpeg = file_get_contents($path);
            $tiff = "II".pack('vV', 42, 8).pack('v', 1).pack('vvVvvV', 274, 3, 1, 6, 0, 0);
            $exif = "Exif\x00\x00".$tiff;
            $original = substr($jpeg, 0, 2)."\xff\xe1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
            file_put_contents($path, $original);

            $normalizer = new VisionImageInput;
            $result = $normalizer->prepare($path);
            self::assertSame([1300, 650], $result['original_dimensions']);
            self::assertSame([512, 1024], $result['input_dimensions']);
            self::assertSame(6, $result['orientation']);
            self::assertSame(hash('sha256', $original), $result['original_sha256']);
            self::assertSame(hash('sha256', $result['bytes']), $result['input_sha256']);
            self::assertSame($result, $normalizer->prepare($path));
            self::assertSame($original, file_get_contents($path));
        } finally {
            unlink($path);
        }
    }

    public function test_invalid_image_is_rejected_before_a_model_can_be_called(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'vision-invalid-');
        try {
            file_put_contents($path, 'not an image');
            $this->expectException(InvalidArgumentException::class);
            (new VisionImageInput)->prepare($path);
        } finally {
            unlink($path);
        }
    }
}
