<?php

use App\Services\Search\AssistantPreset;
use Illuminate\Support\Env;

$settings = [
    'collection_url' => env('OLLAMA_BASE_URL'),
    'collection_model' => env('OLLAMA_CHAT_MODEL', 'qwen3:8b'),
    'enabled' => (bool) env('AI_SERVICE_ENABLED', false),
    'assistant_enabled' => (bool) env('AI_ASSISTANT_ENABLED', false),
    'assistant_llm_enabled' => (bool) env('AI_ASSISTANT_LLM_ENABLED', false),
    'assistant_rag_enabled' => (bool) env('AI_ASSISTANT_RAG_ENABLED', false),
    'assistant_rag_evidence_enabled' => (bool) env('AI_ASSISTANT_RAG_EVIDENCE_ENABLED', false),
    'assistant_rag_selection_enabled' => (bool) env('AI_ASSISTANT_RAG_SELECTION_ENABLED', false),
    'assistant_rag_semantic_qualification_enabled' => (bool) env('AI_ASSISTANT_RAG_SEMANTIC_QUALIFICATION_ENABLED', false),
    'assistant_rag_preselection' => env('AI_ASSISTANT_RAG_PRESELECTION', 'off'),
    'assistant_rag_full_evidence' => env('AI_ASSISTANT_RAG_FULL_EVIDENCE', 'off'),
    'assistant_vision_v1_matching_enabled' => (bool) env('AI_ASSISTANT_VISION_V1_MATCHING_ENABLED', false),
    'assistant_rag_partial_policy' => env('AI_ASSISTANT_RAG_PARTIAL_POLICY', 'mixed'),
    'assistant_attribute_retrieval_enabled' => (bool) env('AI_ASSISTANT_ATTRIBUTE_RETRIEVAL_ENABLED', false),
    'assistant_attribute_rrf_profile_enabled' => (bool) env('AI_ASSISTANT_ATTRIBUTE_RRF_PROFILE_ENABLED', false),
    'assistant_attribute_fusion' => env('AI_ASSISTANT_ATTRIBUTE_FUSION', 'reserve'),
    'assistant_attribute_full_summary_enabled' => (bool) env('AI_ASSISTANT_ATTRIBUTE_FULL_SUMMARY_ENABLED', false),
    'assistant_history_enabled' => (bool) env('AI_ASSISTANT_HISTORY_ENABLED', false),
    'assistant_context_enabled' => (bool) env('AI_ASSISTANT_CONTEXT_ENABLED', false),
    'assistant_dialogue_v2_enabled' => (bool) env('AI_ASSISTANT_DIALOGUE_V2_ENABLED', false),
    'assistant_natural_mode' => env('AI_ASSISTANT_NATURAL_MODE', 'off'),
    'assistant_answer_planning_enabled' => (bool) env('AI_ASSISTANT_NATURAL_ENABLED', false),
    'assistant_intent_routing_enabled' => (bool) env('AI_ASSISTANT_INTENT_ROUTING_ENABLED', false),
    'assistant_query_understanding_enabled' => (bool) env('AI_ASSISTANT_QUERY_UNDERSTANDING_ENABLED', false),
    'assistant_query_recovery_enabled' => (bool) env('AI_ASSISTANT_QUERY_RECOVERY_ENABLED', false),
    'assistant_constraint_reranking_enabled' => (bool) env('AI_ASSISTANT_CONSTRAINT_RERANKING_ENABLED', false),
    'assistant_constraint_depth' => (int) env('AI_ASSISTANT_CONSTRAINT_DEPTH', 20),
    'assistant_constraint_strength' => (float) env('AI_ASSISTANT_CONSTRAINT_STRENGTH', 0.5),
    'assistant_lexical_metadata_enabled' => (bool) env('AI_ASSISTANT_LEXICAL_METADATA_ENABLED', false),
    'assistant_debug_enabled' => (bool) env('AI_ASSISTANT_DEBUG_ENABLED', false),
    'assistant_llm_timeout' => (float) env('AI_ASSISTANT_LLM_TIMEOUT', 15),
    'assistant_history' => [
        'retention_days' => filter_var(env('AI_ASSISTANT_HISTORY_RETENTION_DAYS', 0), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 3650],
        ]) ?: 0,
        'max_conversations' => min(200, max(1, (int) env('AI_ASSISTANT_HISTORY_MAX_CONVERSATIONS', 20))),
        'max_turns' => min(1000, max(1, (int) env('AI_ASSISTANT_HISTORY_MAX_TURNS', 100))),
        'max_query_chars' => min(500, max(1, (int) env('AI_ASSISTANT_HISTORY_MAX_QUERY_CHARS', 500))),
        'max_reference_bytes' => min(8192, max(2, (int) env('AI_ASSISTANT_HISTORY_MAX_REFERENCE_BYTES', 2048))),
        'page_size' => min(50, max(1, (int) env('AI_ASSISTANT_HISTORY_PAGE_SIZE', 20))),
    ],

    'service_url' => env('AI_SERVICE_URL', 'http://127.0.0.1:8001'),

    'api_key' => env('AI_SERVICE_API_KEY'),

    'timeout' => (int) env('AI_SERVICE_TIMEOUT', 180),

    'connect_timeout' => (int) env('AI_SERVICE_CONNECT_TIMEOUT', 10),

    'retry_times' => (int) env('AI_SERVICE_RETRY_TIMES', 2),

    'retry_sleep' => (int) env('AI_SERVICE_RETRY_SLEEP', 500),

    'queue' => env('AI_PROCESSING_QUEUE', 'ai'),
    'cleanup_replay_enabled' => env('AI_CLEANUP_REPLAY_ENABLED', false) === true,
    'prune_expired_proposals' => env('AI_PRUNE_EXPIRED_PROPOSALS', false) === true,

    'schema_version' => (int) env('AI_METADATA_SCHEMA_VERSION', 1),

    'prompt_version' => (int) env('AI_PROMPT_VERSION', 1),

    'auto_analyze_on_publish' => (bool) env('AI_AUTO_ANALYZE_ON_PUBLISH', true),

    'auto_reindex_on_update' => (bool) env('AI_AUTO_REINDEX_ON_UPDATE', true),

    'rerank_enabled' => (bool) env('AI_RERANK_ENABLED', false),
    'colbert_url' => env('AI_COLBERT_URL'),
    'assistant_colbert_post_rrf_enabled' => (bool) env('AI_ASSISTANT_COLBERT_POST_RRF_ENABLED', false),
    'assistant_colbert_url' => env('AI_ASSISTANT_COLBERT_URL'),
    'assistant_colbert_depth' => (int) env('AI_ASSISTANT_COLBERT_DEPTH', 20),
    'colbert_timeout' => (float) env('AI_COLBERT_TIMEOUT', 0.5),
    'colbert_sync' => [
        'enabled' => (bool) env('AI_COLBERT_SYNC_ENABLED', false),
        'auto_enabled' => (bool) env('AI_COLBERT_AUTO_SYNC_ENABLED', false),
        'url' => env('AI_COLBERT_SYNC_URL'),
        'api_key' => env('AI_COLBERT_SYNC_API_KEY'),
        'api_key_file' => env('AI_COLBERT_SYNC_API_KEY_FILE'),
        'connect_timeout' => (float) env('AI_COLBERT_SYNC_CONNECT_TIMEOUT', 0.25),
        'timeout' => (float) env('AI_COLBERT_SYNC_TIMEOUT', 2),
    ],

    'search' => [
        'lexical_limit' => (int) env('AI_SEARCH_LEXICAL_LIMIT', 50),
        'semantic_limit' => (int) env('AI_SEARCH_SEMANTIC_LIMIT', 50),
        'rrf_k' => (int) env('AI_SEARCH_RRF_K', 60),
    ],

];

$read = Env::getRepository()->get(...);
return AssistantPreset::apply($settings, $read('AI_ASSISTANT_PRESET'), $read);
