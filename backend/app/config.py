"""Einstellungen, alle per Umgebungsvariable überschreibbar."""

import os
from dataclasses import dataclass
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]


@dataclass(frozen=True)
class Settings:
    db_path: Path
    frontend_dir: Path
    seed_file: Path | None
    timezone: str

    @classmethod
    def from_env(cls) -> "Settings":
        seed = os.environ.get("FD_SEED_FILE")
        default_seed = ROOT / "backend" / "seed.json"
        return cls(
            db_path=Path(os.environ.get("FD_DB_PATH", ROOT / "data" / "familiendashboard.db")),
            frontend_dir=Path(os.environ.get("FD_FRONTEND_DIR", ROOT / "frontend")),
            seed_file=Path(seed) if seed else (default_seed if default_seed.exists() else None),
            timezone=os.environ.get("FD_TIMEZONE", "Europe/Berlin"),
        )
