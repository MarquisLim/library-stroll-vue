<?php

namespace App\Services\Search;

use App\Models\Artwork;
use App\Models\AssistantTurn;
use App\Models\User;
use App\Services\AiService\AssistantQueryRules;
use App\Services\AiService\AssistantRagContext;
use App\Services\AiService\AssistantRagEvidence;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class AssistantDialogue
{
    private const ORDINALS = [
        1 => 'перв\pL*|first|1st', 2 => 'втор\pL*|second|2nd', 3 => 'трет\pL*|third|3rd', 4 => 'четв[её]рт\pL*|fourth|4th',
        5 => 'пят\pL*|fifth|5th', 6 => 'шест\pL*|sixth|6th', 7 => 'седьм\pL*|seventh|7th', 8 => 'восьм\pL*|eighth|8th',
        9 => 'девят\pL*|ninth|9th', 10 => 'десят\pL*|tenth|10th', -1 => 'последн\pL*|last',
    ];

    public function __construct(
        private AssistantIntentRouter $router,
        private AssistantTurnContext $context,
        private AssistantArtworkSearch $search,
        private AssistantRagContext $facts,
        private AssistantPreviousDates $dates,
        private AssistantConversationHistory $history,
    ) {}

    public function plan(string $query, Collection $recent, int $sequence, bool $exactTitle = false, bool $reliable = false,
        bool $openSemantics = false, bool $auto = false): array
    {
        $state = $recent->first()?->context_state ?? [];
        $plan = ['action' => 'clarify', 'classification' => null, 'reason' => null,
            'theme' => $state['theme'] ?? null, 'anchor' => $state !== [] ? ($state['anchor'] ?? null) : $this->legacyAnchor($recent)];
        $query = AssistantQueryRules::withoutSpeaker($query);
        $text = mb_trim(Str::squish($query), " \t.,!?…");
        $rule = $this->router->dialogueRule($query);
        if ($auto && $rule === AssistantIntent::Capabilities) {
            $conversation = app(AssistantConversationReply::class)->route($query, $recent->first());
            if ($conversation !== null) {
                return [...$plan, 'action' => 'informational', 'intent' => $rule, 'conversation' => $conversation];
            }
        }
        if ($rule !== null && ! in_array($rule, [AssistantIntent::SearchMedia, AssistantIntent::Clarify], true)) {
            return $this->intent($plan, $rule, $query);
        }
        $ordinalContext = preg_match('/\b(?:картин\pL*|фото\pL*|работ\pL*|изображени\pL*|рисун\pL*|карточк\pL*|image\pL*|picture\pL*|work\pL*|result\pL*|card\pL*|one)\b/iu', $text);
        $comparison = (bool) preg_match('/\b(?:сравни\pL*|разница между|чем отлича\pL*|compare|difference between|how do .{1,64} differ)\b/iu', $text);
        $filter = (bool) preg_match('/\b(?:каки[ея] из (?:них|этих|показанных|предыдущих)|котор\pL* из (?:них|этих)|среди (?:них|показанных)|(?:which|any) (?:of (?:them|these|those)|ones)|among (?:these|them))\b/iu', $text);
        $about = (bool) preg_match('/\b(?:расскажи\pL*|опиши\pL*|что (?:на|изображено|за)|когда|кто автор|в каком году|describe|tell me about|what(?: is|’s|\x27s) (?:in|on)|when|who (?:made|created|painted)|what year)\b/iu', $text);
        $positions = $this->positions($text, $ordinalContext || $about || $comparison);
        $quoted = $about && preg_match('/[«“"]([^»”"]{1,160})[»”"]/u', $query, $title) ? $title[1] : null;
        $deictic = $this->context->dependsOnHistory($query)
            || ($about && preg_match('/\b(?:он[ао]?|е[её]|н[её][мй]|it)\b/iu', $text));
        if ($openSemantics && preg_match('/\A(?:найди похожие по метаданным на работу|find metadata matches for image)\s*#\s*([1-9]|1\d|20)\z/iu', $text, $match)) {
            return [...$plan, 'action' => 'similar_previous', 'intent' => AssistantIntent::MediaQuestion,
                'positions' => [(int) $match[1]], 'title' => null, 'turn' => null, 'all' => false];
        }
        if (preg_match('/\b(?:похож\pL*|similar|like)\b/iu', $text) && ($positions !== [] || $deictic)) {
            return [...$plan, 'reason' => 'visual_similarity_unavailable'];
        }
        if (($comparison && (! $auto || $plan['anchor'] !== null || $positions !== [] || $deictic)) || $filter || $quoted !== null
            || ($positions !== [] && ($ordinalContext || $about)) || ($deictic && $about)) {
            $turn = preg_match('/\b(?:из (?:ответа|хода)|from (?:answer|turn))\s+(\d{1,4})\b/iu', $query, $match) ? (int) $match[1] : null;

            return [...$plan, 'action' => $comparison ? 'compare_previous' : ($filter ? 'filter_previous' : 'describe_previous'),
                'intent' => AssistantIntent::MediaQuestion, 'positions' => $positions, 'title' => $quoted, 'turn' => $turn,
                'all' => $filter || (bool) preg_match('/\b(?:эти (?:работы|изображения|картинки)|these (?:works|images|pictures))\b/iu', $text)];
        }
        if (preg_match('/\A(?:(?:а|and)\s+)?(?:ещ[её](?: варианты| результаты| похожие)?|покажи(?:те)? (?:ещ[её]|другие|похожие)(?: (?:работы|изображения|варианты|результаты))?|есть (?:ещ[её]|похожие|другие)(?: (?:работы|изображения|варианты|результаты))?|другие варианты|(?:show(?: me)? )?(?:more|another|other results|similar ones|more like these|more images|more results|some more|different results)|any (?:more|other results|similar ones)|what else)\z/iu', $text)) {
            return $plan['theme'] === null ? [...$plan, 'reason' => 'missing_topic']
                : [...$plan, 'action' => 'continue_search', 'intent' => AssistantIntent::Followup];
        }
        if ($auto && $plan['theme'] !== null && ($refinement = AssistantHeadwear::refine($query, $plan['theme'], $sequence)) !== null) {
            return [...$plan, ...$refinement, 'action' => 'refine_search', 'intent' => AssistantIntent::Followup,
                'used_turn' => $plan['theme']['last']];
        }
        $recovery = config('ai.assistant_query_recovery_enabled');
        $standaloneBackground = $recovery && $plan['theme'] === null && AssistantQueryRules::backgroundOnly($query);
        if (! $standaloneBackground && ($edit = AssistantSearchTopic::edit($query, $plan['theme'])) !== null) {
            if ($plan['theme'] === null) {
                return [...$plan, 'reason' => 'missing_topic'];
            }
            $theme = isset($plan['theme']['catalog'])
                ? $this->refineCatalog($plan['theme'], $edit, $sequence)
                : AssistantSearchTopic::apply($plan['theme'], $edit, $sequence);

            return $theme === null ? [...$plan, 'reason' => 'ambiguous_refinement']
                : [...$plan, 'action' => 'refine_search', 'intent' => AssistantIntent::Followup, 'used_turn' => $plan['theme']['last'], 'theme' => $theme, 'edit' => $edit];
        }
        if ($auto && ! $exactTitle && ($conversation = app(AssistantConversationReply::class)->route($query, $recent->first())) !== null) {
            return [...$plan, 'action' => 'informational', 'conversation' => $conversation];
        }
        if ($deictic || $positions !== [] && $about || preg_match('/\A(?:только|лучше|вместо|убери|лишь|а если|only|instead|make (?:it|them)|remove (?:the|that)|preferably|what about a different)\b/iu', $text)) {
            return [...$plan, 'reason' => 'ambiguous_reference'];
        }
        if ($exactTitle) {
            $plan = $this->intent($plan, AssistantIntent::SearchMedia, $query);
        } elseif ($rule !== null) {
            $plan = $this->intent($plan, $rule, $query);
        } elseif ($openSemantics && ($this->router->explicitMediaSearch($query)
            || ($auto && ($this->router->independentRequest($query) || AssistantHeadwear::local($query) !== null)))) {
            $plan = $this->intent($plan, AssistantIntent::SearchMedia, $query);
        } else {
            $previousSubject = isset($plan['theme']['effective']) && ! ($recovery && $this->router->independentRequest($query))
                ? Str::limit($plan['theme']['effective'], 160, '') : null;
            $plan['classification'] = $this->router->route($query, $previousSubject);
            $plan = $this->intent($plan, $plan['classification']['intent'], $query);
            if ($openSemantics && $plan['action'] === 'clarify' && ! $deictic) {
                $plan = [...$plan, 'action' => 'new_search', 'reason' => null];
            } elseif ($reliable && $plan['action'] === 'clarify' && $plan['classification']['method'] === 'fallback'
                && in_array($plan['classification']['fallback_reason'], ['service_key_missing', 'service_disabled', 'service_unavailable', 'transport_failure', 'timeout'], true)) {
                $plan['action'] = 'unavailable';
                $plan['reason'] = null;
            }
        }
        if ($plan['action'] === 'new_search') {
            $plan['anchor'] = null;
            $plan['theme'] = AssistantSearchTopic::start($query, $sequence);
        }

        return $plan;
    }

    private function refineCatalog(array $theme, array $edit, int $sequence): ?array
    {
        $catalog = $theme['catalog'];
        $base = $theme['catalog_visual_topic'] ?? AssistantSearchTopic::start($catalog['visual'], $theme['start']);
        $updated = $catalog['visual'] === '' && $edit['value'] !== null
            ? AssistantSearchTopic::start($edit['value'], $sequence) : AssistantSearchTopic::apply($base, $edit, $sequence);
        if ($updated === null) {
            return null;
        }
        $catalog['visual'] = $updated['effective'];
        $theme['effective'] = $theme['original'].' · '.$updated['effective'];
        $theme['last'] = $sequence;
        $theme['catalog_visual_topic'] = $updated;
        $theme['catalog'] = $catalog;

        return $theme;
    }

    private function intent(array $plan, AssistantIntent $intent, string $query): array
    {
        return match ($intent) {
            AssistantIntent::SearchMedia => [...$plan, 'action' => 'new_search', 'intent' => $intent],
            AssistantIntent::Followup, AssistantIntent::MediaQuestion, AssistantIntent::Clarify => [...$plan, 'reason' => 'ambiguous_subject', 'intent' => $intent],
            default => [...$plan, 'action' => 'informational', 'intent' => $intent, 'reply' => AssistantInformationalReply::code($intent, $query)],
        };
    }

    public function previous(array &$plan, string $query, int $limit, User $user, string $conversation, ?string $answerMode = null,
        ?AssistantSearchExplanation $execution = null): array
    {
        $anchor = $plan['anchor'];
        if ($plan['turn'] !== null) {
            $turn = $this->history->findTurnAt($user, $conversation, $plan['turn']);
            $anchor = $turn === null ? null : $this->anchorForTurn($turn);
        }
        $plan['used_turn'] = $anchor['sequence'] ?? null;
        if (($anchor['cards'] ?? []) === []) {
            return $this->empty('clarification_required', $plan, 'ambiguous_reference');
        }
        $cards = $anchor['cards'];
        $selected = $plan['positions'];
        $selected = array_values(array_unique(array_map(fn ($position) => $position === -1 ? count($cards) : $position, $selected)));
        if ($selected === [] && $plan['title'] === null) {
            if ($plan['all']) {
                $selected = range(1, count($cards));
            } elseif (count($cards) === 1 && $plan['action'] === 'describe_previous') {
                $selected = [1];
            } else {
                return $this->empty('clarification_required', $plan, 'ambiguous_reference');
            }
        }
        if (array_diff($selected, range(1, count($cards))) !== []) {
            return $this->empty('clarification_required', $plan, 'card_unavailable');
        }
        if ($plan['title'] !== null) {
            $selected = range(1, count($cards));
        }
        $works = $this->search->visible(collect($selected)->map(fn ($pos) => $cards[$pos - 1]['id']), $user, withMetadata: true)->keyBy('id');
        if ($plan['title'] !== null) {
            $selected = array_values(array_filter($selected, fn ($pos) => $works->has($cards[$pos - 1]['id'])
                && Str::lower($works->get($cards[$pos - 1]['id'])->title ?? '') === Str::lower($plan['title'])));
            if (count($selected) !== 1) {
                return $this->empty('clarification_required', $plan, 'ambiguous_reference');
            }
        }
        if ($plan['action'] === 'compare_previous' && (count($selected) < 2 || count($selected) > min(5, $limit))) {
            return $this->empty('clarification_required', $plan, 'comparison_needs_cards');
        }

        $result = self::result('ok');
        $started = hrtime(true);
        foreach ($selected as $position) {
            $card = $cards[$position - 1];
            $work = $works->get($card['id']);
            $snapshot = $work === null ? null : $this->facts->snapshot($work);
            if ($snapshot === null || $card['revision'] === null || ! hash_equals($card['revision'], $snapshot['revision'])
                || (isset($card['catalog']) && ! app(AssistantCatalogSearch::class)->currentIds($card['catalog'], collect([$card['id']]))->containsStrict($card['id']))
                || (isset($card['evidence_version']) && (! hash_equals($card['evidence_sha256'], AssistantCanonicalEvidence::compactDigest(
                    AssistantCanonicalEvidence::fingerprint(AssistantCanonicalEvidence::snapshot($work, $snapshot, $card['evidence_version']))))
                    || ! hash_equals($card['fact_sha256'], hash('sha256', $snapshot['facts'][$card['fact_ref']]['value'] ?? ''))))) {
                if ($plan['action'] === 'filter_previous' && $plan['positions'] === []) {
                    $plan['reason'] = 'details_limited';
                    continue;
                }
                return $this->empty('clarification_required', $plan, 'card_unavailable');
            }
            $plan['resolved'][] = ['artwork_id' => $work->id, 'position' => $position];
            AssistantSearchDiagnostics::current()?->candidate($work->id, []);
            if ($plan['action'] === 'similar_previous') {
                return $this->search->similar($work, $snapshot['revision'], $user, $limit, $execution);
            }
            $facts = $snapshot['facts'];
            if (! $snapshot['vision']) {
                unset($facts['f3']); // Do not describe text-only AI metadata as a visual observation.
            }
            $topic = $plan['turn'] === null ? ($plan['theme']['subject'] ?? null) : null;
            $specific = $this->matchingFact($query, $work, $snapshot, $facts, $topic);
            $asksSpecific = (bool) preg_match('/\b(?:цвет\pL*|фон\pL*|когда|год\pL*|век\pL*|дат\pL*|color|colour|when|year|century|date|background|backdrop)\b/iu', $query);
            if ($plan['action'] === 'filter_previous') {
                if ($specific === null) {
                    $plan['reason'] = 'details_limited';
                    continue;
                }
                $ref = $specific;
            } else {
                $ref = $specific ?? (isset($facts['f3']) ? 'f3' : (isset($facts['f2']) ? 'f2' : 'f1'));
                if ($specific === null && ($asksSpecific || $plan['action'] === 'compare_previous')) {
                    $plan['reason'] = 'details_limited';
                }
            }
            if (! isset($facts[$ref]) || count($result['sources']) === min($limit, 5)) {
                $plan['reason'] = 'details_limited';
                continue;
            }
            $source = 's'.(count($result['sources']) + 1);
            $result['sources'][] = ['source_ref' => $source, ...AssistantArtworkSearch::card($work)];
            $result['answer'][] = ['source_ref' => $source, 'fact_ref' => $ref, 'text' => $this->facts->render($ref, $facts[$ref]['value'], query: $query)];
            $result['references'][] = AssistantSavedSources::reference($work, $snapshot, $ref);
            if (isset($card['catalog'])) {
                $result['references'][array_key_last($result['references'])]['catalog'] = $card['catalog'];
            }
            if (AssistantNaturalClaims::enabled($answerMode)) {
                $offers = app(AssistantNaturalClaims::class)->previous($query, $plan['action'], $source, $work, $snapshot,
                    expanded: $execution?->options->auto ?? false);
                $result['natural_claims'] = [...($result['natural_claims'] ?? []), ...$offers];
            }
        }
        AssistantSearchDiagnostics::current()?->stage('previous_sources', $started, count($plan['resolved'] ?? []));
        if ($execution?->options->auto && $plan['reason'] === 'details_limited'
            && array_any($result['natural_claims'] ?? [], fn ($claim) => $claim['kind'] === 'visual_summary')) {
            $plan['reason'] = null;
        }

        return $result['answer'] === [] ? $this->empty('insufficient_evidence', $plan, 'details_limited') : $result;
    }

    private function matchingFact(string $query, Artwork $work, array $snapshot, array $facts, ?string $topic): ?string
    {
        if (preg_match('/\b(?:когда|век\pL*|дат\pL*|год\pL*|when|century|date|year|\d{4})\b/iu', $query)) {
            if (! isset($facts['f2'])) {
                return null;
            }
            $entry = ['reference' => AssistantSavedSources::reference($work, $snapshot, 'f2'), 'fact' => $facts['f2']];

            return $this->dates->evidence($query, [$entry]) === [] ? null : 'f2';
        }

        return AssistantRagEvidence::previousColor($query, $facts, $topic);
    }

    private function positions(string $text, bool $ordinalContext): array
    {
        $positions = [];
        foreach (self::ORDINALS as $position => $pattern) {
            preg_match_all('~\b(?:'.$pattern.')\b~iu', $text, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[0] as [, $offset]) {
                if ($position !== -1 || $ordinalContext) {
                    $positions[$offset] = $position;
                }
            }
        }
        preg_match_all('/(?:#\s*|\b(?:card|picture|image|работа|изображение|карточка|картинка)\s+№?\s*)(\d{1,2})(?!\d)/iu', $text, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[1] as [$number, $offset]) {
            $positions[$offset] = (int) $number;
        }
        ksort($positions);

        return array_values($positions);
    }

    private function legacyAnchor(Collection $recent): ?array
    {
        foreach ($recent as $turn) {
            if ($turn->citations() !== [] || ($turn->fallback_source_ids ?? []) !== []) {
                return $this->anchorForTurn($turn);
            }
        }

        return null;
    }

    private function anchorForTurn(AssistantTurn $turn): ?array
    {
        if ($turn->context_state !== null) {
            return ['sequence' => $turn->sequence, 'cards' => $turn->context_state['displayed']];
        }
        // Legacy citation order could differ from the displayed search order.
        $citations = collect($turn->citations())->unique('artwork_id');
        if ($citations->count() !== 1) {
            return null;
        }
        $only = $citations->first();

        return ['sequence' => $turn->sequence, 'cards' => [[
            'id' => $only['artwork_id'], 'revision' => $only['revision_hash'],
            ...(isset($only['evidence_version']) ? array_intersect_key($only,
                ['evidence_version' => true, 'evidence_sha256' => true, 'fact_ref' => true, 'fact_sha256' => true]) : []),
        ]]];
    }

    private function empty(string $status, array &$plan, string $reason): array
    {
        $plan['reason'] = $reason;

        return self::result($status);
    }

    public static function result(string $status): array
    {
        return ['status' => $status, 'answer' => [], 'sources' => [], 'references' => [], 'scope' => []];
    }
}
