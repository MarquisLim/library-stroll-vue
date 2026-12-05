import json
from pathlib import Path

from pydantic import AliasChoices, Field, model_validator
from pydantic_settings import BaseSettings, SettingsConfigDict


class Settings(BaseSettings):
    model_config = SettingsConfigDict(
        env_file=".env",
        env_file_encoding="utf-8",
        extra="ignore",
        hide_input_in_errors=True,
    )

    ai_service_host: str = "127.0.0.1"
    ai_service_port: int = 8001
    ai_service_api_key: str = ""
    laravel_internal_url: str = ""
    ai_assistant_preset: str = ""
    ai_service_enabled: bool = False
    ai_assistant_history_enabled: bool = False
    ai_assistant_enabled: bool = False
    ai_assistant_llm_enabled: bool = False
    ai_assistant_rag_enabled: bool = False
    ai_assistant_context_enabled: bool = False
    ai_assistant_dialogue_v2_enabled: bool = False
    ai_assistant_natural_enabled: bool = False
    ai_assistant_intent_routing_enabled: bool = False
    ai_assistant_query_understanding_enabled: bool = False
    ai_assistant_query_recovery_enabled: bool = False
    ai_assistant_rag_semantic_qualification_enabled: bool = False

    ollama_base_url: str = "http://127.0.0.1:11434"
    ollama_chat_model: str = "qwen3:8b"
    ollama_vision_model: str = "qwen3-vl:4b-instruct"
    ollama_embedding_model: str = "qwen3-embedding:0.6b"
    ollama_timeout: int = 180
    ollama_keep_alive: str = "5m"
    ollama_think: bool = False
    ollama_num_predict: int = 768
    ollama_vision_num_predict: int = Field(default=3072, gt=0)
    ollama_vision_timeout: float = Field(default=45, gt=0, le=45)
    ollama_vision_retry_num_predict: int = Field(default=4096, gt=0, le=4096)
    ollama_vision_retry_timeout: float = Field(default=75, gt=0, le=75)
    ollama_vision_retry_temperature: float = Field(default=0, ge=0, le=1)
    ollama_vision_retry_num_ctx: int = Field(default=8192, ge=4096)
    artwork_analysis_timeout: float = Field(default=165, gt=0, le=165)
    ollama_text_timeout: int = 100
    ollama_assistant_timeout: float = Field(default=12, gt=0, le=30)

    qdrant_url: str = "http://127.0.0.1:6333"
    qdrant_api_key: str = ""
    qdrant_collection: str = "librarystroll_artworks"
    qdrant_timeout: int = 30

    metadata_schema_version: int = Field(
        default=1, validation_alias=AliasChoices("AI_METADATA_SCHEMA_VERSION", "metadata_schema_version")
    )
    prompt_version: int = Field(
        default=1, validation_alias=AliasChoices("AI_PROMPT_VERSION", "prompt_version")
    )

    @model_validator(mode="before")
    @classmethod
    def apply_assistant_preset(cls, incoming):
        if not isinstance(incoming, dict):
            return incoming
        values = incoming.copy()
        preset = values.get("ai_assistant_preset", "")
        if preset == "":
            # These deployment switches only had Laravel consumers in legacy mode.
            values.pop("ai_service_enabled", None)
            values.pop("ai_assistant_history_enabled", None)
            return values

        manifest = json.loads(Path(__file__).with_name("assistant-presets.json").read_text(encoding="utf-8"))
        if manifest["schema_version"] != 1:
            raise ValueError("Unsupported assistant preset manifest version.")
        if not isinstance(preset, str) or preset not in manifest["presets"]:
            raise ValueError("Unknown AI_ASSISTANT_PRESET.")
        definition = manifest["presets"][preset]

        conflicts = []
        for name, expected in definition["fixed"].items():
            field = name.lower()
            if field in cls.model_fields:
                supplied = _preset_boolean(values[field]) if field in values else None
                if field in values and supplied is not expected:
                    conflicts.append(name)
                values[field] = expected
        for name, default in definition["switches"].items():
            field = name.lower()
            if field in cls.model_fields:
                value = _preset_boolean(values[field]) if field in values else default
                if value is None:
                    conflicts.append(name)
                values[field] = value
        if conflicts:
            raise ValueError("Invalid or conflicting assistant preset settings: " + ", ".join(conflicts) + ".")

        for name, required in definition["requires"].items():
            field = name.lower()
            if field in cls.model_fields:
                values[field] = values[field] and all(values[dependency.lower()] for dependency in required)
        return values

    @property
    def auth_enabled(self) -> bool:
        return bool(self.ai_service_api_key)


def _preset_boolean(value):
    if isinstance(value, bool):
        return value
    if isinstance(value, str):
        value = value.lower()
        if value in {"true", "(true)", "1"}:
            return True
        if value in {"false", "(false)", "0"}:
            return False
    return None


settings = Settings()
