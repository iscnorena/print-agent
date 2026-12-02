"""Local index of the images found: one row per distinct image (by content hash)."""
from __future__ import annotations

import sqlite3
from pathlib import Path

# Review states. "pending" waits for a person; the rest were decided by the scan or by a person.
PENDING, KEEP, DISCARD = "pendiente", "sirve", "descartada"
SMALL, SCREENSHOT = "chica", "captura"
STATES = (PENDING, KEEP, DISCARD, SMALL, SCREENSHOT)

SCHEMA = """
CREATE TABLE IF NOT EXISTS images (
    sha1 TEXT PRIMARY KEY,
    path TEXT NOT NULL,          -- first place it was found
    name TEXT NOT NULL,
    width INTEGER NOT NULL,
    height INTEGER NOT NULL,
    bytes INTEGER NOT NULL,
    modified TEXT NOT NULL,      -- file date, YYYY-MM-DD
    copies INTEGER NOT NULL DEFAULT 1,
    state TEXT NOT NULL,
    topics TEXT NOT NULL DEFAULT '',   -- comma separated, lower case
    suggested TEXT NOT NULL DEFAULT '' -- AI suggestion, never applied on its own
);
CREATE INDEX IF NOT EXISTS images_state ON images(state);
-- AI columns are added by Store.__init__ on older indexes.
CREATE TABLE IF NOT EXISTS skipped (
    extension TEXT PRIMARY KEY,
    count INTEGER NOT NULL
);
"""


class Store:
    def __init__(self, path: Path):
        path.parent.mkdir(parents=True, exist_ok=True)
        self.db = sqlite3.connect(path, check_same_thread=False)
        self.db.row_factory = sqlite3.Row
        self.db.executescript(SCHEMA)
        columns = {r["name"] for r in self.db.execute("PRAGMA table_info(images)")}
        for column, definition in (("ai_kind", "TEXT NOT NULL DEFAULT ''"), ("ai_score", "REAL NOT NULL DEFAULT 0"),
                                   ("embedding", "BLOB"),
                                   # Where it came from when it is not a shop file: "pixabay:<id>", page and author.
                                   ("source", "TEXT NOT NULL DEFAULT ''"), ("source_url", "TEXT NOT NULL DEFAULT ''"),
                                   ("author", "TEXT NOT NULL DEFAULT ''")):
            if column not in columns:
                self.db.execute(f"ALTER TABLE images ADD COLUMN {column} {definition}")
        self.db.commit()

    def close(self) -> None:
        self.db.close()

    # --- scanning -------------------------------------------------------
    def has(self, sha1: str) -> bool:
        return self.db.execute("SELECT 1 FROM images WHERE sha1 = ?", (sha1,)).fetchone() is not None

    def add_copy(self, sha1: str) -> None:
        self.db.execute("UPDATE images SET copies = copies + 1 WHERE sha1 = ?", (sha1,))

    def add(self, row: dict) -> None:
        self.db.execute(
            "INSERT INTO images (sha1, path, name, width, height, bytes, modified, state) "
            "VALUES (:sha1, :path, :name, :width, :height, :bytes, :modified, :state)",
            row,
        )

    def set_source(self, sha1: str, source: str, url: str, author: str) -> None:
        self.db.execute("UPDATE images SET source = ?, source_url = ?, author = ? WHERE sha1 = ?", (source, url, author, sha1))

    def by_source(self, source: str) -> str | None:
        row = self.db.execute("SELECT sha1 FROM images WHERE source = ?", (source,)).fetchone()
        return row["sha1"] if row else None

    def sources(self, prefix: str) -> set[str]:
        return {r["source"] for r in self.db.execute("SELECT source FROM images WHERE source LIKE ?", (prefix + "%",))}

    def count_skipped(self, extension: str) -> None:
        self.db.execute(
            "INSERT INTO skipped (extension, count) VALUES (?, 1) "
            "ON CONFLICT(extension) DO UPDATE SET count = count + 1",
            (extension or "(sin extensión)",),
        )

    def commit(self) -> None:
        self.db.commit()

    # --- gallery --------------------------------------------------------
    def page(self, state: str | None, topic: str | None, offset: int, limit: int,
             ai_kind: str | None = None) -> tuple[list[dict], int]:
        where, args = [], []
        if ai_kind:
            where.append("ai_kind = ?")
            args.append(ai_kind)
        if state:
            where.append("state = ?")
            args.append(state)
        if topic:
            where.append("(',' || topics || ',') LIKE ?")
            args.append(f"%,{topic.strip().lower()},%")
        clause = ("WHERE " + " AND ".join(where)) if where else ""
        total = self.db.execute(f"SELECT COUNT(*) FROM images {clause}", args).fetchone()[0]
        rows = self.db.execute(
            f"SELECT {LIST_COLUMNS} "
            f"FROM images {clause} ORDER BY modified DESC, sha1 LIMIT ? OFFSET ?",
            [*args, limit, offset],
        ).fetchall()
        return [dict(r) for r in rows], total

    def get(self, sha1: str) -> dict | None:
        row = self.db.execute("SELECT * FROM images WHERE sha1 = ?", (sha1,)).fetchone()
        return dict(row) if row else None

    def mark(self, sha1s: list[str], state: str | None = None, topics: list[str] | None = None) -> int:
        changed = 0
        for sha1 in sha1s:
            if state is not None:
                if state not in STATES:
                    raise ValueError(f"unknown state {state!r}")
                changed += self.db.execute("UPDATE images SET state = ? WHERE sha1 = ?", (state, sha1)).rowcount
            if topics is not None:
                changed += self.db.execute(
                    "UPDATE images SET topics = ? WHERE sha1 = ?", (normalize_topics(topics), sha1)
                ).rowcount
        self.db.commit()
        return changed

    def get_many(self, sha1s: list[str]) -> list[dict]:
        """Rows in the given order (search results)."""
        if not sha1s:
            return []
        marks = ",".join("?" * len(sha1s))
        rows = {r["sha1"]: dict(r) for r in self.db.execute(f"SELECT {LIST_COLUMNS} FROM images WHERE sha1 IN ({marks})", sha1s)}
        return [rows[s] for s in sha1s if s in rows]

    # --- local AI -------------------------------------------------------
    def without_ai(self, limit: int) -> list[dict]:
        return [dict(r) for r in self.db.execute(
            "SELECT sha1 FROM images WHERE embedding IS NULL AND state NOT IN (?, ?) LIMIT ?", (SMALL, SCREENSHOT, limit))]

    def set_ai(self, sha1: str, kind: str, score: float, suggested: list[str], embedding: bytes) -> None:
        self.db.execute(
            "UPDATE images SET ai_kind = ?, ai_score = ?, suggested = ?, embedding = ? WHERE sha1 = ?",
            (kind, round(score, 3), normalize_topics(suggested), embedding, sha1),
        )

    def embeddings(self):
        import numpy as np

        rows = self.db.execute("SELECT sha1, embedding FROM images WHERE embedding IS NOT NULL AND length(embedding) > 0").fetchall()
        if not rows:
            return [], np.zeros((0, 0), dtype=np.float32)
        return [r["sha1"] for r in rows], np.stack([np.frombuffer(r["embedding"], dtype=np.float32) for r in rows])

    def ai_counts(self) -> dict[str, int]:
        rows = self.db.execute("SELECT ai_kind, COUNT(*) AS n FROM images WHERE ai_kind != '' GROUP BY ai_kind").fetchall()
        return {r["ai_kind"]: r["n"] for r in rows}

    def pending_ai(self) -> int:
        return self.db.execute("SELECT COUNT(*) FROM images WHERE embedding IS NULL AND state NOT IN (?, ?)", (SMALL, SCREENSHOT)).fetchone()[0]

    def counts(self) -> dict[str, int]:
        rows = self.db.execute("SELECT state, COUNT(*) AS n FROM images GROUP BY state").fetchall()
        result = {state: 0 for state in STATES}
        result.update({r["state"]: r["n"] for r in rows})
        return result

    def skipped(self) -> dict[str, int]:
        rows = self.db.execute("SELECT extension, count FROM skipped ORDER BY count DESC").fetchall()
        return {r["extension"]: r["count"] for r in rows}

    def topics(self) -> list[tuple[str, int]]:
        found: dict[str, int] = {}
        for (topics,) in self.db.execute("SELECT topics FROM images WHERE topics != ''"):
            for topic in topics.split(","):
                found[topic] = found.get(topic, 0) + 1
        return sorted(found.items(), key=lambda item: (-item[1], item[0]))

    def kept(self) -> list[dict]:
        return [dict(r) for r in self.db.execute("SELECT * FROM images WHERE state = ? ORDER BY topics, name", (KEEP,))]


LIST_COLUMNS = ("sha1, name, width, height, bytes, modified, copies, state, topics, suggested, ai_kind, ai_score, "
                "source, source_url, author")


def normalize_topics(topics: list[str]) -> str:
    seen: list[str] = []
    for topic in topics:
        topic = " ".join(topic.strip().lower().split())
        if topic and topic not in seen:
            seen.append(topic.replace(",", " "))
    return ",".join(seen)
