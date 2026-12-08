<?php

use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

function acceptanceApp(): \Illuminate\Foundation\Application
{
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(ConsoleKernel::class)->bootstrap();
    if (! $app->environment('local') || DB::getDriverName() !== 'mysql'
        || config('ai.assistant_preset.id') !== 'grounded-v1') {
        throw new RuntimeException('Run only against the local MySQL catalog with grounded-v1.');
    }

    return $app;
}

if (PHP_SAPI === 'cli-server') {
    $gate = getenv('ACCEPTANCE_HTTP_GATE');
    if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || ! $gate
        || ! hash_equals($gate, $_SERVER['HTTP_X_ACCEPTANCE_GATE'] ?? '')
        || ! preg_match('~\A/assistant/conversations(?:/[a-f0-9-]{36}(?:/turns|/export(?:\?debug=1)?)?)?\z~', $_SERVER['REQUEST_URI'])) {
        http_response_code(404);
        return;
    }
    $app = acceptanceApp();
    $owner = User::query()->where('email', getenv('ACCEPTANCE_HTTP_USER'))->firstOrFail();
    Auth::guard('web')->setUser($owner);
    $session = $app['session']->driver();
    $session->start();
    $_SERVER['HTTP_X_CSRF_TOKEN'] = $session->token();
    $request = Request::capture();
    $outboundRequests = 0;
    Http::globalRequestMiddleware(static function (RequestInterface $outbound) use (&$outboundRequests, $request): RequestInterface {
        $outboundRequests++;
        if ($request->isMethod('GET')) {
            throw new RuntimeException('History and export must not call an external service.');
        }

        return $outbound;
    });
    $kernel = $app->make(Kernel::class);
    $response = $kernel->handle($request);
    if ($request->isMethod('GET') && $outboundRequests !== 0) {
        $response->setStatusCode(500);
    }
    $response->send();
    $kernel->terminate($request, $response);
    return;
}

$app = acceptanceApp();
$id = bin2hex(random_bytes(12));
$gate = bin2hex(random_bytes(24));
$email = "assistant-acceptance-{$id}@example.invalid";
$owner = User::factory()->create(['name' => 'Local assistant acceptance test', 'email' => $email]);
putenv('ACCEPTANCE_HTTP_USER='.$email);
putenv('ACCEPTANCE_HTTP_GATE='.$gate);
$port = 18925;
$process = null;
$log = '/tmp/assistant-acceptance-wire-'.$id.'.log';
try {
    $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$port, __FILE__],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $log, 'a']], $pipes);
    if (! is_resource($process)) {
        throw new RuntimeException('Could not start the loopback HTTP worker.');
    }
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $probe = @fsockopen('127.0.0.1', $port, timeout: 0.2);
        if ($probe !== false) {
            fclose($probe);
            break;
        }
        usleep(100_000);
    }
    $wireMs = 0.0;
    $wire = static function (string $method, string $path, ?array $payload = null, bool $debug = false) use ($gate, $port, &$wireMs): array {
        $ch = curl_init("http://127.0.0.1:{$port}/assistant/conversations{$path}");
        $retryAfter = 0;
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$retryAfter): int {
                if (preg_match('/^Retry-After:\s*(\d+)\s*$/i', $line, $match)) {
                    $retryAfter = (int) $match[1];
                }

                return strlen($line);
            },
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'X-Acceptance-Gate: '.$gate,
                ...($debug ? ['X-Assistant-Debug: 1'] : [])],
        ] + ($payload === null ? [] : [CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR)]));
        $response = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        for ($attempt = 0; $attempt < 2 && $code === 429 && $retryAfter > 0 && $retryAfter <= 60; $attempt++) {
            usleep($retryAfter * 1_000_000 + 500_000);
            $retryAfter = 0;
            $response = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        }
        if (! in_array($code, [200, 201], true) || $response === false) {
            $failedFields = is_string($response) ? array_keys(json_decode($response, true)['errors'] ?? []) : [];
            throw new RuntimeException("HTTP {$code} from {$method} {$path}."
                .($failedFields === [] ? '' : ' Invalid fields: '.implode(', ', $failedFields).'.'));
        }

        $wireMs = (float) curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000;

        return json_decode($response, true, flags: JSON_THROW_ON_ERROR);
    };

    // Fixed before running the live controls. The original requests keep their conversation order.
    $cases = [
        ['water-ru', 'Найди изображения птиц у воды', 'intelligent'],
        ['background-ru', 'найди птицу в желтом фоне', 'intelligent'],
        ['purple-ru', 'картины фиолетовый фон', 'intelligent'],
        ['pasted-dense-ru', 'Вы: найди птицу в желтом фоне', 'dense'],
        ['background-dense-ru', 'найди птицу в желтом фоне', 'dense'],
        ['background-ru-warm', 'найди птицу в желтом фоне', 'intelligent'],
    ];
    if (($argv[1] ?? '') === '--controls') {
        $cases = [...$cases,
            ['subject-color-en', 'Find a yellow bird', 'intelligent'],
            ['related-object-ru', 'птица рядом с жёлтым цветком', 'intelligent'],
            ['painting-ru', 'картину с фиолетовым фоном', 'intelligent'],
            ['flowers-ru', 'изображение фиолетовых цветов', 'intelligent'],
            ['boat-ru', 'найди лодку на синем фоне', 'intelligent'],
            ['bicycle-en', 'Find a bicycle on a red background', 'intelligent'],
            ['cup-ru', 'найди зелёную чашку', 'intelligent'],
            ['dog-en', 'Find a dog beside a blue boat', 'intelligent'],
            ['reversed-en', 'yellow background bird', 'intelligent'],
            ['informational-ru', 'Что ты умеешь?', 'intelligent'],
        ];
    }
    $custom = ($argv[1] ?? '') === '--cases';
    if ($custom) {
        $cases = json_decode(file_get_contents($argv[2]), true, flags: JSON_THROW_ON_ERROR);
    }
    $saved = [];
    $currentGroup = null;
    $sourceIdentity = static fn (array $response) => array_map(static fn (array $source) => [
        $source['source_ref'], $source['artwork_id'], $source['position'] ?? null, $source['match_group'] ?? null,
    ], $response['sources'] ?? []);
    foreach ($cases as $index => $row) {
        [$case, $query, $profile] = $row;
        $group = $row[4] ?? ($index < 6 ? 1 : 2);
        if ($currentGroup !== $group) {
            $conversation = $wire('POST', '', [])['conversation']['id'];
            $currentGroup = $group;
        }
        $result = $wire('POST', '/'.$conversation.'/turns',
            ['query' => $query, 'search_profile' => $profile, 'answer_mode' => $row[3] ?? 'deterministic', 'limit' => 10,
                ...(! empty($row[5]) ? ['semantic_policy' => $row[5]] : [])], debug: true);
        $elapsed = round($wireMs, 3);
        $trace = $result['diagnostics'];
        $stages = $trace['stages'];
        $saved[$conversation][$result['turn_id']] = [$result['execution'], $result['natural_answer'] ?? null,
            ...($custom ? [$sourceIdentity($result)] : []), $result['conversation_answer'] ?? null];
        echo json_encode([
            'case' => $case, 'status' => $result['status'], 'elapsed_ms' => $elapsed,
            'cards' => array_column($result['sources'], 'artwork_id'), 'execution' => $result['execution'],
            ...($custom ? ['match_groups' => $sourceIdentity($result)] : []),
            'answer' => $result['natural_answer'] ?? $result['conversation_answer'] ?? null, 'llm_calls' => $trace['llm_calls'],
            ...($custom ? ['details' => $trace, 'applied_query' => $result['applied_query'] ?? null] : []),
            'metrics' => array_intersect_key($stages, array_flip(['intent', 'query_understanding', 'dense', 'assistant_visibility',
                'attribute_retrieval', 'qualification_window', 'qualification_window_expansion', 'semantic_qualification', 'rag_recheck',
                'rag_proof_recheck'])),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
    }
    foreach ($saved as $conversation => $turns) {
        $history = $wire('GET', '/'.$conversation)['turns'];
        $document = $wire('GET', '/'.$conversation.'/export');
        $export = array_map(
            fn ($message) => $message + ['sources' => $document['sources'][$message['turn_id']] ?? []],
            array_filter($document['messages'], fn ($message) => $message['role'] === 'assistant'),
        );
        foreach ([[$history, 'id'], [$export, 'turn_id']] as [$rows, $key]) {
            if (count($rows) !== count($turns)) {
                throw new RuntimeException('History or export omitted turns.');
            }
            foreach ($rows as $row) {
                if ([$row['execution'], $row['natural_answer'] ?? null,
                    ...($custom ? [$sourceIdentity($row)] : []), $row['conversation_answer'] ?? null] !== $turns[$row[$key]]
                    || isset($row['diagnostics'])) {
                    throw new RuntimeException('History or export changed the saved execution, answer or source groups, or exposed diagnostics.');
                }
            }
        }
        if ($custom) {
            $extended = $wire('GET', '/'.$conversation.'/export?debug=1', debug: true);
            if (array_diff_key($turns, $extended['diagnostics'] ?? []) !== []) {
                throw new RuntimeException('Extended export omitted diagnostic turns.');
            }
            foreach ($turns as $turnId => $turn) {
                if ($sourceIdentity(['sources' => $extended['sources'][$turnId] ?? []]) !== $turn[2]) {
                    throw new RuntimeException('Extended export changed the source groups.');
                }
            }
        }
    }
    echo json_encode(['history' => count($cases), 'export' => count($cases), 'execution_and_answer_preserved' => true],
        JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    $owner->assistantConversations()->delete();
    $owner->delete();
    if (is_file($log)) {
        unlink($log);
    }
}
