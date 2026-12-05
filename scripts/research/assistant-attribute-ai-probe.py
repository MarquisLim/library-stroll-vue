"""Instrument backend call counts on the isolated research server."""

from contextvars import ContextVar
from urllib.parse import urlsplit

import httpx
import uvicorn

from app.config import settings
from app.main import app

_counts = ContextVar("audit_backend_calls", default=None)
_send = httpx.AsyncClient.send
_hosts = {
    urlsplit(settings.qdrant_url).hostname: "qdrant",
    urlsplit(settings.ollama_base_url).hostname: "ollama",
    urlsplit(settings.laravel_internal_url).hostname: "visibility",
}


async def _counted_send(client, request, *args, **kwargs):
    counts = _counts.get()
    component = _hosts.get(request.url.host)
    if counts is not None and component is not None:
        counts[component] += 1
    return await _send(client, request, *args, **kwargs)


httpx.AsyncClient.send = _counted_send


@app.middleware("http")
async def backend_counts(request, call_next):
    counts = dict.fromkeys(_hosts.values(), 0)
    token = _counts.set(counts)
    try:
        response = await call_next(request)
        for key, value in counts.items():
            response.headers[f"X-Audit-{key}"] = str(value)
        return response
    finally:
        _counts.reset(token)


if __name__ == "__main__":
    uvicorn.run(app, host="0.0.0.0", port=8001, access_log=False)
