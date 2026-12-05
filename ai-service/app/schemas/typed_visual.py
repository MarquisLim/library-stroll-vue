import re
from typing import Annotated, Literal

from pydantic import BaseModel, ConfigDict, Field, field_validator, model_validator


VisualType = Literal[
    "photograph", "painting", "drawing", "print", "engraving", "digital_illustration",
    "rendering", "mixed", "other", "unknown",
]
BackgroundColor = Literal[
    "red", "blue", "yellow", "white", "black", "green", "brown", "orange", "pink",
    "purple", "gray", "turquoise", "burgundy", "beige", "gold", "cream",
]


class TypedBackground(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    state: Literal["known", "ambiguous", "absent", "unknown"]
    colors: Annotated[list[BackgroundColor], Field(max_length=4)]

    @model_validator(mode="after")
    def validate_colors(self) -> "TypedBackground":
        if bool(self.colors) != (self.state == "known") or len(set(self.colors)) != len(self.colors):
            raise ValueError("known backgrounds require distinct colors; other states require an empty list")
        return self


class TypedSubject(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)

    id: Annotated[str, Field(pattern=r"^s[1-8]$")]
    name: Annotated[str, Field(max_length=64)]
    role: Literal["primary", "secondary", "incidental", "unknown"]

    @field_validator("name")
    @classmethod
    def validate_name(cls, name: str) -> str:
        if not re.fullmatch(r"[a-z]+(?: [a-z]+){0,3}", name):
            raise ValueError("expected a lowercase English object label of one to four words")
        return name


class TypedVisualMetadata(BaseModel):
    """Optional image-only observations; provenance is bound by the caller."""

    model_config = ConfigDict(extra="forbid", strict=True)

    visual_type: VisualType
    background: TypedBackground
    subjects: Annotated[list[TypedSubject], Field(max_length=8)]

    @model_validator(mode="after")
    def validate_subjects(self) -> "TypedVisualMetadata":
        if len({subject.id for subject in self.subjects}) != len(self.subjects):
            raise ValueError("duplicate local subject identifier")
        if len({subject.name for subject in self.subjects}) != len(self.subjects):
            raise ValueError("use one role per object label; this schema does not encode instance counts")
        return self
