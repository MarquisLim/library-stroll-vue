import json

import httpx
import pytest

from app.clients.ollama import OllamaClient, VisionOutputError


@pytest.mark.parametrize("override, expected", [
    ({}, None),
    ({"condition_id": "c9"}, "condition_mismatch"),
    ({"ambiguous": True}, "invalid_structured_metadata"),
    ({"artwork_id": 22}, "invalid_structured_metadata"),
])
async def test_targeted_contract_binds_one_condition_and_never_retries(override, expected):
    payloads = []

    def response(request):
        payloads.append(json.loads(request.content))
        given = {"condition_id":"c1", "kind":"presence", "state":"supported", "observation":"visible",
                 "visibility":"clear", "ambiguous":False, "basis":"visible_object", "reason":"A clearly visible cormorant."}
        return httpx.Response(200, json={"done":True, "done_reason":"stop", "message":{"content":json.dumps(given | override)}})

    client = OllamaClient(base_url="http://ollama.mock")
    await client._client.aclose()
    client._client = httpx.AsyncClient(base_url="http://ollama.mock", transport=httpx.MockTransport(response))
    condition = {"condition_id":"c1", "kind":"presence", "target":"cormorant"}
    try:
        if expected is None:
            assert (await client.verify_visual_condition(b"image", condition)).state == "supported"
        else:
            with pytest.raises(VisionOutputError, match=expected):
                await client.verify_visual_condition(b"image", condition)
        with pytest.raises(VisionOutputError, match="image_required"):
            await client.verify_visual_condition(b"", condition)
    finally:
        await client.close()
    assert len(payloads) == 1
    assert json.loads(payloads[0]["messages"][1]["content"]) == {"condition":condition}
    assert len(payloads[0]["messages"][1]["images"]) == 1
    assert payloads[0]["options"]["num_predict"] == 320
