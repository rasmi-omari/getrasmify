from __future__ import annotations

from dataclasses import dataclass
from typing import Literal

Operation = Literal[
    "convert",
    "png2jpg",
    "jpg2png",
    "compress",
    "resize",
    "clean",
    "webp",
    "bg",
    "shadow",
    "outfit",
    "upscale",
]


@dataclass(frozen=True, slots=True)
class ProcessedImage:
    """``url`` is a signed link that works for 7 days for anyone who has it."""

    url: str
    op: str
    format: str
    size: int
    credits_charged: float
    credits_remaining: float
    original_size: int | None = None


@dataclass(frozen=True, slots=True)
class CreditPack:
    id: str
    label: str
    credits: int
    price: float


@dataclass(frozen=True, slots=True)
class Rate:
    op: str
    cost: float
    note: str


@dataclass(frozen=True, slots=True)
class KeyStatus:
    plan: str
    credits_remaining: float
    packs: tuple[CreditPack, ...]


@dataclass(frozen=True, slots=True)
class Account:
    plan: str
    credits_remaining: float
    credit_limit: float
    can_optimize: bool


@dataclass(frozen=True, slots=True)
class Pricing:
    currency: str
    packs: tuple[CreditPack, ...]
    rates: tuple[Rate, ...]
