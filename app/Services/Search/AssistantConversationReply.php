<?php

namespace App\Services\Search;

use App\Models\AssistantTurn;
use App\Services\AiService\AssistantQueryRules;
use Illuminate\Support\Facades\Http;
use Throwable;

final class AssistantConversationReply
{
    private const QUESTION = '~\A(?:что (?:такое|значит)|почему|зачем|как (?:работает|считается|устроен|использу\pL*)|кто (?:такой|такая|был|написал|нарисовал|создал)|'
        .'каки[ея] (?:модели|режимы)|какой режим|расскажи(?:те)? (?:мне )?(?:о|об|про)|объясни(?:те)?|сколько|где|можешь ли объяснить|'
        .'what (?:is|are|does|was)|which (?:model|mode)|who (?:is|was|painted|created|composed|wrote|invented)|why|how (?:does|is|do|did)|'
        .'tell me about|explain|can you explain|when was|where (?:is|was))\b~iu';

    private const INTERNET = '~\A(?:можешь ли ты (?:искать|смотреть) в интернете|у тебя есть доступ к интернету|есть ли (?:у тебя )?доступ к интернету|'
        .'поищи в интернете\b.*|do you have (?:internet|web) access|can you (?:browse|search) (?:the web|the internet)(?: for .*)?|'
        .'(?:search|look up) (?:the web|online|on the internet)\b.*)\z~iu';

    private const PROJECT = '~\b(?:library\s*stroll|у вас|ваш\pL* ассистент|тво[яиейю] модель|каки[ея] модел\pL* (?:использу\pL*|работа\pL*)|какую модель|здесь используется|ваш\pL* системн\pL* промпт|в (?:вашем |этом )?каталоге|'
        .'this (?:app|assistant|platform|catalog)|your (?:model|system prompt|database)|in (?:our|the|your) catalog|which models? (?:do you|are used))\b~iu';

    private const IDENTITY = '~\A(?:кто ты(?: такой)?|ты кто|представься|who are you|what are you|introduce yourself)\z~iu';

    private const FOLLOWUP = '~\A(?:(?:а|and)\s+)?(?:расскажи подробнее|подробнее|можно подробнее|приведи пример|почему|зачем|что это значит|tell me more|more detail|give an example|why|what does that mean)\z~iu';

    public function question(string $query): bool
    {
        return preg_match(self::QUESTION, trim(AssistantQueryRules::withoutSpeaker($query)))
            || preg_match(self::IDENTITY, AssistantConstraintTerms::normalize($query))
            || preg_match(self::INTERNET, AssistantConstraintTerms::normalize($query));
    }

    public static function valid(mixed $reply): bool
    {
        if (! is_array($reply) || ! is_string($reply['text'] ?? null) || trim($reply['text']) === ''
            || mb_strlen($reply['text']) > 2200 || ! is_array($reply['sources'] ?? null)
            || ! in_array($reply['origin'] ?? null, ['local', 'documentation', 'model'], true)) {
            return false;
        }
        if ($reply['origin'] !== 'documentation') {
            return $reply['sources'] === [];
        }
        $source = $reply['sources'][0] ?? null;

        return count($reply['sources']) === 1 && is_string($source['title'] ?? null) && is_string($source['url'] ?? null)
            && preg_match('~\Ahttps://github\.com/MarquisLim/library-stroll-vue/blob/docker/docs/ru/[a-z0-9-]+\.md\z~D', $source['url']);
    }

    public function route(string $query, ?AssistantTurn $previous): ?array
    {
        $query = trim(AssistantQueryRules::withoutSpeaker($query));
        $normalized = AssistantConstraintTerms::normalize($query);
        $ru = preg_match('/\p{Cyrillic}/u', $query);
        if (preg_match(self::INTERNET, $normalized)) {
            return $this->local($ru ? 'У меня нет доступа к интернету. Я могу ответить по справке LibraryStroll или помочь с поиском внутри каталога.'
                : 'I don’t have internet access. I can answer from the LibraryStroll guide or help search its catalog.');
        }
        if (preg_match(self::IDENTITY, $normalized)) {
            return $this->local($ru ? 'Я ассистент LibraryStroll. Помогаю искать работы в каталоге и отвечаю на вопросы об искусстве и работе сервиса.'
                : 'I’m the LibraryStroll assistant. I help find catalog works and answer questions about art and the service.');
        }
        if (preg_match('~\A(?:что (?:ты|вы) (?:умеешь|можешь|умеете|можете)|what (?:can you do|are your capabilities))\z~iu', $normalized)) {
            return $this->local($ru ? 'Я могу искать изображения по описанию и каталожным полям, сравнивать показанные работы и отвечать на вопросы об искусстве и LibraryStroll.'
                : 'I can find images by description or catalog fields, compare results, and answer questions about art and LibraryStroll.');
        }
        if (preg_match('~\A(?:как дела|как поживаешь|how are you(?: doing)?)\z~iu', $normalized)) {
            return $this->local($ru ? 'Я на связи. Чем могу помочь?' : 'I’m here. How can I help?');
        }
        $prior = $previous?->context_state['conversation_answer'] ?? null;
        $followup = $prior !== null && preg_match(self::FOLLOWUP, $normalized);
        if (! $followup && ! $this->question($query)) {
            return null;
        }
        $question = $followup && $prior['origin'] === 'documentation' ? $previous->user_query : $query;
        if ($entry = $this->knowledge($question)) {
            $locale = $ru ? 'ru' : 'en';
            $text = $entry['answer'][$locale];
            if ($followup || str_contains($normalized, 'подробнее') || str_contains($normalized, 'detail') || isset($entry['formula'])) {
                $text .= isset($entry['technical'][$locale]) ? ' '.$entry['technical'][$locale] : '';
            }
            $rrfQuestion = AssistantConstraintTerms::normalize($question);
            if (preg_match('~\b(?:rrf|reciprocal rank fusion|k 60)\b~', $rrfQuestion)) {
                $rrf = AssistantSearchTeaching::entries()['rrf'];
                $text .= ' '.$rrf['formula'].'. '.($ru ? 'Текущее значение k — ' : 'The current k is ').$rrf['k'].'.';
            } elseif (isset($entry['formula'])) {
                $text .= ' '.$entry['formula'].'.';
            }

            return ['answer' => ['text' => $text, 'origin' => 'documentation', 'sources' => [
                ['title' => $entry['question'][$locale], 'url' => $entry['document']],
            ]], 'requests' => 0, 'model_calls' => 0];
        }
        if (preg_match(self::PROJECT, $query) || ($followup && $prior['origin'] === 'documentation')) {
            return $this->local($ru ? 'Готового ответа на этот вопрос в справке LibraryStroll нет. В справочном центре можно уточнить тему.'
                : 'The LibraryStroll guide has no entry for this question. Try a more specific topic in the assistant guide.');
        }

        return $this->general($query, $ru ? 'ru' : 'en', $followup ? $previous : null);
    }

    private function knowledge(string $question): ?array
    {
        $normalized = AssistantConstraintTerms::normalize($question);
        $aliases = [
            'dense' => 'семантическ\pL* поиск\pL*|semantic search|dense search',
            'rrf' => 'rrf|reciprocal rank fusion',
            'cosine_similarity' => 'косинусн\pL* сходств\pL*|cosine similarity',
            'lexical' => 'лексическ\pL* поиск\pL*|lexical search',
            'hybrid' => 'гибридн\pL* поиск\pL*|hybrid search',
            'reserve' => 'reserve',
        ];
        $teaching = AssistantSearchTeaching::entries();
        $sections = AssistantGuideContent::sections($teaching);
        $best = null;
        $score = 0;
        $terms = $this->terms($normalized);
        foreach ($sections as $section) {
            foreach ($section['questions'] as $entry) {
                foreach ($entry['question'] as $title) {
                    if (AssistantConstraintTerms::normalize($title) === $normalized) {
                        return $entry + ['document' => $section['document']];
                    }
                    $words = $this->terms($title);
                    $overlap = count(array_intersect($terms, $words));
                    $rank = $overlap / max(count($terms), count($words), 1);
                    if ($overlap >= 2 && $rank >= 0.66 && $rank > $score) {
                        $score = $rank;
                        $best = $entry + ['document' => $section['document']];
                    }
                }
            }
        }
        if ($best !== null) {
            return $best;
        }
        foreach ($aliases as $id => $pattern) {
            if (isset($teaching[$id]) && preg_match('~\b(?:'.$pattern.')\b~iu', $normalized)) {
                return ['answer' => $teaching[$id]['summary'], 'technical' => $teaching[$id]['technical'], 'formula' => $teaching[$id]['formula'] ?? null,
                    'question' => $teaching[$id]['name'], 'document' => $sections[1]['document']];
            }
        }

        return null;
    }

    private function terms(string $text): array
    {
        return array_values(array_diff(MetadataLexicalSearch::tokens($text), [
            'чем', 'что', 'такое', 'как', 'для', 'мне', 'расскажи', 'объясни', 'what', 'how', 'does', 'explain', 'tell', 'about', 'the',
        ]));
    }

    private function general(string $query, string $locale, ?AssistantTurn $previous): array
    {
        $fallback = $this->local($locale === 'ru' ? 'Сейчас разговорный ответ недоступен. Поиск по каталогу и справка LibraryStroll доступны отдельно.'
            : 'The conversational reply is unavailable right now. You can still use catalog search and the LibraryStroll guide.');
        $key = config('ai.api_key');
        if (! config('ai.enabled') || ! is_string($key) || trim($key) === '') {
            return $fallback + ['fallback' => 'service_unavailable'];
        }
        $body = [
            'locale' => $locale,
            'query' => AssistantSearchDiagnostics::publicText($query, 560) ?? '',
            ...($previous === null ? [] : [
                'previous_question' => AssistantSearchDiagnostics::publicText($previous->user_query, 120),
                'previous_answer' => mb_strcut($previous->context_state['conversation_answer']['text'], 0, 320, 'UTF-8'),
            ]),
        ];
        if (isset($body['previous_answer'])) {
            $body['previous_answer'] = mb_substr($body['previous_answer'], 0, 180);
        }
        $fallback['requests'] = 1;
        $fallback['model_calls'] = null;
        try {
            $response = Http::baseUrl(config('ai.service_url'))->acceptJson()->withoutRedirecting()
                ->withHeaders(['X-AI-Service-Key' => $key])->connectTimeout(1)->timeout(6.5)
                ->post('/api/v1/assistant/conversation', $body);
            $fallback['model_calls'] = AssistantSearchDiagnostics::usage($response, ['Model-Calls'])['model_calls'] ?? null;
            $text = $response->successful() && strlen($response->body()) <= 4500 ? $response->json('text') : null;
        } catch (Throwable) {
            return $fallback + ['fallback' => 'service_unavailable'];
        }
        if (! is_string($text) || trim($text) === '' || mb_strlen($text) > 800 || preg_match('~<[^>]+>|https?://~i', $text)) {
            return $fallback + ['fallback' => $response->status() === 504 ? 'timeout' : 'unavailable'];
        }

        return ['answer' => ['text' => AssistantSearchDiagnostics::redactSecrets(trim($text)), 'origin' => 'model', 'sources' => []],
            'requests' => 1, 'model_calls' => $fallback['model_calls']];
    }

    private function local(string $text): array
    {
        return ['answer' => ['text' => $text, 'origin' => 'local', 'sources' => []], 'requests' => 0, 'model_calls' => 0];
    }
}
