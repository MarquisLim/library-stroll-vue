from typing import Literal

from pydantic import BaseModel, ConfigDict, Field, StrictBool, StrictInt, StrictStr, model_validator

from app.schemas.requests import AssistantQuery


class AssistantNormalizeResponse(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    action: Literal["search", "clarify"]
    search_query: AssistantQuery | None
    clarification_code: Literal["ambiguous_subject", "too_broad"] | None

    @model_validator(mode="after")
    def check_action_fields(self):
        if self.action == "search":
            valid = self.search_query is not None and self.clarification_code is None
        else:
            valid = self.search_query is None and self.clarification_code is not None
        if not valid:
            raise ValueError("Fields do not match assistant action")
        return self


class HealthServiceStatus(BaseModel):
    ollama: str = "unknown"
    qdrant: str = "unknown"


class HealthResponse(BaseModel):
    status: str = "ok"
    services: HealthServiceStatus = Field(default_factory=HealthServiceStatus)


class EmbeddingResponse(BaseModel):
    model: str
    dimensions: int
    embedding: list[float]


class VisionAttempt(BaseModel):
    attempt: int
    retry_reason: str | None = None
    done_reason: str | None = None
    eval_count: int | None = None
    prompt_eval_count: int | None = None
    eval_duration: int | None = None
    total_duration: int | None = None
    elapsed_ms: int
    outcome: str


class AnalyzeResponse(BaseModel):
    artwork_id: int
    vision_attempts: list[VisionAttempt] = Field(default_factory=list)
    summary: str = ""
    objects: list[str] = Field(default_factory=list)
    themes: list[str] = Field(default_factory=list)
    styles: list[str] = Field(default_factory=list)
    mood: list[str] = Field(default_factory=list)
    colors: list[str] = Field(default_factory=list)
    tags_ru: list[str] = Field(default_factory=list)
    tags_en: list[str] = Field(default_factory=list)
    confidence: float = 0.0
    chat_model: str = ""
    vision_model: str = ""
    embedding_model: str = ""
    latency_ms: int = 0
    analysis_source: str = "text"
    warnings: list[str] = Field(default_factory=list)


class IndexResponse(BaseModel):
    artwork_id: int
    qdrant_point_id: str
    status: str = "indexed"
    embedding_dimension: int = 0


class ArtworkIndexPoint(BaseModel):
    id: str
    artwork_id: StrictInt | None = None
    content_hash: StrictStr | None = None
    schema_version: StrictInt | None = None
    prompt_version: StrictInt | None = None
    is_published: StrictBool | None = None
    is_private: StrictBool | None = None
    is_blocked: StrictBool | None = None
    embedding_model: StrictStr | None = None
    embedding_model_digest: StrictStr | None = None
    embedding_fingerprint: StrictStr | None = None


class InventoryPoint(BaseModel):
    id: StrictStr
    artwork_id: StrictInt | None
    public: StrictBool
    content_hash: StrictStr | None


class IndexInventoryPage(BaseModel):
    points: list[InventoryPoint] = Field(max_length=100)
    next_cursor: StrictStr | None


class ArtworkIndexInspection(BaseModel):
    artwork_id: int
    collection: str
    dimension: int | None
    saved_point: Literal["not_provided", "matched", "missing", "conflict"]
    has_duplicates: bool
    vector_present: bool | None
    points: list[ArtworkIndexPoint] = Field(max_length=2)


class DeleteIndexResponse(BaseModel):
    artwork_id: int
    status: str = "deleted"


class SearchResultItem(BaseModel):
    artwork_id: int
    score: float
    rank: int


class SearchResponse(BaseModel):
    results: list[SearchResultItem] = Field(default_factory=list)
    model: str = ""
    latency_ms: int = 0


class SimilarResponse(BaseModel):
    results: list[SearchResultItem] = Field(default_factory=list)
    model: str = ""
    latency_ms: int = 0


class RerankResponse(BaseModel):
    results: list[SearchResultItem] = Field(default_factory=list)
    reranked: bool = False
    model: str = ""
    latency_ms: int = 0
