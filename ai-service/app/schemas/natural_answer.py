from typing import Annotated, Literal

from pydantic import BaseModel, ConfigDict, Field, StringConstraints, model_validator


ClaimId = Annotated[str, StringConstraints(pattern=r"^c[1-6]$")]
SourceRef = Annotated[str, StringConstraints(pattern=r"^s[1-9][0-9]?$")]
Locale = Literal["ru", "en"]


class NaturalOffer(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    id: ClaimId
    sources: list[SourceRef] = Field(min_length=1, max_length=2)
    kind: Literal["background_color", "media", "object", "relation", "color", "count", "credit", "year", "visual_summary"]
    values: list[Annotated[str, StringConstraints(min_length=1, max_length=16)]] = Field(min_length=1, max_length=2)

    @model_validator(mode="after")
    def check_binding(self):
        if len(self.sources) != len(self.values) or len(set(self.sources)) != len(self.sources):
            raise ValueError("Invalid claim bindings")
        return self


class NaturalAnswerRequest(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    version: Literal["grounded-v1"]
    locale: Locale
    action: Literal["new_search", "refine_search", "continue_search", "describe_previous", "compare_previous", "filter_previous"]
    status: Literal["ok"]
    count: int = Field(ge=1, le=20)
    notice: Annotated[str, StringConstraints(max_length=48)] | None = None
    query: Annotated[str, StringConstraints(max_length=180)] | None = None
    effective: Annotated[str, StringConstraints(max_length=180)] | None = None
    offers: list[NaturalOffer] = Field(min_length=1, max_length=6)

    @model_validator(mode="after")
    def unique_offers(self):
        if len({offer.id for offer in self.offers}) != len(self.offers):
            raise ValueError("Duplicate claim IDs")
        return self


class NaturalAnswerPlan(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    version: Literal["grounded-v1"]
    locale: Locale
    style: Literal["direct", "contextual"]
    claims: list[ClaimId] = Field(min_length=1, max_length=3)

    def check_offers(self, request: NaturalAnswerRequest) -> None:
        if (self.locale != request.locale or len(set(self.claims)) != len(self.claims)
                or not set(self.claims).issubset(offer.id for offer in request.offers)):
            raise ValueError("Plan refers to unavailable claims")
