<?php

if (PHP_SAPI === 'cli-server') {
    $key = getenv('ASSISTANT_FUSION_PROBE_KEY');
    if (! $key || $_SERVER['REMOTE_ADDR'] !== '127.0.0.1' || $_SERVER['REQUEST_METHOD'] !== 'POST'
        || $_SERVER['REQUEST_URI'] !== '/assistant/answer' || ! hash_equals($key, $_SERVER['HTTP_X_PROBE_KEY'] ?? '')) {
        http_response_code(404);
        return;
    }
    $wireCase = trim(file_get_contents('php://input'));
    $wireProfile = getenv('ASSISTANT_FUSION_PROBE_PROFILE');
    $argv = [__FILE__, '--fusion='.$wireProfile];

    require str_starts_with($wireProfile, 'R3B_') ? __DIR__.'/assistant-typed-visual-http.php' : __DIR__.'/assistant-attribute-http.php';

    return;
}

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error::class.' '.basename($error->getFile()).':'.$error->getLine().PHP_EOL);
    exit(1);
});
$endpoint = '127.0.0.1:18044';
$key = bin2hex(random_bytes(24));
putenv('ASSISTANT_FUSION_PROBE_KEY='.$key);
$profiles = ['A', 'B', 'C', 'C_D2'];
$lanes = ['rules' => ['D02', 'D07', 'C10', 'N24'], 'llm' => ['N20', 'N21']];
if (in_array('--vision-r3a', $argv, true)) {
    $controls = json_decode(file_get_contents(__DIR__.'/assistant-vision-r3a-controls.json'), true, flags: JSON_THROW_ON_ERROR);
    $profiles = ['R3A_A', 'R3A_B'];
    $lanes = ['historical' => ['D03', 'D08', 'C10', 'N20'], 'media' => array_column($controls['live'], 'id')];
}
if (in_array('--typed-r3b', $argv, true)) {
    $controls = json_decode(file_get_contents(__DIR__.'/assistant-typed-visual-protocol.json'), true, flags: JSON_THROW_ON_ERROR);
    $profiles = ['R3B_B', 'R3B_C', 'R3B_D'];
    $lanes = ['historical' => array_slice($controls['live_cases'], 0, 4), 'media' => array_slice($controls['live_cases'], 4)];
}
$total = 0;
foreach ($lanes as $lane => $ids) {
    $ordered = in_array($lane, ['rules', 'historical'], true) ? $profiles : array_reverse($profiles);
    foreach ($ordered as $profile) {
        putenv('ASSISTANT_FUSION_PROBE_PROFILE='.$profile);
        $worker = proc_open([PHP_BINARY, '-S', $endpoint, __FILE__], [0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (! is_resource($worker)) {
            throw new RuntimeException('Failed to start loopback worker');
        }
        try {
            for ($attempt = 0; $attempt < 20; $attempt++) {
                $probe = @stream_socket_client('tcp://'.$endpoint, timeout: 0.2);
                if ($probe !== false) {
                    fclose($probe);
                    break;
                }
                usleep(100_000);
            }
            foreach ([...$ids, ...$ids] as $index => $id) {
                $context = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 90,
                    'header' => "Connection: close\r\nContent-Type: text/plain\r\nX-Probe-Key: $key", 'content' => $id]]);
                $start = hrtime(true);
                $body = file_get_contents('http://'.$endpoint.'/assistant/answer', context: $context);
                $wall = (hrtime(true) - $start) / 1_000_000;
                [$first, $last] = explode("\n", trim($body));
                $row = json_decode($first, true, flags: JSON_THROW_ON_ERROR);
                $end = json_decode($last, true, flags: JSON_THROW_ON_ERROR);
                if ($end['cases'] !== 1 || $row['id'] !== $id || $row['profile'] !== $profile || $row['kind'] !== 'http') {
                    throw new RuntimeException('Unexpected loopback response');
                }
                print(json_encode([...$row, 'kernel_ms' => $row['wall_ms'], 'wall_ms' => round($wall, 3), 'lane' => $lane,
                    'temperature' => $index === 0 ? 'first_worker_request' : 'subsequent'], JSON_THROW_ON_ERROR).PHP_EOL);
                $total++;
            }
        } finally {
            proc_terminate($worker);
            proc_close($worker);
        }
    }
}
print(json_encode(['kind' => 'completed', 'cases' => $total], JSON_THROW_ON_ERROR).PHP_EOL);
