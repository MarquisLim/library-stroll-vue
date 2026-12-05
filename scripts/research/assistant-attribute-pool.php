<?php

use App\Models\Artwork;
use App\Models\User;
use App\Services\Search\AssistantArtworkSearch;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error::class.' '.basename($error->getFile()).':'.$error->getLine().PHP_EOL);
    exit(1);
});
if (! app()->environment('local') || DB::getDriverName() !== 'mysql') {
    throw new RuntimeException('Expected isolated local MySQL');
}
DB::statement('SET SESSION TRANSACTION READ ONLY');
$data = json_decode(file_get_contents('/visual/key.local.json'), true, flags: JSON_THROW_ON_ERROR);
$queue = json_decode(file_get_contents('/visual/queue.json'), true, flags: JSON_THROW_ON_ERROR);
$user = User::query()->where('is_blocked', false)->whereNotNull('email_verified_at')->orderBy('id')->firstOrFail();
$ids = collect(array_column($data['assets'], 'artwork'))->unique();
$demo = Artwork::publiclyVisible()->where('is_demo', true)->whereKey($ids->all())->pluck('id');
if ($ids->diff($demo)->isNotEmpty()) {
    throw new RuntimeException('Unexpected artwork outside the public demo corpus');
}
$works = app(AssistantArtworkSearch::class)->visible($ids, $user)->keyBy('id');
$missing = [];
foreach ($data['assets'] as $asset => $entry) {
    if (! preg_match('/\A[0-9a-f]{16}\z/', $asset)) {
        throw new RuntimeException('Invalid asset reference');
    }
    $work = $works->get($entry['artwork']);
    $media = $work?->getFirstMedia('artworks');
    if (! $media) {
        $missing[] = $asset;
        continue;
    }
    $bytes = Storage::disk($media->disk)->get($media->getPathRelativeToRoot());
    if (! hash_equals($entry['sha256'], hash('sha256', $bytes))) {
        throw new RuntimeException('Original no longer matches its archived checksum');
    }
    try {
        $original = imagecreatefromstring($bytes);
    } catch (ErrorException) {
        $original = false;
    }
    if ($original === false) {
        $missing[] = $asset;
        continue;
    }
    $scale = min(1, 680 / max(imagesx($original), imagesy($original)));
    $image = imagescale($original, (int) round(imagesx($original) * $scale), (int) round(imagesy($original) * $scale), IMG_BICUBIC_FIXED);
    imagejpeg($image, '/visual/images/'.$asset.'.jpg', 91);
    unset($image, $original, $bytes);
}
$w = 270;
$h = 234;
foreach ($queue['prioritize_unjudged'] as $case => $pairs) {
    foreach (array_chunk($pairs, 12) as $page => $aliases) {
        $canvas = imagecreatetruecolor(4 * $w, (int) ceil(count($aliases) / 4) * $h);
        $paper = imagecolorallocate($canvas, 227, 227, 226);
        $ink = imagecolorallocate($canvas, 25, 25, 25);
        imagefill($canvas, 0, 0, $paper);
        foreach ($aliases as $index => $alias) {
            $x = ($index % 4) * $w;
            $y = intdiv($index, 4) * $h;
            $asset = $data['key'][$alias]['asset'];
            $path = '/visual/images/'.$asset.'.jpg';
            imagestring($canvas, 5, $x + 9, $y + $h - 18, $alias, $ink);
            if (is_file($path)) {
                $image = imagecreatefromjpeg($path);
                $scale = min(($w - 12) / imagesx($image), ($h - 25) / imagesy($image));
                $width = (int) round(imagesx($image) * $scale);
                $height = (int) round(imagesy($image) * $scale);
                imagecopyresampled($canvas, $image, $x + intdiv($w - $width, 2), $y + intdiv($h - 25 - $height, 2),
                    0, 0, $width, $height, imagesx($image), imagesy($image));
                unset($image);
            }
        }
        imagejpeg($canvas, '/visual/'.$case.'-'.($page + 1).'.jpg', 92);
        unset($canvas);
    }
}
print(json_encode(['kind' => 'completed', 'verified_originals' => count($data['assets']) - count($missing),
    'unavailable_aliases' => $missing], JSON_THROW_ON_ERROR).PHP_EOL);
