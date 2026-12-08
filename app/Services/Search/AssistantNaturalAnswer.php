<?php

namespace App\Services\Search;

use App\Services\AiService\AssistantRagContext;
use Illuminate\Support\Facades\Http;
use Throwable;

final class AssistantNaturalAnswer
{
    private const VERSION = 'grounded-v1';

    private const MAX_CLAIMS = 3;

    private const MAX_OFFERS = 6;

    public function plan(array $result, string $query, ?string $effective, string $action, ?string $reason, ?string $reply, string $mode): array
    {
        $locale = preg_match('/\p{Cyrillic}/u', $query) ? 'ru' : 'en';
        $claims = $result['natural_claims'] ?? [];
        if ($action === 'compare_previous') {
            $claims = count($result['sources']) === 2 ? AssistantNaturalClaims::comparison($claims) : [];
        }
        $claims = array_slice($claims, 0, self::MAX_OFFERS);
        $plan = ['version' => self::VERSION, 'locale' => $locale, 'status' => $result['status'],
            'action' => $action, 'reason' => $reason, 'reply' => $reply, 'style' => 'direct',
            'claims' => array_slice($claims, 0, self::MAX_CLAIMS)];
        if ($result['status'] === 'insufficient_evidence' && isset($result['search_gap'])) {
            $plan['search_gap'] = $result['search_gap']['condition'] ?? 'unknown';
        }
        if (($result['adaptive_unconfirmed'] ?? []) !== []) {
            $plan['adaptive_unconfirmed'] = $result['adaptive_unconfirmed'];
        }
        if ($result['adaptive_unverified'] ?? false) {
            $plan['adaptive_unverified'] = true;
        }
        $metrics = ['mode' => $mode, 'effective_mode' => 'deterministic', 'requests' => 0, 'model_calls' => 0, 'fallback' => null];
        $complex = $action === 'compare_previous' || ($action === 'describe_previous' && count($claims) > 1);
        if ($claims !== [] && $claims[0]['kind'] !== 'title' && ($mode === 'planned' || ($mode === 'adaptive' && $complex))) {
            [$proposal, $metrics] = $this->propose($plan, $claims, $query, $effective, count($result['sources']), $metrics);
            if ($proposal !== null) {
                $metrics['effective_mode'] = 'planned';
                $plan['style'] = $proposal['style'];
                $plan['claims'] = array_map(fn ($id) => $claims[(int) substr($id, 1) - 1], $proposal['claims']);
            }
        }

        return [$plan, $metrics];
    }

    private function propose(array $plan, array $claims, string $query, ?string $effective, int $count, array $metrics): array
    {
        $offers = [];
        foreach ($claims as $i => $claim) {
            $kind = $claim['kind'];
            $offers[] = ['id' => 'c'.($i + 1), 'sources' => $claim['sources'], 'kind' => $kind,
                'values' => $claim['values']];
        }
        $body = ['version' => self::VERSION, 'locale' => $plan['locale'], 'action' => $plan['action'],
            'status' => $plan['status'], 'count' => $count, 'notice' => $plan['reason'], 'query' => $this->promptQuery($query),
            'effective' => $this->promptQuery($effective), 'offers' => $offers];
        $metrics['input_bytes'] = strlen(AssistantRagContext::inputJson($body));
        $key = config('ai.api_key');
        if (! is_string($key) || trim($key) === '') {
            $metrics['fallback'] = 'service_key_missing';

            return [null, $metrics];
        }
        $metrics['requests'] = 1;
        $metrics['model_calls'] = null;
        $started = hrtime(true);
        try {
            $response = Http::acceptJson()->withHeaders(['X-Assistant-Debug' => '1', 'X-AI-Service-Key' => $key])
                ->withoutRedirecting()->connectTimeout(0.5)->timeout(3.2)
                ->post(rtrim(config('ai.service_url'), '/').'/api/v1/assistant/natural-answer', $body);
            foreach (['model_calls', 'context_bytes', 'prompt_tokens', 'output_tokens'] as $metric) {
                $header = $response->header('X-Assistant-'.str_replace('_', '-', $metric));
                if (ctype_digit((string) $header)) {
                    $metrics[$metric] = (int) $header;
                }
            }
            $checking = hrtime(true);
            $decoded = $response->successful() && strlen($response->body()) <= 1024 ? json_decode($response->body()) : null;
            $candidate = $decoded instanceof \stdClass ? (array) $decoded : null;
            $valid = self::validProposal($candidate, $plan['locale'], array_column($offers, 'id'));
            if ($valid && $plan['action'] === 'compare_previous' && $offers[0]['kind'] === 'visual_summary') {
                $valid = in_array('c1', $candidate['claims'], true);
            }
            $metrics['validation_ms'] = round((hrtime(true) - $checking) / 1e6, 3);
            $metrics['fallback'] = $valid ? null : match ($response->status()) {
                504 => 'timeout',
                422 => 'context_budget',
                502 => 'model_or_plan_unavailable',
                200 => 'invalid_plan',
                default => 'service_unavailable',
            };
        } catch (Throwable) {
            $metrics['fallback'] = 'transport';
            $metrics['model_calls'] = null;
            $valid = false;
        }
        $metrics['generation_ms'] = round((hrtime(true) - $started) / 1e6, 3);

        return [$valid ? $candidate : null, $metrics];
    }

    private function promptQuery(?string $query): ?string
    {
        $text = AssistantSearchDiagnostics::publicText($query, 180);

        return $text === null ? null : preg_replace('~(?:\b\w:[/\\\\]|/)(?:[^\s]+[/\\\\])+[^\s]*~u', '[path]', $text);
    }

    private static function validProposal(mixed $plan, string $locale, array $allowed): bool
    {
        return is_array($plan) && count($plan) === 4 && ($plan['version'] ?? null) === self::VERSION
            && ($plan['locale'] ?? null) === $locale && in_array($plan['style'] ?? null, ['direct', 'contextual'], true)
            && is_array($plan['claims'] ?? null) && array_is_list($plan['claims'])
            && count($plan['claims']) >= 1 && count($plan['claims']) <= self::MAX_CLAIMS
            && array_all($plan['claims'], fn ($id) => in_array($id, $allowed, true))
            && count(array_unique($plan['claims'])) === count($plan['claims']);
    }

    public static function dependencies(mixed $plan): array
    {
        if (($plan['version'] ?? null) !== self::VERSION || ! is_array($plan['claims'] ?? null)) {
            return [];
        }

        return array_merge([], ...array_map(fn ($claim) => $claim['refs'], $plan['claims']));
    }

    public static function render(mixed $plan, array $result, array $resolved, bool $export = false): array
    {
        if (($plan['version'] ?? null) !== self::VERSION) {
            return [];
        }
        $ru = $plan['locale'] === 'ru';
        $cards = array_column($result['sources'], 'artwork_id', 'source_ref');
        $verified = [];
        foreach ($resolved as $item) {
            $verified[self::key($item['reference'])] = $item;
        }
        $claims = [];
        $combined = [];
        foreach ($plan['claims'] as $claim) {
            if (isset($claim['subject']) && count($claim['refs']) === 1) {
                $combined[self::key($claim['refs'][0])][$claim['subject']] = true;
            }
        }
        foreach ($plan['claims'] as $claim) {
            if ($claim['kind'] === 'object' && isset($combined[self::key($claim['refs'][0])][$claim['values'][0]])) {
                continue;
            }
            $items = [];
            foreach ($claim['refs'] as $i => $ref) {
                $source = $claim['sources'][$i];
                $item = $verified[self::key($ref)] ?? null;
                if (($cards[$source] ?? null) !== $ref['artwork_id'] || $item === null) {
                    continue 2;
                }
                $items[] = $item;
            }
            $text = self::claimText($claim, $items, $ru, $export, $plan['style'] === 'contextual');
            if ($text !== null) {
                if (count($items) === 1 && isset($claims[$text])) {
                    $claims[$text]['sources'] = array_values(array_unique([...$claims[$text]['sources'], ...$claim['sources']]));
                } elseif (count($items) === 1) {
                    $claims[$text] ??= ['text' => $text, 'sources' => $claim['sources']];
                } else {
                    $claims[] = ['text' => $text, 'sources' => $claim['sources']];
                }
            }
        }
        $claims = array_values($claims);
        $intro = self::intro($plan, $result, $ru);
        $limitation = isset($plan['search_gap'])
            ? ($ru ? 'Проверена ограниченная выборка. Подходящие работы могут быть в других результатах каталога.'
                : 'Verification covered a limited set of candidates. Matching works may exist elsewhere in the catalog.')
            : null;
        if (isset($plan['adaptive_unconfirmed']) && $result['sources'] !== []) {
            $limitation = ($ru ? 'Возможные совпадения. Для этих работ осталось неподтверждённым следующее: '
                : 'Possible matches. The following remains unverified for these works: ')
                .implode(', ', array_map(fn ($phrase) => '«'.$phrase.'»', $plan['adaptive_unconfirmed'])).'.';
        }
        if (! empty($plan['adaptive_unverified']) && $result['sources'] !== []) {
            $intro = $ru ? 'Похожие работы без проверки условий запроса.' : 'Similar works. The query requirements have not been verified.';
        }
        if (in_array($plan['action'], ['compare_previous', 'describe_previous', 'filter_previous'], true) && $plan['status'] === 'ok') {
            if ($claims === []) {
                $limitation = $ru ? 'По доступным сведениям ответить на этот вопрос не получается.' : 'The available details do not answer this question.';
            } elseif ($plan['action'] === 'compare_previous') {
                $limitation = $ru ? 'Сравнение опирается на доступные описания.' : 'The comparison is based on the available descriptions.';
            }
        }
        if (! in_array($plan['action'], ['compare_previous', 'describe_previous', 'filter_previous'], true)
            && array_any($plan['claims'], fn ($claim) => array_any($claim['refs'], fn ($ref) => ! isset($verified[self::key($ref)])))) {
            $limitation = $ru ? 'Часть прежних сведений больше нельзя подтвердить.' : 'Some details from the original answer can no longer be verified.';
        }

        return ['natural_answer' => ['version' => self::VERSION, 'locale' => $plan['locale'], 'intro' => $intro,
            'claims' => $claims, 'limitation' => $limitation]];
    }

    private static function key(array $ref): string
    {
        ksort($ref);

        return json_encode($ref, JSON_THROW_ON_ERROR);
    }

    private static function claimText(array $claim, array $items, bool $ru, bool $export, bool $contextual): ?string
    {
        $kind = $claim['kind'];
        if ($kind === 'visual_summary') {
            $excerpts = array_map(function (array $item): string {
                $value = AssistantSearchDiagnostics::publicText($item['fact']['value'], 500) ?? '';
                $excerpt = '';
                foreach (preg_split('~(?<=[.!?])\s+~u', $value) ?: [] as $sentence) {
                    if (strlen($excerpt.' '.$sentence) > 210 || str_ends_with($sentence, '…')) {
                        break;
                    }
                    $excerpt = trim($excerpt.' '.$sentence);
                }
                if ($excerpt === '') {
                    $excerpt = preg_replace('~\s+\S+$~u', '', mb_strcut($value, 0, 200, 'UTF-8')).'…';
                }

                return rtrim($excerpt, " .\t");
            }, $items);
            if (in_array('', $excerpts, true)) {
                return null;
            }
            if (count($items) === 1) {
                return $ru ? "В визуальном описании сказано: «{$excerpts[0]}»."
                    : "The visual description says: “{$excerpts[0]}”.";
            }
            $media = array_map(fn ($item) => AssistantNaturalClaims::technique($item['fact']['value'], $ru), $items);
            $technical = ! in_array(null, $media, true) && $media[0] !== $media[1]
                ? ($ru ? "По описаниям различается техника. У первой работы — {$media[0]}, у второй — {$media[1]}."
                    : "The descriptions report different techniques. The first uses {$media[0]} and the second uses {$media[1]}.")
                : '';
            $content = $ru ? "Первая работа описана так: «{$excerpts[0]}». Вторая: «{$excerpts[1]}»."
                : "The first work is described as “{$excerpts[0]}”. The second is described as “{$excerpts[1]}”.";

            return $contextual ? trim($content.' '.$technical) : trim($technical.' '.$content);
        }
        if ($kind === 'title') {
            $title = $items[0]['fact']['value'];

            return $ru ? "Точное совпадение с названием «{$title}»." : "Exact title match for “{$title}”.";
        }
        if (in_array($kind, ['credit', 'year'], true)) {
            $value = AssistantNaturalClaims::literal($kind, $items[0]['fact']['value']);
            if ($value === null || ($export && $kind === 'credit')) {
                return null;
            }

            return $kind === 'credit'
                ? ($ru ? "В публичной атрибуции указан автор — {$value}." : "The public credit names {$value}.")
                : ($ru ? "В описании указан год создания — {$value}." : "The description dates the work to {$value}.");
        }
        $values = array_map(fn ($value) => AssistantNaturalClaims::label($kind, $value, $ru ? 'ru' : 'en'), $claim['values']);
        if (in_array(null, $values, true)) {
            return null;
        }
        if (count($values) === 2) {
            [$a, $b] = $values;
            $label = $kind === 'media' ? ($ru ? 'Формат' : 'Format') : ($ru ? 'Фон' : 'Background');

            return $a === $b
                ? ($ru ? "В обоих описаниях совпадает ".mb_strtolower($label)." ({$a})." : 'Both descriptions report the same '.strtolower($label)." ({$a}).")
                : ($ru ? "{$label} по описаниям: {$a} у первой работы, {$b} у второй." : "{$label} in the descriptions: {$a} for the first, {$b} for the second.");
        }
        $value = $values[0];
        $subject = isset($claim['subject']) ? AssistantNaturalClaims::label('object', $claim['subject'], $ru ? 'ru' : 'en') : null;

        return match ($kind) {
            'background_color' => $subject === null
                ? ($ru ? "В описании изображения отмечен {$value} фон." : "The image description identifies a {$value} background.")
                : ($ru ? "По описанию, на изображении {$subject}, фон — {$value}." : "The description places a {$subject} against a {$value} background."),
            'media' => $ru ? "В описании указан формат «{$value}»." : "The description identifies the medium as {$value}.",
            'object' => $value === 'verified'
                ? ($ru ? 'В описании указан искомый объект.' : 'The description identifies the requested subject.')
                : ($ru ? "В описании упоминается {$value}." : "The description identifies the subject as {$value}."),
            'relation' => $value === 'by_water'
                ? ($ru ? 'По описанию '.($subject ?? 'объект').' находится рядом с водой.'
                    : ($subject === null ? 'The description places the subject by water.' : "The description places the {$subject} by water."))
                : ($ru ? 'Описание подтверждает, как расположены искомые объекты.' : 'The description supports the requested relationship between the subjects.'),
            'color' => $value === 'verified'
                ? ($ru ? 'В описании подтверждён цвет искомого объекта.' : 'The description supports the requested subject color.')
                : ($subject === null
                    ? ($ru ? "Цвет объекта по описанию — {$value}." : "The description identifies the subject color as {$value}.")
                    : ($ru ? "По описанию, на изображении {$subject}. Цвет — {$value}."
                        : "The description identifies a {$value} {$subject}.")),
            'count' => $value === 'verified'
                ? ($ru ? 'Описание подтверждает указанное количество объектов.' : 'The description supports the requested number of subjects.')
                : ($ru ? "Количество объектов по описанию — {$value}." : "The description gives the subject count as {$value}."),
            default => null,
        };
    }

    private static function intro(array $plan, array $result, bool $ru): string
    {
        $count = count($result['sources']);
        $reason = $plan['reason'];
        $action = $plan['action'];
        if ($plan['status'] === 'informational') {
            return AssistantInformationalReply::restore($plan['reply'])['reply']['text'] ?? '';
        }
        if ($plan['status'] === 'clarification_required') {
            return (match ($reason) {
                'missing_topic' => ['Какие изображения вы хотите найти?', 'What images would you like to find?'],
                'ambiguous_reference', 'card_unavailable', 'comparison_needs_cards' => ['Какие карточки вы имеете в виду? Укажите номера.', 'Which cards do you mean? Please give their numbers.'],
                'ambiguous_refinement' => ['Какое условие поиска нужно изменить?', 'Which search requirement would you like to change?'],
                'ambiguous_catalog_identity' => ['По этому имени найдено несколько совпадений или требуется более точное указание. Уточните полное имя, название или ID работы.',
                    'The name is ambiguous or needs a more precise match. Specify the full name, title, or artwork ID.'],
                'catalog_requires_auto' => ['Для продолжения поиска по каталожному полю выберите Auto.',
                    'Choose Auto to continue searching within this catalog field.'],
                'visual_similarity_unavailable' => ['Поиск похожих изображений по карточке недоступен. Какие детали нужно найти?', 'Image-to-image search is unavailable. What details should I look for?'],
                'theme_limit' => ['Достигнут лимит этой темы. Что будем искать дальше?', 'This search topic reached its limit. What should I look for next?'],
                default => ['Что должно быть на изображении?', 'What would you like the image to show?'],
            })[$ru ? 0 : 1];
        }
        if ($action === 'similar_previous') {
            return (match ($plan['status']) {
                'ok' => ['Работы с похожими поисковыми метаданными.', 'Works with similar search metadata.'],
                'no_results' => ['По метаданным доступных похожих работ не найдено.', 'The metadata search returned no accessible similar works.'],
                default => ['Поиск похожих по метаданным сейчас недоступен.', 'Metadata similarity search is currently unavailable.'],
            })[$ru ? 0 : 1];
        }
        if ($plan['status'] !== 'ok' || $count === 0) {
            return (match ($plan['status']) {
                'no_results' => $action === 'continue_search'
                    ? ['В текущем окне поиска новых работ нет.', 'There are no new results in this search window.']
                    : ['Поиск не вернул доступных работ.', 'The search returned no accessible images.'],
                'no_confirmed_matches' => ['В текущей выдаче подтвердить совпадение не удалось.', 'I could not confirm a match in the current results.'],
                'insufficient_evidence' => match ($plan['search_gap'] ?? null) {
                    'background_color' => ['Не удалось подтвердить нужный цвет фона.', 'I could not verify the requested background color.'],
                    'color' => ['Не удалось подтвердить нужный цвет объекта.', 'I could not verify the requested subject color.'],
                    'media' => ['Не удалось подтвердить нужный формат работы.', 'I could not verify the requested medium.'],
                    'relation' => ['Не удалось подтвердить нужное расположение объектов.', 'I could not verify the requested relationship between the subjects.'],
                    'object' => ['Не удалось подтвердить наличие искомого объекта.', 'I could not verify the requested subject.'],
                    default => ['Доступных сведений недостаточно для подтверждения.', 'The available evidence is too limited to confirm a match.'],
                },
                'qualification_unavailable' => ['Проверка результатов сейчас недоступна. Попробуйте ещё раз.', 'I could not verify the results. Please try again.'],
                'query_processing_unavailable' => ['Сервис разбора запроса временно недоступен. Попробуйте ещё раз.', 'The query processing service is unavailable. Please try again.'],
                'query_processing_failed' => ['Не удалось надёжно разобрать условия запроса. Сформулируйте, что должно быть на изображении.',
                    'I could not reliably parse the query requirements. Please describe what the image should show.'],
                'search_fallback' => $count === 0
                    ? ['Проверка не завершилась. Для этого хода доступных карточек нет.', 'Verification did not finish. No cards are available for this turn.']
                    : ['Проверка не завершилась. Ниже показаны поисковые карточки без подтверждения.', 'Verification did not finish. The cards below are unverified search results.'],
                default => ['Прежние результаты сейчас недоступны.', 'The previous results are no longer available.'],
            })[$ru ? 0 : 1];
        }
        if (in_array($action, ['describe_previous', 'compare_previous', 'filter_previous'], true)) {
            return '';
        }
        $new = $action === 'continue_search';
        $partial = in_array('partial', array_column($result['answer'], 'match'), true);
        if (! $ru) {
            $works = $count === 1 ? 'image' : 'images';
            if ($partial) {
                return "I found {$count} {$works}. Some details still need confirmation.";
            }

            return $new ? "I found {$count} more {$works} in the current search." : ($plan['style'] === 'contextual'
                ? "The current search surfaced {$count} {$works}." : "I found {$count} {$works}.");
        }
        $works = match (true) {
            $count === 1 => 'работу',
            $count < 5 => 'работы',
            default => 'работ',
        };
        if ($partial) {
            return "В выдаче {$count} ".($count === 1 ? 'работа' : $works).'. Часть условий ещё требует подтверждения.';
        }

        return $new ? "Нашёл ещё {$count} {$works}." : ($plan['style'] === 'contextual'
            ? "В текущей выдаче {$count} ".($count === 1 ? 'работа.' : "{$works}.") : "Нашёл {$count} {$works}.");
    }
}
