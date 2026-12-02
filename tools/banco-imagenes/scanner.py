"""Walks a folder and indexes its images. Only images are opened; every other file
(PDF, Word, PowerPoint, ZIP…) is just counted by extension and never read."""
from __future__ import annotations

import hashlib
import os
from datetime import date
from pathlib import Path
from typing import Callable

from PIL import Image, ImageOps, UnidentifiedImageError

from store import PENDING, SCREENSHOT, SMALL, Store

try:  # iPhone photos; optional
    from pillow_heif import register_heif_opener

    register_heif_opener()
    HEIC = True
except ImportError:
    HEIC = False

IMAGE_EXTENSIONS = {".jpg", ".jpeg", ".png", ".webp", ".gif", ".bmp"} | ({".heic", ".heif"} if HEIC else set())

# Shorter side below this cannot print decently even 9 per sheet.
MIN_SIDE = 300
THUMB_SIZE = 320

# Phone screen widths: a tall image exactly this wide is almost always a screenshot of a chat.
PHONE_WIDTHS = {640, 720, 750, 828, 1080, 1125, 1170, 1179, 1242, 1284, 1290, 1440}


def is_screenshot(width: int, height: int, extension: str) -> bool:
    tall = height >= width * 1.9
    return tall and (width in PHONE_WIDTHS or extension == ".png")


def classify(width: int, height: int, extension: str) -> str:
    if min(width, height) < MIN_SIDE:
        return SMALL
    if is_screenshot(width, height, extension):
        return SCREENSHOT
    return PENDING


def sha1_of(path: Path) -> str:
    digest = hashlib.sha1()
    with path.open("rb") as f:
        for chunk in iter(lambda: f.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def add_image(store: Store, thumbs: Path, path: Path, state: str | None = None) -> tuple[str, bool] | None:
    """Index one image file (thumbnail included). Returns (sha1, is_new), or None if it cannot be
    opened. An image already indexed only counts one more copy."""
    thumbs.mkdir(parents=True, exist_ok=True)
    try:
        sha1 = sha1_of(path)
        if store.has(sha1):
            store.add_copy(sha1)
            return sha1, False
        with Image.open(path) as image:
            image = ImageOps.exif_transpose(image)
            width, height = image.size
            thumb = image.convert("RGB")
            thumb.thumbnail((THUMB_SIZE, THUMB_SIZE))
            thumb.save(thumbs / f"{sha1}.jpg", "JPEG", quality=80)
    except (OSError, UnidentifiedImageError, ValueError):
        return None
    store.add({
        "sha1": sha1,
        "path": str(path),
        "name": path.name,
        "width": width,
        "height": height,
        "bytes": path.stat().st_size,
        "modified": date.fromtimestamp(path.stat().st_mtime).isoformat(),
        "state": state or classify(width, height, path.suffix.lower()),
    })
    return sha1, True


def scan(folder: Path, store: Store, thumbs: Path, progress: Callable[[int, int], None] | None = None) -> dict:
    thumbs.mkdir(parents=True, exist_ok=True)
    stats = {"images": 0, "new": 0, "repeated": 0, "unreadable": 0, "skipped": 0}
    seen_files = 0

    for root, dirs, files in os.walk(folder):
        dirs[:] = [d for d in dirs if not d.startswith(".")]
        for filename in files:
            seen_files += 1
            path = Path(root) / filename
            extension = path.suffix.lower()
            if extension not in IMAGE_EXTENSIONS:
                store.count_skipped(extension)
                stats["skipped"] += 1
                continue

            stats["images"] += 1
            added = add_image(store, thumbs, path)
            if added is None:
                stats["unreadable"] += 1
                continue
            if not added[1]:
                stats["repeated"] += 1
                continue
            stats["new"] += 1
            if stats["new"] % 200 == 0:
                store.commit()
            if progress and seen_files % 100 == 0:
                progress(seen_files, stats["images"])

    store.commit()
    return stats
