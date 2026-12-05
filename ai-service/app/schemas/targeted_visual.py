from typing import Annotated, Literal

from pydantic import BaseModel, ConfigDict, Field, model_validator


class TargetedVisualCheck(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    condition_id: Annotated[str, Field(pattern=r"^c[1-9][0-9]?$", max_length=3)]
    kind: Literal["format", "background", "presence", "role"]
    state: Literal["supported", "contradicted", "unknown"]
    observation: Annotated[str, Field(min_length=1, max_length=48)]
    visibility: Literal["clear", "limited", "unknown"]
    ambiguous: bool
    basis: Literal["medium_cues", "background_field", "visible_object", "visual_focus", "insufficient"]
    reason: Annotated[str, Field(max_length=160)]

    @model_validator(mode="after")
    def validate_observation(self) -> "TargetedVisualCheck":
        if self.state != "unknown" and (self.ambiguous or self.visibility != "clear" or self.basis == "insufficient"):
            raise ValueError("ambiguous or insufficient observations cannot decide the condition")
        return self
