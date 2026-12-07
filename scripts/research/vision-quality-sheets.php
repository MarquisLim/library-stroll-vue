<?php

$root = '/study';
$images = json_decode(file_get_contents($root.'/panel.json'), true, flags: JSON_THROW_ON_ERROR)['images'];
$focus = is_file($root.'/protocol.json')
    ? json_decode(file_get_contents($root.'/protocol.json'), true, flags: JSON_THROW_ON_ERROR)['vision_ids'] : [];

if (in_array('--normalize-failed', $argv, true)) {
    $failed = [];
    foreach (file($root.'/vision.ndjson', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $attempt = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if ($attempt['variant'] === 'B' && $attempt['error'] === 'HTTPStatusError') {
            $failed[$attempt['id']] = true;
        }
    }
    $probes = [];
    foreach (array_filter($images, fn ($row) => isset($failed[$row['id']])) as $row) {
        $source = imagecreatefromstring(file_get_contents($root.'/'.$row['file']));
        $w = imagesx($source);
        $h = imagesy($source);
        $factor = min(1, 1024 / max($w, $h));
        $dw = max(1, (int) ($w * $factor));
        $dh = max(1, (int) ($h * $factor));
        $thumb = imagecreatetruecolor($dw, $dh);
        imagefill($thumb, 0, 0, imagecolorallocate($thumb, 255, 255, 255));
        imagecopyresampled($thumb, $source, 0, 0, 0, 0, $dw, $dh, $w, $h);
        $jpeg = 'originals/probe-'.$row['id'].'.jpg';
        imagejpeg($thumb, $root.'/'.$jpeg, 89);
        $probes[] = ['id' => $row['id'], 'original' => $row['file'], 'jpeg' => $jpeg, 'original_dimensions' => [$w, $h],
            'normalized_dimensions' => [$dw, $dh], 'source_sha256' => $row['sha256']];
    }
    file_put_contents($root.'/input-probes.json', json_encode($probes, JSON_THROW_ON_ERROR));
    exit;
}

$render = function (array $rows, string $suffix) use ($root, $focus) {
    foreach (array_chunk($rows, 12) as $page => $items) {
        $sheet = imagecreatetruecolor(1120, 720);
        $white = imagecolorallocate($sheet, 250, 250, 250);
        $black = imagecolorallocate($sheet, 27, 27, 27);
        imagefill($sheet, 0, 0, $white);
        foreach ($items as $i => $row) {
            $source = imagecreatefromstring(file_get_contents($root.'/'.$row['file']));
            if ($source === false) {
                throw new RuntimeException('Image cannot be rendered: '.$row['id']);
            }
            $x = ($i % 4) * 280;
            $y = intdiv($i, 4) * 240;
            $w = imagesx($source);
            $h = imagesy($source);
            $scale = min(260 / $w, 204 / $h, 1);
            $dw = (int) max(1, $w * $scale);
            $dh = (int) max(1, $h * $scale);
            imagecopyresampled($sheet, $source, $x + (int) ((280 - $dw) / 2), $y + (int) ((205 - $dh) / 2), 0, 0, $dw, $dh, $w, $h);
            imagestring($sheet, 4, $x + 8, $y + 211, (string) $row['id'].'  '.($row['archived'] ? 'prior' : 'new')
                .(in_array($row['id'], $focus, true) ? '  paired' : ''), $black);
            imagestring($sheet, 2, $x + 8, $y + 226, $row['category'] ?? 'uncategorized', $black);
        }
        imagejpeg($sheet, $root.'/originals-'.$suffix.'-'.($page + 1).'.jpg', 90);
    }
};
$render($images, 'panel');
if ($focus !== []) {
    $render(array_values(array_filter($images, fn ($row) => in_array($row['id'], $focus, true))), 'focus');
}
