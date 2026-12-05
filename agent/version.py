"""The agent's own version: written into VERSION by the server when it packs the agent."""
from __future__ import annotations

from pathlib import Path

BASE_DIR = Path(__file__).resolve().parent


def agent_version(agent_dir: Path = BASE_DIR) -> str | None:
    try:
        return (Path(agent_dir) / "VERSION").read_text(encoding="utf-8").strip() or None
    except OSError:
        return None
