"""Pixabay as a second source for the bank: search free images (always with SafeSearch)
and save the ones a person picks into the same local index, with their topic.

The API key stays on this computer (PIXABAY_KEY or <datos>/pixabay.key). Search results are
cached for 24 hours, as the Pixabay API asks, and saved images are downloaded, never hotlinked.
"""
from __future__ import annotations

import json
import os
import time
import urllib.error
import urllib.request
from pathlib import Path
from typing import Callable
from urllib.parse import urlencode

from scanner import add_image
from store import KEEP, Store

API = "https://pixabay.com/api/"
KEY_FILE = "pixabay.key"
CACHE_SECONDS = 24 * 3600
TYPES = {"ilustracion": "illustration", "vector": "vector", "foto": "photo", "todas": "all"}
# Smaller than this prints poorly even half a sheet; Pixabay filters it for us.
MIN_WIDTH = 800


class PixabayError(Exception):
    """Message in Spanish, ready to show in the gallery."""


def load_key(data: Path) -> str:
    key = os.environ.get("PIXABAY_KEY", "").strip()
    if key:
        return key
    path = data / KEY_FILE
    return path.read_text(encoding="utf-8").strip() if path.is_file() else ""


def save_key(data: Path, key: str) -> None:
    data.mkdir(parents=True, exist_ok=True)
    (data / KEY_FILE).write_text(key.strip() + "\n", encoding="utf-8")


def http_get(url: str) -> bytes:
    request = urllib.request.Request(url, headers={"User-Agent": "banco-imagenes/1.0"})
    with urllib.request.urlopen(request, timeout=30) as response:
        return response.read()


class Pixabay:
    def __init__(self, key: str, fetch: Callable[[str], bytes] = http_get, clock: Callable[[], float] = time.time):
        self.key, self.fetch, self.clock = key, fetch, clock
        self.cache: dict[str, tuple[float, dict]] = {}
        self.hits: dict[int, dict] = {}  # last seen hits by id, to save them without asking again

    def _call(self, params: dict) -> dict:
        if not self.key:
            raise PixabayError("Falta la clave de Pixabay: corre pixabay-clave.cmd.")
        query = urlencode({"key": self.key, "lang": "es", "safesearch": "true", **params})
        cached = self.cache.get(query)
        if cached and self.clock() - cached[0] < CACHE_SECONDS:
            return cached[1]
        try:
            result = json.loads(self.fetch(f"{API}?{query}"))
        except urllib.error.HTTPError as e:
            if e.code == 429:
                raise PixabayError("Pixabay pide esperar un minuto (demasiadas búsquedas seguidas).") from e
            if e.code in (400, 401, 403):
                raise PixabayError("Pixabay rechazó la clave: revísala con pixabay-clave.cmd.") from e
            raise PixabayError(f"Pixabay respondió con error {e.code}.") from e
        except (urllib.error.URLError, TimeoutError, OSError) as e:
            raise PixabayError("No hay conexión con Pixabay. Revisa el internet.") from e
        except ValueError as e:
            raise PixabayError("Pixabay mandó una respuesta que no se entiende.") from e
        self.cache[query] = (self.clock(), result)
        return result

    def search(self, text: str, kind: str = "ilustracion", page: int = 1, per_page: int = 60) -> dict:
        text = " ".join(text.split())[:100]
        if not text:
            return {"total": 0, "hits": []}
        result = self._call({
            "q": text, "image_type": TYPES.get(kind, "all"), "min_width": MIN_WIDTH,
            "page": page, "per_page": per_page,
        })
        hits = [simplify(h) for h in result.get("hits", [])]
        self.hits.update({h["id"]: h for h in hits})
        return {"total": int(result.get("totalHits", 0)), "hits": hits}

    def hit(self, hit_id: int) -> dict:
        if hit_id not in self.hits:
            found = self._call({"id": hit_id}).get("hits", [])
            if not found:
                raise PixabayError(f"Pixabay ya no tiene la imagen {hit_id}.")
            self.hits[hit_id] = simplify(found[0])
        return self.hits[hit_id]


def simplify(hit: dict) -> dict:
    return {
        "id": int(hit["id"]),
        "preview": hit.get("webformatURL") or hit.get("previewURL", ""),
        "large": hit.get("largeImageURL") or hit.get("webformatURL", ""),
        "tags": hit.get("tags", ""),
        "user": hit.get("user", ""),
        "page_url": hit.get("pageURL", ""),
        "width": hit.get("imageWidth", 0),
        "height": hit.get("imageHeight", 0),
    }


def source_id(hit_id: int) -> str:
    return f"pixabay:{hit_id}"


def save(client: Pixabay, store: Store, data: Path, hit_ids: list[int], topics: list[str]) -> dict:
    """Downloads the picked images into <datos>/pixabay and adds them as "sirve" with the topics."""
    folder = data / "pixabay"
    folder.mkdir(parents=True, exist_ok=True)
    result = {"saved": [], "already": 0, "failed": 0}
    for hit_id in hit_ids:
        if store.by_source(source_id(hit_id)):
            result["already"] += 1
            continue
        try:
            hit = client.hit(hit_id)
            body = client.fetch(hit["large"])
        except (PixabayError, urllib.error.URLError, TimeoutError, OSError):
            result["failed"] += 1
            continue
        extension = Path(hit["large"].split("?")[0]).suffix.lower() or ".jpg"
        path = folder / f"pixabay-{hit_id}{extension}"
        path.write_bytes(body)
        added = add_image(store, data / "miniaturas", path, state=KEEP)
        if added is None:
            path.unlink(missing_ok=True)
            result["failed"] += 1
            continue
        sha1, new = added
        if not new:  # the same picture was already in the bank (maybe from a customer file)
            path.unlink(missing_ok=True)
            result["already"] += 1
            continue
        store.set_source(sha1, source_id(hit_id), hit["page_url"], hit["user"])
        current = [t for t in (store.get(sha1)["topics"] or "").split(",") if t]
        store.mark([sha1], state=KEEP, topics=current + topics)
        result["saved"].append(sha1)
    store.commit()
    return result
