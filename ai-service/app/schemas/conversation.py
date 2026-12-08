from typing import Literal

from pydantic import BaseModel, ConfigDict, Field


class ConversationRequest(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    query: str = Field(min_length=1, max_length=300)
    locale: Literal["ru", "en"]
    previous_question: str | None = Field(default=None, max_length=120)
    previous_answer: str | None = Field(default=None, max_length=180)


class ConversationResponse(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    text: str = Field(min_length=1, max_length=800)
