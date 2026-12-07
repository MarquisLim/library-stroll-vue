<?php

use App\Models\Artwork;
use App\Services\AiService\VisionImageInput;
use Illuminate\Contracts\Console\Kernel;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$panel = json_decode(file_get_contents('/previous/panel.json'), true, flags: JSON_THROW_ON_ERROR)['images'];
$titleReview = json_decode(file_get_contents('/previous/title-review.json'), true, flags: JSON_THROW_ON_ERROR);
$old = array_column([...$panel, ...$titleReview], null, 'id');
$ids = [39, 46, 50, 116, 291, 323, 382, 421, 494, 512];
$prepared = [];
foreach ($ids as $id) {
    $work = Artwork::publiclyVisible()->with(['media', 'tags'])->where('type', 'image')->findOrFail($id);
    $media = $work->getFirstMedia('artworks');
    $item = app(VisionImageInput::class)->prepare($media->getPath());
    if ($item['original_sha256'] !== ($old[$id]['sha256'] ?? hash_file('sha256', '/previous/'.$old[$id]['file']))) {
        throw new RuntimeException('Public original differs from V1.');
    }
    $normalized = $id.'-normalized.jpg';
    file_put_contents('/study/'.$normalized, $item['bytes']);
    unset($item['bytes']);
    $variants = ['normalized' => ['file' => $normalized, 'sha256' => $item['input_sha256'], 'dimensions' => $item['input_dimensions']],
        'original' => ['file' => '/previous/'.$old[$id]['file'], 'sha256' => $item['original_sha256'], 'dimensions' => $item['original_dimensions']]];
    if (is_file($media->getPath('thumb'))) {
        $thumb = $id.'-thumb.webp';
        copy($media->getPath('thumb'), '/study/'.$thumb);
        $path = '/study/'.$thumb;
        $variants['thumb'] = ['file' => $thumb, 'sha256' => hash_file('sha256', $path), 'dimensions' => array_slice(getimagesize($path), 0, 2)];
    }
    $prepared[] = ['id' => $id, 'media_uuid' => $media->uuid, 'receipt' => $item, 'inputs' => $variants,
        'title' => $work->title, 'description' => $work->description, 'tags' => $work->tags->pluck('name')->sort()->values()->all()];
}
$digest = json_decode(file_get_contents('/previous/models.json'), true, flags: JSON_THROW_ON_ERROR);
file_put_contents('/study/inputs.json', json_encode(['baseline' => 'a95bd6c673d6634b8f3b15f2a3329876884366b2',
    'holdout_executed' => false, 'context_ids' => [39, 291, 323, 382, 421], 'models' => array_column($digest, 'digest', 'name'),
    'images' => $prepared], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
