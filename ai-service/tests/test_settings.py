import pytest
from pydantic import ValidationError

from app.config import Settings


def test_default_settings():
    s = Settings(
        _env_file=None,  # type: ignore[call-arg]
    )
    assert s.ai_service_host == "127.0.0.1"
    assert s.ai_service_port == 8001
    assert s.ollama_chat_model == "qwen3:8b"
    assert s.ollama_vision_model == "qwen3-vl:4b-instruct"
    assert s.ollama_embedding_model == "qwen3-embedding:0.6b"
    assert s.qdrant_collection == "librarystroll_artworks"


def test_shared_schema_and_prompt_settings_keep_standalone_aliases(monkeypatch):
    monkeypatch.setenv("METADATA_SCHEMA_VERSION", "2")
    monkeypatch.setenv("PROMPT_VERSION", "3")
    legacy = Settings(_env_file=None)
    assert (legacy.metadata_schema_version, legacy.prompt_version) == (2, 3)

    monkeypatch.setenv("AI_METADATA_SCHEMA_VERSION", "4")
    monkeypatch.setenv("AI_PROMPT_VERSION", "5")
    shared = Settings(_env_file=None)
    assert (shared.metadata_schema_version, shared.prompt_version) == (4, 5)


def test_auth_enabled_property():
    s = Settings(ai_service_api_key="my-key", _env_file=None)  # type: ignore[call-arg]
    assert s.auth_enabled is True

    s2 = Settings(ai_service_api_key="", _env_file=None)  # type: ignore[call-arg]
    assert s2.auth_enabled is False


def test_grounded_preset_enables_shared_requirements_and_leaves_planning_off(assistant_environment):
    monkeypatch = assistant_environment
    monkeypatch.setenv("AI_SERVICE_ENABLED", "true")
    monkeypatch.setenv("AI_ASSISTANT_PRESET", "grounded-v1")
    s = Settings(_env_file=None)
    assert s.ai_assistant_enabled and s.ai_assistant_rag_enabled and s.ai_assistant_context_enabled
    assert s.ai_assistant_dialogue_v2_enabled and s.ai_assistant_rag_semantic_qualification_enabled
    assert s.ai_assistant_query_understanding_enabled and s.ai_assistant_query_recovery_enabled
    assert not s.ai_assistant_natural_enabled and not s.ai_assistant_llm_enabled


@pytest.mark.parametrize("key", ["AI_SERVICE_ENABLED", "AI_ASSISTANT_ENABLED", "AI_ASSISTANT_RAG_ENABLED",
                                 "AI_ASSISTANT_HISTORY_ENABLED", "AI_ASSISTANT_CONTEXT_ENABLED"])
def test_grounded_restrictions_also_gate_planning(assistant_environment, key):
    monkeypatch = assistant_environment
    monkeypatch.setenv("AI_ASSISTANT_PRESET", "grounded-v1")
    monkeypatch.setenv("AI_SERVICE_ENABLED", "true")
    monkeypatch.setenv("AI_ASSISTANT_NATURAL_ENABLED", "true")
    assert Settings(_env_file=None).ai_assistant_natural_enabled
    monkeypatch.setenv(key, "(false)")
    s = Settings(_env_file=None)
    assert not s.ai_assistant_dialogue_v2_enabled and not s.ai_assistant_natural_enabled


@pytest.mark.parametrize("key,value,error", [
    ("AI_ASSISTANT_PRESET", "unknown", "Unknown AI_ASSISTANT_PRESET"),
    ("AI_ASSISTANT_QUERY_RECOVERY_ENABLED", "false", "AI_ASSISTANT_QUERY_RECOVERY_ENABLED"),
    ("AI_ASSISTANT_NATURAL_ENABLED", "", "AI_ASSISTANT_NATURAL_ENABLED"),
])
def test_preset_conflicts_do_not_print_service_key(assistant_environment, key, value, error):
    monkeypatch = assistant_environment
    monkeypatch.setenv("AI_ASSISTANT_PRESET", "grounded-v1")
    monkeypatch.setenv("AI_SERVICE_API_KEY", "private-test-value")
    monkeypatch.setenv(key, value)
    with pytest.raises(ValidationError, match=error) as result:
        Settings(_env_file=None)
    assert "private-test-value" not in str(result.value)


def test_blank_preset_keeps_legacy_capabilities(assistant_environment):
    monkeypatch = assistant_environment
    monkeypatch.setenv("AI_ASSISTANT_PRESET", "")
    monkeypatch.setenv("AI_SERVICE_ENABLED", "")
    monkeypatch.setenv("AI_ASSISTANT_RAG_ENABLED", "true")
    monkeypatch.setenv("AI_ASSISTANT_QUERY_RECOVERY_ENABLED", "false")
    s = Settings(_env_file=None)
    assert s.ai_assistant_rag_enabled and not s.ai_assistant_query_recovery_enabled
