<?php

namespace App\Http\Controllers;

use App\Http\Requests\AssistantArtworkRequest;
use App\Models\User;
use App\Services\AiService\AssistantFollowupResolver;
use App\Services\AiService\AssistantQueryUnderstanding;
use App\Services\Search\AssistantConversationHistory;
use App\Services\Search\AssistantArtworkSearch;
use App\Services\Search\AssistantCatalogSearch;
use App\Services\Search\AssistantConversationReply;
use App\Services\Search\AssistantDialogue;
use App\Services\Search\AssistantInformationalReply;
use App\Services\Search\AssistantIntent;
use App\Services\Search\AssistantIntentRouter;
use App\Services\Search\AssistantNaturalAnswer;
use App\Services\Search\AssistantNaturalClaims;
use App\Services\Search\AssistantProfileOptions;
use App\Services\Search\AssistantRagAnswer;
use App\Services\Search\AssistantSavedSources;
use App\Services\Search\AssistantSearchDiagnostics;
use App\Services\Search\AssistantSearchExplanation;
use App\Services\Search\AssistantSearchTopic;
use App\Services\Search\AssistantTurnContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class AssistantTurnController extends Controller
{
    public function __invoke(
        AssistantArtworkRequest $request,
        string $conversation,
        AssistantConversationHistory $history,
        AssistantTurnContext $context,
        AssistantFollowupResolver $resolver,
        AssistantRagAnswer $rag,
        AssistantSavedSources $sources,
        AssistantArtworkSearch $artworks,
        AssistantIntentRouter $router,
        AssistantQueryUnderstanding $understanding,
        AssistantDialogue $dialogue,
    ): JsonResponse {
        $user = $request->user();
        $data = $request->validated('payload');
        $query = $data['query'];
        $limit = $data['limit'] ?? 10;
        $execution = new AssistantSearchExplanation(new AssistantProfileOptions($data['search_profile'] ?? null, $data['answer_mode'] ?? null,
            openSemantics: ($data['semantic_policy'] ?? null) === 'open-v1', auto: ($data['semantic_policy'] ?? null) === 'auto-v1'));
        $trace = AssistantSearchDiagnostics::begin($request, $query);

        try {
            $started = $trace ? hrtime(true) : 0;
            $recent = $history->recentForTurn($user, $conversation);
            $trace?->stage('recent_history', $started, $recent->count());
            if (config('ai.assistant_dialogue_v2_enabled')) {
                return $this->contextual($user, $conversation, $query, $limit, $recent, $dialogue, $history, $rag, $sources, $artworks, $trace, $execution);
            }
            $classification = null;
            if (config('ai.assistant_intent_routing_enabled')) {
                $started = $trace ? hrtime(true) : 0;
                $classification = $router->route($query);
                $trace?->stage('intent', $started, $classification['llm_calls']);
            }
            $intent = $classification['intent'] ?? null;
            $depends = $intent?->usesContext() ?? $context->dependsOnHistory($query);
            $plan = null;
            $allowed = [];
            $contextReason = null;
            if ($intent === null || $depends) {
                [$plan, $allowed, $contextReason] = $this->resolveContext($query, $recent, $user, $context, $resolver,
                    requireSources: $intent !== null, trace: $trace);
            }

            $resolverAction = $plan['action'] ?? null;
            $action = match ($intent) {
                null => $this->legacyAction($resolverAction, $depends, $recent, $query, $context),
                AssistantIntent::SearchMedia => 'new_search',
                AssistantIntent::Followup, AssistantIntent::MediaQuestion => $resolverAction === 'use_previous' ? 'use_previous' : 'clarify',
                AssistantIntent::Clarify => 'clarify',
                default => 'informational',
            };
            if ($trace) {
                $trace->data['dialogue'] = ['resolver_action' => $resolverAction, 'depends_on_history' => $depends, 'action' => $action];
                if ($classification !== null) {
                    $trace->intent($classification, $action, $depends ? $contextReason : null);
                }
            }
            $structure = null;
            $parsed = null;
            if ($intent === AssistantIntent::SearchMedia && config('ai.assistant_query_understanding_enabled')) {
                $started = $trace ? hrtime(true) : 0;
                $parsed = $understanding->extract($query);
                $trace?->queryUnderstanding($query, $parsed, $started);
                $structure = $parsed['structure'];
                $execution->parsed($structure, $parsed['method']);
            }
            $replyCode = $action === 'informational' ? AssistantInformationalReply::code($intent, $query) : null;
            $selected = $action === 'use_previous' ? array_intersect_key($allowed, array_fill_keys($plan['source_refs'], true)) : [];
            $result = match ($action) {
                'use_previous' => $rag->previous($query, $limit, $user, array_merge(...array_values($selected))),
                'new_search' => $rag->search($query, $limit, $user, $structure, structureAttempted: $parsed !== null, execution: $execution),
                default => ['status' => $replyCode === null ? 'clarification_required' : 'informational',
                    'answer' => [], 'sources' => [], 'references' => [], 'scope' => []],
            };

            $explanation = $execution->finish($action, $result);
            $diagnostics = $trace?->finish($user, $result['status'], $result['sources'], $artworks);
            $turn = $history->appendTurn($user, $conversation, $query, $result['status'], $limit, $result['references'],
                expectedSequence: $recent->first()?->sequence ?? 0, verify: fn () => $sources->confirm($result, $user),
                diagnostics: $diagnostics,
                fallbackSourceIds: $result['status'] === 'ok' || $replyCode !== null ? null : array_column($result['sources'], 'artwork_id'),
                replyCode: $replyCode, execution: $explanation);

            return response()->json(['turn_id' => $turn->id, 'sequence' => $turn->sequence, ...AssistantRagAnswer::payload($result),
                ...$turn->replyPayload(), ...$turn->executionPayload(),
                ...($trace ? ['diagnostics' => $diagnostics] : [])], 201);
        } catch (HttpExceptionInterface|ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            Log::warning('Assistant turn could not be completed.', ['exception_type' => $error::class]);

            return response()->json(['message' => 'Assistant turn could not be completed safely.'], 503);
        }
    }

    private function contextual(
        User $user, string $conversation, string $query, int $limit, Collection $recent,
        AssistantDialogue $dialogue, AssistantConversationHistory $history, AssistantRagAnswer $rag,
        AssistantSavedSources $sources, AssistantArtworkSearch $artworks, ?AssistantSearchDiagnostics $trace,
        AssistantSearchExplanation $execution,
    ): JsonResponse {
        $sequence = $recent->first()?->sequence ?? 0;
        $started = hrtime(true);
        $reliable = $execution->options->usesGroundedVersion('1.2');
        $catalogSearch = app(AssistantCatalogSearch::class);
        $priorTheme = $recent->first()?->context_state['theme'] ?? null;
        $relativeCatalog = $execution->options->auto ? $catalogSearch->contextual($query, $priorTheme['catalog'] ?? null) : null;
        $catalog = $execution->options->auto ? ($relativeCatalog ?? $catalogSearch->parse($query)) : null;
        $isQuestion = $execution->options->auto && app(AssistantConversationReply::class)->question($query);
        $named = $reliable && $catalog === null && ! $isQuestion ? $rag->namedQuery($query, $user) : null;
        $plan = $dialogue->plan($query, $recent, $sequence + 1, exactTitle: $catalog !== null || $named !== null, reliable: $reliable,
            openSemantics: $execution->options->openSemantics, auto: $execution->options->auto);
        if ($relativeCatalog['unresolved'] ?? false) {
            $plan = [...$plan, 'action' => 'clarify', 'reason' => 'ambiguous_catalog_identity',
                'theme' => $priorTheme, 'anchor' => $recent->first()?->context_state['anchor'] ?? null];
        } elseif ($relativeCatalog !== null) {
            $plan = [...$plan, 'action' => 'refine_search', 'theme' => [
                ...$priorTheme, 'last' => $sequence + 1, 'seen' => [], 'catalog' => $relativeCatalog,
                'effective' => $relativeCatalog['visual'].' · '.$relativeCatalog['value'],
            ], 'reason' => null, 'anchor' => $recent->first()?->context_state['anchor'] ?? null];
            unset($plan['theme']['catalog_visual_topic']);
        }
        $conversationReply = $plan['conversation'] ?? null;
        $requested = $action = $plan['action'];
        $reply = $plan['reply'] ?? null;
        $effective = null;
        $searched = false;
        $previousProfile = null;
        $trace?->stage('dialogue_plan', $started, $plan['classification']['llm_calls'] ?? 0);
        $trace?->stage('intent', $started, $plan['classification']['llm_calls'] ?? 0);
        if (in_array($action, ['new_search', 'refine_search', 'continue_search'], true)) {
            $theme = $plan['theme'];
            $remaining = AssistantSearchTopic::MAX_SEEN - count($theme['seen']);
            $effective = $theme['effective'];
            if ($remaining <= 0) {
                $plan['reason'] = 'theme_limit';
                $result = AssistantDialogue::result('clarification_required');
            } else {
                $previousProfile = $action === 'continue_search' ? ($theme['search_profile'] ?? null) : null;
                $plan['theme']['search_profile'] = $execution->options->search ?? 'server_default';
                $catalog = $action === 'new_search' ? $catalog : ($theme['catalog'] ?? null);
                $more = $action === 'continue_search' || ($action === 'refine_search'
                    && preg_match('~(?:покажи ещ[её]|show more)[.!? ]*$~iu', $query));
                $excluded = $more ? $theme['seen'] : [];
                if ($catalog !== null && ! $execution->options->auto) {
                    $plan['reason'] = 'catalog_requires_auto';
                    $result = AssistantDialogue::result('clarification_required') + ['retrieval_skipped' => true];
                } elseif ($catalog !== null) {
                    $plan['theme']['catalog'] = $catalog;
                    $result = $rag->catalog($catalog, min($limit, $remaining), $user, $excluded, $execution);
                    if (isset($result['catalog_identity'])) {
                        $plan['theme']['catalog']['identity'] = $result['catalog_identity'];
                    }
                    if ($result['catalog_ambiguous'] ?? false) {
                        $plan['reason'] = 'ambiguous_catalog_identity';
                    }
                } else {
                    $result = $named !== null && $action === 'new_search'
                        ? $rag->title($named, min($limit, $remaining), $user, $execution)
                        : $rag->search($effective, min($limit, $remaining), $user, excludedIds: $excluded, execution: $execution);
                }
                $searched = ! ($result['retrieval_skipped'] ?? false);
                if ($action === 'continue_search') {
                    $plan['used_turn'] = $theme['last'];
                    if ($result['status'] === 'no_results') {
                        $plan['reason'] = 'search_exhausted';
                    }
                }
            }
        } elseif (in_array($action, ['filter_previous', 'describe_previous', 'compare_previous', 'similar_previous'], true)) {
            $result = $dialogue->previous($plan, $query, $limit, $user, $conversation, $execution->options->naturalMode, $execution);
        } else {
            $result = AssistantDialogue::result(match ($action) {
                'informational' => 'informational',
                'unavailable' => 'query_processing_unavailable',
                default => 'clarification_required',
            });
        }
        if ($result['status'] === 'clarification_required') {
            $action = 'clarify';
        }
        if ($trace) {
            $classification = $plan['classification'] ?? ['intent' => $plan['intent'] ?? AssistantIntent::Clarify, 'method' => 'dialogue_rule',
                'llm_calls' => 0, 'ms' => 0, 'requests' => 0, 'tokens' => [], 'fallback_reason' => null];
            $trace->intent($classification, $action, $plan['reason']);
            $edit = $plan['edit'] ?? null;
            if ($edit !== null) {
                $edit['value'] = AssistantSearchDiagnostics::publicText($edit['value'], 160);
            }
            $trace->data['dialogue'] = [
                'action' => $action, 'requested_action' => $requested, 'resolver_action' => null,
                'effective_query' => AssistantSearchDiagnostics::publicText($effective, 2000),
                'previous_turn' => $plan['used_turn'] ?? null, 'resolved' => $plan['resolved'] ?? [],
                'edit' => $edit, 'reason' => $plan['reason'],
                'excluded_repeats' => $trace->data['dialogue']['excluded_repeats'] ?? 0,
                'retrieval_started' => $searched || ($action === 'similar_previous' && ! ($result['retrieval_skipped'] ?? false)),
                'llm_calls' => $classification['llm_calls'],
                'processing_ms' => round((hrtime(true) - $started) / 1e6, 2),
            ];
        }
        $matches = array_column($result['answer'], 'match', 'source_ref');
        foreach ($result['sources'] as $index => &$source) {
            $source['position'] = $index + 1;
            if ($execution->options->openSemantics && ! isset($source['match_group'])) {
                $group = match ($matches[$source['source_ref']] ?? null) {
                    'supported' => 'confirmed',
                    'partial' => 'possible',
                    default => ($result['adaptive_unverified'] ?? false) ? 'unverified' : null,
                };
                if ($group !== null) {
                    $source['match_group'] = $group;
                }
            }
        }
        unset($source);
        $natural = null;
        $metrics = null;
        $naturalPayload = [];
        $mode = $execution->options->naturalMode;
        if ($conversationReply === null && AssistantNaturalClaims::enabled($mode)) {
            $start = hrtime(true);
            [$natural, $metrics] = app(AssistantNaturalAnswer::class)->plan(
                $result, $query, $effective, $action, $plan['reason'], $reply, $mode);
            $metrics['ms'] = AssistantSearchDiagnostics::ms($start);
            $trace?->stage('natural_generation', $start, $metrics['model_calls'], $metrics);
        }
        if ($conversationReply !== null) {
            $execution->conversation($conversationReply, AssistantSearchDiagnostics::ms($started));
        }
        $explanation = $execution->finish($action, $result, $metrics, $previousProfile);
        $diagnostics = $trace?->finish($user, $result['status'], $result['sources'], $artworks);
        $turn = $history->appendTurn($user, $conversation, $query, $result['status'], $limit, $result['references'],
            expectedSequence: $sequence, verify: function () use ($sources, $result, $user, $natural, &$naturalPayload) {
                $displayed = $sources->confirm($result, $user, remember: true);
                if ($natural !== null) {
                    $resolved = $sources->resolve(AssistantNaturalAnswer::dependencies($natural), $user);
                    $naturalPayload = AssistantNaturalAnswer::render($natural, $result, $resolved);
                }

                return $displayed;
            },
            diagnostics: $diagnostics, replyCode: $reply, contextState: [
                'theme' => $plan['theme'], 'anchor' => $plan['anchor'], 'searched' => $searched,
                'action' => $action, 'notice' => $plan['reason'],
                ...array_intersect_key($result, ['similar_anchor' => true]),
                ...(in_array($action, ['refine_search', 'continue_search'], true) && $effective !== null
                    ? ['applied_query' => AssistantSearchDiagnostics::publicText($effective, 2000)] : []),
                ...($natural === null ? [] : ['natural' => $natural]),
                ...($conversationReply === null ? [] : ['conversation_answer' => $conversationReply['answer']]),
            ], execution: $explanation);

        return response()->json(['turn_id' => $turn->id, 'sequence' => $turn->sequence, ...AssistantRagAnswer::payload($result),
            ...$turn->replyPayload(), ...$turn->contextPayload(), ...$naturalPayload, ...$turn->executionPayload(),
            ...($trace ? ['diagnostics' => $diagnostics] : [])], 201);
    }

    private function resolveContext(
        string $query, Collection $recent, User $user, AssistantTurnContext $context,
        AssistantFollowupResolver $resolver, bool $requireSources, ?AssistantSearchDiagnostics $trace,
    ): array {
        if ($recent->isEmpty()) {
            return [null, [], 'no_history'];
        }
        if (! config('ai.assistant_context_enabled')) {
            return [null, [], 'context_disabled'];
        }
        $started = $trace ? hrtime(true) : 0;
        [$payload, $allowed] = $context->prepare($query, $recent, $user);
        $trace?->stage('resolver_context', $started, count($payload['facts']), ['previous_queries' => count($payload['previous_queries'])]);
        if ($payload['facts'] === [] && ($requireSources || $payload['previous_queries'] === [])) {
            return [null, [], 'no_verified_sources'];
        }
        $started = $trace ? hrtime(true) : 0;
        $plan = $resolver->resolve($payload);
        $trace?->stage('resolver', $started, $plan === null ? null : count($plan['source_refs']));
        if ($plan === null) {
            $trace?->error('resolver', 'local_dialogue_rules');
        }
        $reason = match ($plan['action'] ?? null) {
            'use_previous' => null,
            null => 'resolver_unavailable',
            default => 'unresolved_reference',
        };

        return [$plan, $allowed, $reason];
    }

    private function legacyAction(?string $action, bool $depends, Collection $recent, string $query, AssistantTurnContext $context): string
    {
        if ($action === 'use_previous') {
            return 'use_previous';
        }
        $canSearch = ! $depends && ($action === 'new_search'
            || ($action === null && ($recent->isEmpty() || $context->independent($query))));

        return $canSearch ? 'new_search' : 'clarify';
    }
}
