import asyncio
import json
import logging
from typing import Annotated
from uuid import UUID

import httpx
from fastapi import APIRouter, Depends, File, Form, HTTPException, Path, Query, Request, Response, UploadFile
from fastapi.responses import JSONResponse

from app.api.dependencies import require_api_key, verify_api_key
from app.clients.artwork_visibility import VisibilityUnavailable
from app.clients.ollama import AssistantComposeBudgetError, AssistantInvalidEvidencePlan, AssistantQueryPlanError
from app.config import settings
from app.schemas.assistant import (
    AssistantComposePlan,
    AssistantComposeRequest,
    AssistantEvidencePlan,
    AssistantSelectionResult,
    AssistantFollowupPlan,
    AssistantFollowupRequest,
    AssistantIntentPlan,
    AssistantIntentRequest,
)
from app.schemas.requests import (
    AssistantNormalizeRequest,
    EmbeddingRequest,
    IndexRequest,
    RerankRequest,
    SearchRequest,
    SimilarRequest,
)
from app.schemas.query_understanding import QueryUnderstandingPlan, QueryUnderstandingRequest
from app.schemas.adaptive_semantics import AdaptiveEvidenceRequest, AdaptiveEvidenceResult, AdaptivePlan, AdaptivePlanRequest
from app.schemas.natural_answer import NaturalAnswerPlan, NaturalAnswerRequest
from app.schemas.conversation import ConversationRequest, ConversationResponse
from app.schemas.responses import (
    AnalyzeResponse,
    ArtworkIndexInspection,
    AssistantNormalizeResponse,
    DeleteIndexResponse,
    EmbeddingResponse,
    HealthResponse,
    HealthServiceStatus,
    IndexInventoryPage,
    IndexResponse,
    RerankResponse,
    SearchResponse,
    SearchResultItem,
    SimilarResponse,
)
from app.services.artwork_service import ArtworkService, SimilarSourceUnavailable

logger = logging.getLogger(__name__)

router = APIRouter()


def get_artwork_service() -> ArtworkService:
    from app.main import get_service

    return get_service()


def record_assistant_model(request: Request, response: Response) -> None:
    if request.headers.get("X-Assistant-Debug") == "1":
        response.headers["X-Assistant-Model"] = settings.ollama_chat_model


def assistant_usage_headers(usage: dict[str, int] | None) -> dict[str, str]:
    return {f"X-Assistant-{metric.replace('_', '-').title()}": str(value) for metric, value in (usage or {}).items()}


@router.post("/api/v1/assistant/conversation", response_model=ConversationResponse, dependencies=[Depends(require_api_key)])
async def assistant_conversation(
    body: ConversationRequest,
    svc: Annotated[ArtworkService, Depends(get_artwork_service)],
    response: Response,
) -> ConversationResponse:
    if not (settings.ai_assistant_enabled and settings.ai_assistant_context_enabled
            and settings.ai_assistant_dialogue_v2_enabled and settings.ai_assistant_natural_enabled):
        raise HTTPException(404, "assistant_conversation_disabled")
    usage = {"model_calls": 0}
    try:
        result = await svc.ollama.converse(body, usage)
    except AssistantComposeBudgetError:
        raise HTTPException(422, "assistant_conversation_budget", headers=assistant_usage_headers(usage)) from None
    except (TimeoutError, httpx.TimeoutException):
        raise HTTPException(504, "assistant_conversation_timeout", headers=assistant_usage_headers(usage)) from None
    except (httpx.HTTPError, ValueError, TypeError):
        raise HTTPException(502, "assistant_conversation_unavailable", headers=assistant_usage_headers(usage)) from None
    response.headers.update(assistant_usage_headers(usage))
    return result


@router.post(
    "/api/v1/assistant/normalize",
    response_model=AssistantNormalizeResponse,
    dependencies=[Depends(require_api_key)],
)
async def normalize_assistant_query(
    body: AssistantNormalizeRequest,
    svc: Annotated[ArtworkService, Depends(get_artwork_service)],
    request: Request,
    response: Response,
) -> AssistantNormalizeResponse:
    if not (settings.ai_assistant_enabled and settings.ai_assistant_llm_enabled):
        raise HTTPException(status_code=404, detail="assistant_normalization_disabled")
    try:
        plan = await svc.ollama.normalize_assistant_query(body.query)
        record_assistant_model(request, response)
        return plan
    except (TimeoutError, httpx.TimeoutException):
        logger.warning("Assistant normalization timed out")
        raise HTTPException(status_code=504, detail="assistant_normalization_timeout") from None
    except (httpx.HTTPError, ValueError) as exc:
        logger.warning("Assistant normalization failed (%s)", type(exc).__name__)
        raise HTTPException(status_code=502, detail="assistant_normalization_unavailable") from None


@router.post(
    "/api/v1/assistant/compose",
    response_model=AssistantEvidencePlan | AssistantSelectionResult | AssistantComposePlan,
    dependencies=[Depends(require_api_key)],
)
async def compose_assistant_answer(
    body: AssistantComposeRequest,
    svc: Annotated[ArtworkService, Depends(get_artwork_service)],
    request: Request,
    response: Response,
) -> AssistantEvidencePlan | AssistantSelectionResult | AssistantComposePlan:
    if not (settings.ai_assistant_enabled and settings.ai_assistant_rag_enabled):
        raise HTTPException(status_code=404, detail="assistant_composition_disabled")
    usage = {"model_calls": 0} if request.headers.get("X-Assistant-Debug") == "1" else None
    try:
        plan = await svc.ollama.compose_assistant_answer(body, usage)
        if body.composition == "evidence" and not isinstance(plan, AssistantEvidencePlan):
            raise AssistantInvalidEvidencePlan("Expected evidence plan")
        if body.composition == "selection" and not isinstance(plan, AssistantSelectionResult):
            raise AssistantInvalidEvidencePlan("Expected selection plan")
        allowed = {fact.pair() for fact in body.facts}
        if any(selection.pair() not in allowed for selection in plan.selections):
            if isinstance(plan, (AssistantEvidencePlan, AssistantSelectionResult)):
                raise AssistantInvalidEvidencePlan("Unknown assistant fact")
            raise ValueError("Unknown assistant fact")
        if isinstance(plan, AssistantEvidencePlan):
            try:
                plan.check_evidence(body.facts)
            except ValueError as exc:
                raise AssistantInvalidEvidencePlan("Invalid evidence selections") from exc
        record_assistant_model(request, response)
        response.headers.update(assistant_usage_headers(usage))
        return plan
    except AssistantComposeBudgetError:
        raise HTTPException(status_code=422, detail="assistant_context_too_large",
                            headers=assistant_usage_headers(usage)) from None
    except AssistantInvalidEvidencePlan:
        raise HTTPException(status_code=502, detail="assistant_invalid_evidence_plan",
                            headers=assistant_usage_headers(usage)) from None
    except (TimeoutError, httpx.TimeoutException):
        logger.warning("Assistant composition timed out")
        raise HTTPException(status_code=504, detail="assistant_composition_timeout",
                            headers=assistant_usage_headers(usage)) from None
    except (httpx.HTTPError, ValueError) as exc:
        logger.warning("Assistant composition failed (%s)", type(exc).__name__)
        raise HTTPException(status_code=502, detail="assistant_composition_unavailable",
                            headers=assistant_usage_headers(usage)) from None


@router.post("/api/v1/assistant/natural-answer", response_model=NaturalAnswerPlan,
             dependencies=[Depends(require_api_key)])
async def plan_natural_answer(
    body: NaturalAnswerRequest,
    svc: Annotated[ArtworkService, Depends(get_artwork_service)],
    request: Request,
    response: Response,
) -> NaturalAnswerPlan:
    if not (settings.ai_assistant_enabled and settings.ai_assistant_natural_enabled):
        raise HTTPException(status_code=404, detail="natural_answer_disabled")
    usage = {"model_calls": 0}
    try:
        plan = await svc.ollama.plan_natural_answer(body, usage)
    except AssistantComposeBudgetError:
        raise HTTPException(422, "natural_answer_context_budget", headers=assistant_usage_headers(usage)) from None
    except (TimeoutError, httpx.TimeoutException):
        raise HTTPException(504, "natural_answer_timeout", headers=assistant_usage_headers(usage)) from None
    except (httpx.HTTPError, ValueError, TypeError):
        raise HTTPException(502, "natural_answer_unavailable", headers=assistant_usage_headers(usage)) from None
    record_assistant_model(request, response)
    response.headers.update(assistant_usage_headers(usage))
    return plan


@router.post(
    "/api/v1/assistant/resolve-followup",
    response_model=AssistantFollowupPlan,
    dependencies=[Depends(require_api_key)],
)
async def resolve_assistant_followup(
    body: AssistantFollowupRequest,
    svc: Annotated[ArtworkService, Depends(get_artwork_service)],
    request: Request,
    response: Response,
) -> AssistantFollowupPlan:
    if not (settings.ai_assistant_enabled and settings.ai_assistant_rag_enabled and settings.ai_assistant_context_enabled):
        raise HTTPException(status_code=404, detail="assistant_followup_disabled")
    if not body.previous_queries and not body.facts:
        return AssistantFollowupPlan(action="clarify", source_refs=[])
    usage = {"model_calls": 0} if request.headers.get("X-Assistant-Debug") == "1" else None
    try:
        plan = await svc.ollama.resolve_assistant_followup(body, usage)
        allowed = {fact.source_ref for fact in body.facts}
        if not set(plan.source_refs).issubset(allowed):
            raise ValueError("Unknown follow-up source")
        record_assistant_model(request, response)
        response.headers.update(assistant_usage_headers(usage))
        return plan
    except AssistantComposeBudgetError:
        raise HTTPException(status_code=422, detail="assistant_context_too_large",
                            headers=assistant_usage_headers(usage)) from None
    except (TimeoutError, httpx.TimeoutException):
        logger.warning("Assistant follow-up resolution timed out")
        raise HTTPException(status_code=504, detail="assistant_followup_timeout",
                            headers=assistant_usage_headers(usage)) from None
    except (httpx.HTTPError, ValueError) as exc:
        logger.warning("Assistant follow-up resolution failed (%s)", type(exc).__name__)
        raise HTTPException(status_code=502, detail="assistant_followup_unavailable",
                            headers=assistant_usage_headers(usage)) from None


@router.post(
    "/api/v1/assistant/classify-intent",
    response_model=AssistantIntentPlan,
    dependencies=[Depends(require_api_key)],
)
async def classify_assistant_intent(
    body: AssistantIntentRequest,
    svc: Annotated[ArtworkService, Depends(get_artwork_service)],
    request: Request,
    response: Response,
) -> AssistantIntentPlan:
    if not (settings.ai_assistant_enabled and settings.ai_assistant_rag_enabled
            and (settings.ai_assistant_intent_routing_enabled or settings.ai_assistant_dialogue_v2_enabled)):
        raise HTTPException(status_code=404, detail="assistant_intent_disabled")
    usage = {"model_calls": 0} if request.headers.get("X-Assistant-Debug") == "1" else None
    try:
        plan = await svc.ollama.classify_assistant_intent(body, usage)
        record_assistant_model(request, response)
        response.headers.update(assistant_usage_headers(usage))
        return plan
    except AssistantComposeBudgetError:
        raise HTTPException(status_code=422, detail="assistant_intent_context_too_large",
                            headers=assistant_usage_headers(usage)) from None
    except (TimeoutError, httpx.TimeoutException):
        raise HTTPException(status_code=504, detail="assistant_intent_timeout",
                            headers=assistant_usage_headers(usage)) from None
    except httpx.HTTPError:
        raise HTTPException(status_code=502, detail="assistant_intent_unavailable",
                            headers=assistant_usage_headers(usage)) from None
    except ValueError:
        raise HTTPException(status_code=502, detail="assistant_intent_invalid_result",
                            headers=assistant_usage_headers(usage)) from None


@router.post(
    "/api/v1/assistant/understand-query",
    response_model=QueryUnderstandingPlan,
    response_model_exclude_defaults=True,
    dependencies=[Depends(require_api_key)],
)
async def understand_assistant_query(
    body: QueryUnderstandingRequest,
    svc: Annotated[ArtworkService, Depends(get_artwork_service)],
    request: Request,
    response: Response,
) -> QueryUnderstandingPlan:
    if not (settings.ai_assistant_enabled and settings.ai_assistant_rag_enabled
            and (settings.ai_assistant_rag_semantic_qualification_enabled
                 or (settings.ai_assistant_intent_routing_enabled and settings.ai_assistant_query_understanding_enabled))
            and (body.profile == "baseline" or settings.ai_assistant_query_recovery_enabled)):
        raise HTTPException(status_code=404, detail="assistant_query_understanding_disabled")
    usage = {"model_calls": 0} if request.headers.get("X-Assistant-Debug") == "1" else None
    try:
        plan = await svc.ollama.understand_assistant_query(body, usage)
        record_assistant_model(request, response)
        response.headers.update(assistant_usage_headers(usage))
        return plan
    except AssistantQueryPlanError as exc:
        headers = assistant_usage_headers(usage)
        if usage is not None:
            headers["X-Assistant-Query-Issue"] = exc.issue
        raise HTTPException(status_code=502, detail="assistant_query_understanding_invalid_result", headers=headers) from None
    except AssistantComposeBudgetError:
        status, reason = 422, "context_too_large"
    except (TimeoutError, httpx.TimeoutException):
        status, reason = 504, "timeout"
    except httpx.HTTPError:
        status, reason = 502, "unavailable"
    except ValueError:
        status, reason = 502, "invalid_result"
    raise HTTPException(status_code=status, detail=f"assistant_query_understanding_{reason}",
                        headers=assistant_usage_headers(usage))


@router.post("/api/v1/assistant/adaptive-plan", response_model=AdaptivePlan,
             response_model_exclude_none=True, dependencies=[Depends(require_api_key)])
async def adaptive_plan(body: AdaptivePlanRequest, svc: Annotated[ArtworkService, Depends(get_artwork_service)],
                        response: Response) -> AdaptivePlan:
    if not (settings.ai_assistant_enabled and settings.ai_assistant_rag_enabled and settings.ai_assistant_query_recovery_enabled):
        raise HTTPException(404, "adaptive_semantics_disabled")
    usage = {"model_calls": 0}
    try:
        plan = await svc.ollama.adaptive_query_plan(body, usage)
    except (TimeoutError, httpx.TimeoutException):
        raise HTTPException(504, "adaptive_semantics_budget", headers=assistant_usage_headers(usage)) from None
    except httpx.HTTPError:
        raise HTTPException(502, "adaptive_semantics_unavailable", headers=assistant_usage_headers(usage)) from None
    except ValueError:
        raise HTTPException(422, "adaptive_semantics_contract", headers=assistant_usage_headers(usage)) from None
    response.headers.update(assistant_usage_headers(usage))
    return plan


@router.post("/api/v1/assistant/adaptive-evidence", response_model=AdaptiveEvidenceResult,
             dependencies=[Depends(require_api_key)])
async def adaptive_evidence(body: AdaptiveEvidenceRequest, svc: Annotated[ArtworkService, Depends(get_artwork_service)],
                            response: Response) -> AdaptiveEvidenceResult:
    if not (settings.ai_assistant_enabled and settings.ai_assistant_rag_enabled and settings.ai_assistant_query_recovery_enabled):
        raise HTTPException(404, "adaptive_semantics_disabled")
    usage = {"model_calls": 0}
    try:
        result = await svc.ollama.adaptive_evidence(body, usage)
    except (TimeoutError, httpx.TimeoutException):
        raise HTTPException(504, "adaptive_semantics_budget", headers=assistant_usage_headers(usage)) from None
    except (httpx.HTTPError, ValueError):
        raise HTTPException(502, "adaptive_evidence_unavailable", headers=assistant_usage_headers(usage)) from None
    if result.state == "unknown" or not result.quote or result.quote not in body.fact:
        result = AdaptiveEvidenceResult(state="unknown", quote="")
    response.headers.update(assistant_usage_headers(usage))
    return result


@router.get("/api/v1/diagnostics", dependencies=[Depends(verify_api_key)])
async def diagnostics(svc: Annotated[ArtworkService, Depends(get_artwork_service)]):
    """Bounded, read-only diagnostics; installed models are not inference tests."""
    async def models_check():
        try:
            async with asyncio.timeout(5):
                installed = set(await svc.ollama.list_models())
            models = [
                {"role": role, "name": name, "installed": name in installed}
                for role, name in [
                    ("chat", settings.ollama_chat_model),
                    ("vision", settings.ollama_vision_model),
                    ("embedding", settings.ollama_embedding_model),
                ]
            ]
            return {"status": "ok" if all(item["installed"] for item in models) else "degraded", "models": models}
        except Exception:
            logger.warning("Ollama diagnostics unavailable")
            return {"status": "unavailable", "models": []}

    async def vectors_check():
        try:
            async with asyncio.timeout(5):
                details = await svc.qdrant.diagnostics()
            return {**details, "status": "degraded" if details.get("collection_status") == "red" else "ok"}
        except Exception:
            logger.warning("Qdrant diagnostics unavailable")
            return {"status": "unavailable", "collection": settings.qdrant_collection}

    ollama, qdrant = await asyncio.gather(models_check(), vectors_check())
    return {
        "status": "ok" if ollama["status"] == qdrant["status"] == "ok" else "degraded",
        "ollama": ollama,
        "qdrant": qdrant,
    }


@router.get("/health", response_model=HealthResponse)
async def health():
    from app.main import get_service

    svc = get_service()
    ollama_ok = await svc.ollama.health()
    qdrant_ok = await svc.qdrant.health()

    status = "ok" if (ollama_ok and qdrant_ok) else "degraded"

    return HealthResponse(
        status=status,
        services=HealthServiceStatus(
            ollama="ok" if ollama_ok else "unavailable",
            qdrant="ok" if qdrant_ok else "unavailable",
        ),
    )


@router.get("/ready", response_model=HealthResponse)
async def readiness():
    """Recover initial collection setup when dependencies start after the API."""
    result = await health()
    if result.services.ollama == "ok" and result.services.qdrant != "ok":
        try:
            await get_artwork_service().ensure_collection()
            result = await health()
        except Exception:
            logger.warning("Dependencies are not ready for collection initialization", exc_info=True)

    if result.status != "ok":
        return JSONResponse(status_code=503, content=result.model_dump())
    return result


@router.post(
    "/api/v1/embeddings",
    response_model=EmbeddingResponse,
    dependencies=[Depends(verify_api_key)],
)
async def create_embedding(
    body: EmbeddingRequest,
    svc: Annotated[ArtworkService, Depends(get_artwork_service)],
):
    try:
        result = await svc.embed(body.text)
        return EmbeddingResponse(**result)
    except Exception as exc:
        logger.exception("Embedding failed")
        raise HTTPException(status_code=502, detail=str(exc) or type(exc).__name__)


@router.post(
    "/api/v1/artworks/analyze",
    response_model=AnalyzeResponse,
    dependencies=[Depends(verify_api_key)],
)
async def analyze_artwork(
    artwork_id: int = Form(...),
    title: str = Form(""),
    description: str = Form(""),
    existing_tags: str = Form(""),
    image: UploadFile | None = File(None),
    svc: ArtworkService = Depends(get_artwork_service),
):
    tags = [t.strip() for t in existing_tags.split(",") if t.strip()] if existing_tags else []
    image_bytes = await image.read() if image else None

    try:
        result = await svc.analyze(
            artwork_id=artwork_id,
            title=title,
            description=description,
            existing_tags=tags,
            image_bytes=image_bytes,
        )
        return AnalyzeResponse(**result)
    except Exception as exc:
        logger.exception("Analysis failed for artwork %d", artwork_id)
        raise HTTPException(status_code=502, detail=str(exc) or type(exc).__name__)


@router.post(
    "/api/v1/artworks/index",
    response_model=IndexResponse,
    dependencies=[Depends(verify_api_key)],
)
async def index_artwork(
    body: IndexRequest,
    svc: Annotated[ArtworkService, Depends(get_artwork_service)],
):
    try:
        result = await svc.index(
            artwork_id=body.artwork_id,
            metadata=body.metadata,
            searchable_text=body.searchable_text,
            payload=body.payload,
            content_hash=body.content_hash,
            idempotency_key=body.idempotency_key,
        )
        return IndexResponse(**result)
    except Exception as exc:
        logger.exception("Indexing failed for artwork %d", body.artwork_id)
        raise HTTPException(status_code=502, detail=str(exc) or type(exc).__name__)


@router.get("/api/v1/index/inventory", response_model=IndexInventoryPage, dependencies=[Depends(require_api_key)])
async def index_inventory(
    svc: Annotated[ArtworkService, Depends(get_artwork_service)],
    response: Response,
    limit: Annotated[int, Query(ge=1, le=100)] = 25,
    cursor: Annotated[str | None, Query(max_length=36)] = None,
):
    offset = None
    if cursor is not None:
        try:
            if cursor.isascii() and cursor.isdecimal() and len(cursor) <= 20:
                offset = int(cursor)
                if offset >= 2**64:
                    raise ValueError
            else:
                offset = str(UUID(cursor))
        except ValueError:
            raise HTTPException(status_code=422, detail="invalid_inventory_cursor") from None
    response.headers["Cache-Control"] = "private, no-store"
    try:
        async with asyncio.timeout(5):
            result = await svc.qdrant.inventory(limit, offset)
    except Exception:
        logger.warning("Qdrant inventory unavailable")
        raise HTTPException(status_code=503, detail="qdrant_inventory_failed") from None
    if result is None:
        raise HTTPException(status_code=503, detail="qdrant_collection_missing")
    return result


@router.get(
    "/api/v1/artworks/{artwork_id}/index/inspect",
    response_model=ArtworkIndexInspection,
    dependencies=[Depends(require_api_key)],
)
async def inspect_artwork_index(
    artwork_id: Annotated[int, Path(gt=0, le=2**63 - 1)],
    svc: Annotated[ArtworkService, Depends(get_artwork_service)],
    point_id: UUID | None = None,
):
    try:
        async with asyncio.timeout(5):
            result = await svc.qdrant.inspect_artwork(artwork_id, str(point_id) if point_id else None)
    except Exception:
        logger.warning("Qdrant index inspection failed")
        raise HTTPException(status_code=503, detail="qdrant_inspection_failed") from None

    if result is None:
        raise HTTPException(status_code=503, detail="qdrant_collection_missing")
    return result


@router.delete(
    "/api/v1/artworks/{artwork_id}/index",
    response_model=DeleteIndexResponse,
    dependencies=[Depends(verify_api_key)],
)
async def delete_artwork_index(
    artwork_id: int,
    svc: Annotated[ArtworkService, Depends(get_artwork_service)],
):
    try:
        result = await svc.delete_index(artwork_id)
        return DeleteIndexResponse(**result)
    except Exception as exc:
        logger.exception("Delete index failed for artwork %d", artwork_id)
        raise HTTPException(status_code=502, detail=str(exc) or type(exc).__name__)


@router.post(
    "/api/v1/search",
    response_model=SearchResponse,
    dependencies=[Depends(require_api_key)],
)
async def search(
    body: SearchRequest,
    svc: Annotated[ArtworkService, Depends(get_artwork_service)],
    request: Request,
    response: Response,
):
    try:
        debug = request.headers.get("X-Assistant-Debug") == "1"
        result = await svc.search(
            query=body.query, limit=body.limit, filters=body.filters,
            **({"diagnostics": True} if debug else {}),
        )
        if debug and "diagnostics" in result:
            response.headers["X-Assistant-Dense-Stages"] = json.dumps(result["diagnostics"])
        return SearchResponse(
            results=[SearchResultItem(**r) for r in result["results"]],
            model=result["model"],
            latency_ms=result["latency_ms"],
        )
    except VisibilityUnavailable:
        raise HTTPException(status_code=503, detail="artwork_visibility_unavailable") from None
    except Exception as exc:
        logger.exception("Search failed")
        raise HTTPException(status_code=502, detail=str(exc) or type(exc).__name__)


@router.post(
    "/api/v1/similar",
    response_model=SimilarResponse,
    dependencies=[Depends(require_api_key)],
)
async def similar(
    body: SimilarRequest,
    svc: Annotated[ArtworkService, Depends(get_artwork_service)],
):
    try:
        result = await svc.similar(
            artwork_id=body.artwork_id, limit=body.limit, filters=body.filters
        )
        return SimilarResponse(
            results=[SearchResultItem(**r) for r in result["results"]],
            model=result["model"],
            latency_ms=result["latency_ms"],
        )
    except SimilarSourceUnavailable:
        raise HTTPException(status_code=404, detail="artwork_not_available") from None
    except VisibilityUnavailable:
        raise HTTPException(status_code=503, detail="artwork_visibility_unavailable") from None
    except Exception as exc:
        logger.exception("Similar search failed for artwork %d", body.artwork_id)
        raise HTTPException(status_code=502, detail=str(exc) or type(exc).__name__)


@router.post(
    "/api/v1/rerank",
    response_model=RerankResponse,
    dependencies=[Depends(verify_api_key)],
)
async def rerank(
    body: RerankRequest,
    svc: Annotated[ArtworkService, Depends(get_artwork_service)],
):
    if not settings.rerank_enabled if hasattr(settings, "rerank_enabled") else True:
        return RerankResponse(
            results=[
                SearchResultItem(artwork_id=aid, score=0.0, rank=rank)
                for rank, aid in enumerate(body.artwork_ids, 1)
            ],
            reranked=False,
            model="none (rerank disabled)",
            latency_ms=0,
        )

    return RerankResponse(
        results=[
            SearchResultItem(artwork_id=aid, score=0.0, rank=rank)
            for rank, aid in enumerate(body.artwork_ids, 1)
        ],
        reranked=False,
        model="none",
        latency_ms=0,
    )
