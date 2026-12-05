import json

import httpx
import pytest
from pydantic import ValidationError

from app.clients.ollama import OllamaClient, VisionOutputError
from app.schemas.typed_visual import TypedVisualMetadata


def facts():
    return {
        "visual_type": "photograph",
        "background": {"state": "known", "colors": ["yellow", "brown"]},
        "subjects": [{"id": "s1", "name": "bird", "role": "primary"},
                     {"id": "s2", "name": "tree branch", "role": "secondary"}],
    }


@pytest.mark.parametrize("change", [
    {"visual_type": "photorealism"},
    {"background": {"state": "unknown", "colors": ["yellow"]}},
    {"background": {"state": "known", "colors": ["yellow", "yellow"]}},
    {"subjects": [{"id": "s1", "name": "bird", "role": "primary"},
                  {"id": "s1", "name": "branch", "role": "secondary"}]},
    {"subjects": [{"id": "s1", "name": "bird", "role": "primary"},
                  {"id": "s2", "name": "bird", "role": "incidental"}]},
    {"subjects": [{"id": "s1", "name": "bird", "role": "primary", "ref": "s9"}]},
    {"artwork_id": 10},
])
def test_typed_model_rejects_conflicting_or_unbound_observations(change):
    with pytest.raises(ValidationError):
        TypedVisualMetadata.model_validate(facts() | change)


@pytest.mark.asyncio
async def test_typed_vision_retries_schema_and_uses_images_on_each_attempt():
    calls = []

    def respond(request):
        calls.append(json.loads(request.content))
        content = "{broken" if len(calls) == 1 else json.dumps(facts())
        return httpx.Response(200, json={"done": True, "done_reason": "stop", "message": {"content": content}})

    client = OllamaClient(base_url="http://ollama.local")
    await client._client.aclose()
    client._client = httpx.AsyncClient(base_url="http://ollama.local", transport=httpx.MockTransport(respond))
    attempts = []
    try:
        assert (await client.analyze_typed_image(b"sample", hints={"summary": "a hint"}, attempts=attempts)).model_dump() == facts()
        with pytest.raises(VisionOutputError, match="image_required"):
            await client.analyze_typed_image(b"", hints={"summary": "text fallback is forbidden"})
    finally:
        await client.close()
    assert [attempt["outcome"] for attempt in attempts] == ["invalid_json", "vision"]
    assert len(calls) == 2
    assert all(call["messages"][1]["images"] == ["c2FtcGxl"] for call in calls)
    assert all("Optional V1 hints" in call["messages"][1]["content"] for call in calls)
    assert all("artwork_id" not in call["format"]["properties"] for call in calls)
