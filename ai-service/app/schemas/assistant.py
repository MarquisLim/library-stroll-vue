from collections import defaultdict
from typing import Annotated, Literal

from pydantic import BaseModel, ConfigDict, Field, StringConstraints, model_validator

from app.schemas.requests import AssistantQuery

AssistantSourceRef = Annotated[str, StringConstraints(pattern=r"^s[1-5]$", min_length=2, max_length=2)]


class AssistantIntentRequest(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    query: AssistantQuery
    previous_subject: Annotated[AssistantQuery, StringConstraints(max_length=160)] | None = None


class AssistantIntentPlan(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    intent: Literal[
        "search_media", "greeting", "capabilities", "help", "followup", "media_question",
        "unsupported_media", "organize_media", "out_of_scope", "clarify",
    ]


class AssistantFactRef(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    source_ref: AssistantSourceRef
    fact_ref: Annotated[str, StringConstraints(pattern=r"^f(?:[1-9]|1[01])$", min_length=2, max_length=3)]

    def pair(self) -> tuple[str, str]:
        return self.source_ref, self.fact_ref


class AssistantFact(AssistantFactRef):
    value: Annotated[AssistantQuery, StringConstraints(max_length=240)]
    origin: Literal["user_metadata", "ai_analysis"]

    @model_validator(mode="after")
    def check_origin(self):
        expected = "user_metadata" if self.fact_ref in {"f1", "f2", "f7"} else "ai_analysis"
        if self.origin != expected:
            raise ValueError("Unexpected origin for fact reference")
        return self


SelectionSourceRef = Annotated[str, StringConstraints(pattern=r"^s(?:[1-9]|1[0-9]|20)$", min_length=2, max_length=3)]


class AssistantCompactFact(AssistantFact):
    source_ref: SelectionSourceRef


class AssistantComposeRequest(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    query: AssistantQuery
    facts: list[AssistantFact | AssistantCompactFact] = Field(min_length=1, max_length=35)
    packing: Literal["legacy", "visual_priority", "balanced_evidence", "compact_selection"] = "legacy"
    composition: Literal["legacy", "evidence", "selection"] = "legacy"

    @model_validator(mode="after")
    def check_unique_facts(self):
        if len({fact.pair() for fact in self.facts}) != len(self.facts):
            raise ValueError("Duplicate facts")
        if self.packing == "compact_selection":
            if self.composition != "selection":
                raise ValueError("Compact packing requires selection")
        elif any(int(fact.source_ref[1:]) > 5 for fact in self.facts):
            raise ValueError("Source outside the fixed context")
        return self

    def prompt_data(self) -> dict:
        if self.packing == "legacy":
            return self.model_dump(exclude={"packing", "composition"})

        # This compact layout must match AssistantRagContext::inputBytes in Laravel.
        sources: dict[str, dict[str, str]] = {}
        for fact in self.facts:
            source = sources.setdefault(fact.source_ref, {"source_ref": fact.source_ref})
            source[fact.fact_ref] = f"Palette colors: {fact.value}" if fact.fact_ref == "f8" else fact.value
        return {"query": self.query, "facts": list(sources.values())}


class AssistantComposePlan(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    action: Literal["compose", "insufficient_evidence"]
    selections: list[AssistantFactRef] = Field(max_length=5)

    @model_validator(mode="after")
    def check_selection(self):
        if bool(self.selections) != (self.action == "compose"):
            raise ValueError("Selections do not match action")
        if len({selection.pair() for selection in self.selections}) != len(self.selections):
            raise ValueError("Duplicate selections")
        return self


class AssistantEvidenceSelection(AssistantFactRef):
    match: Literal["supported", "partial"]


class AssistantEvidencePlan(AssistantComposePlan):
    selections: list[AssistantEvidenceSelection] = Field(max_length=5)

    def check_evidence(self, facts: list[AssistantFact]) -> None:
        values = {fact.pair(): fact.value.casefold() for fact in facts}
        by_source: dict[str, list[AssistantEvidenceSelection]] = defaultdict(list)
        for selection in self.selections:
            if selection.pair() not in values:
                raise ValueError("Unknown assistant fact")
            by_source[selection.source_ref].append(selection)
        for selections in by_source.values():
            if (len(selections) > 2 or len({s.match for s in selections}) != 1
                    or any(s.fact_ref in {"f7", "f8"} for s in selections)
                    or len({values[s.pair()] for s in selections}) != len(selections)):
                raise ValueError("Unsupported or repeated evidence")


class AssistantSelectionRef(AssistantFactRef):
    source_ref: SelectionSourceRef
    fact_ref: Literal["f1", "f2", "f3", "f4", "f5", "f6", "f9", "f10", "f11"]


class AssistantSelectionPlan(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    selections: list[AssistantSelectionRef] = Field(max_length=5)

class AssistantSelectionResult(AssistantComposePlan):
    selections: list[AssistantSelectionRef] = Field(max_length=5)

    @classmethod
    def from_selection(cls, plan: AssistantSelectionPlan, facts: list[AssistantFact | AssistantCompactFact]):
        allowed = {fact.pair() for fact in facts}
        if any(ref.pair() not in allowed for ref in plan.selections):
            raise ValueError("Unknown assistant fact")
        by_source: dict[str, AssistantSelectionRef] = {}
        for ref in plan.selections:
            by_source.setdefault(ref.source_ref, ref)
        return cls(action="compose" if by_source else "insufficient_evidence", selections=list(by_source.values()))


class AssistantFollowupRequest(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    query: AssistantQuery
    previous_queries: list[AssistantQuery] = Field(max_length=4)
    facts: list[AssistantFact] = Field(max_length=35)

    @model_validator(mode="after")
    def check_unique_facts(self):
        if len({fact.pair() for fact in self.facts}) != len(self.facts):
            raise ValueError("Duplicate facts")
        return self


class AssistantFollowupPlan(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    action: Literal["new_search", "use_previous", "clarify"]
    source_refs: list[AssistantSourceRef] = Field(max_length=5)

    @model_validator(mode="after")
    def check_sources(self):
        if bool(self.source_refs) != (self.action == "use_previous"):
            raise ValueError("Source references do not match action")
        if len(set(self.source_refs)) != len(self.source_refs):
            raise ValueError("Duplicate source references")
        return self
