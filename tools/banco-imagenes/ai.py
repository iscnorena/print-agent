"""Local AI with a multilingual CLIP model: it reads images and Spanish text on this
computer's CPU. Nothing is sent anywhere; the model is downloaded once.

It only suggests: whether an image looks personal (people, IDs, documents, chats)
or generic (drawings, school charts, maps), which school topics fit, and which
images match a search like "volcán". A person always decides.
"""
from __future__ import annotations

import os
from pathlib import Path
from typing import Callable, Protocol, Sequence

import numpy as np

MODEL = "xlm-roberta-base-ViT-B-32"
PRETRAINED = "laion5b_s13b_b90k"

PERSONAL = [
    "una foto de una persona", "una selfie", "una foto de una familia o un grupo de personas",
    "una foto de un bebé o un niño", "una credencial o identificación oficial", "un acta o documento oficial",
    "un documento escaneado con mucho texto", "una captura de pantalla de un celular", "un recibo o ticket de compra",
    "una foto de una boda, bautizo o fiesta",
]
GENERIC = [
    "un dibujo o ilustración", "una lámina escolar educativa", "un esquema con nombres de sus partes",
    "una caricatura", "un dibujo para colorear en blanco y negro", "un mapa", "un cartel o infografía",
    "una imagen prediseñada", "un diagrama para una tarea escolar",
]

# How much of the probability must point to "personal" to call it personal.
PERSONAL_THRESHOLD = 0.5
# A topic is suggested when it takes at least this share among all topics.
TOPIC_SHARE = 0.08


class Engine(Protocol):
    def embed_images(self, paths: Sequence[Path]) -> np.ndarray: ...

    def embed_texts(self, texts: Sequence[str]) -> np.ndarray: ...


class ClipEngine:
    """The real model. Loading it takes a few seconds; the first time it downloads ~1.5 GB."""

    def __init__(self, cache: Path):
        cache.mkdir(parents=True, exist_ok=True)
        os.environ.setdefault("HF_HOME", str(cache))
        import open_clip
        import torch

        torch.set_num_threads(max(1, (os.cpu_count() or 2) - 1))
        self.torch = torch
        self.model, _, self.preprocess = open_clip.create_model_and_transforms(MODEL, pretrained=PRETRAINED, cache_dir=str(cache))
        self.model.eval()
        self.tokenizer = open_clip.get_tokenizer(MODEL)

    def _normalized(self, features) -> np.ndarray:
        features = features / features.norm(dim=-1, keepdim=True)
        return features.cpu().numpy().astype(np.float32)

    def embed_images(self, paths: Sequence[Path]) -> np.ndarray:
        from PIL import Image

        batch = []
        for path in paths:
            with Image.open(path) as image:
                batch.append(self.preprocess(image.convert("RGB")))
        with self.torch.no_grad():
            return self._normalized(self.model.encode_image(self.torch.stack(batch)))

    def embed_texts(self, texts: Sequence[str]) -> np.ndarray:
        with self.torch.no_grad():
            return self._normalized(self.model.encode_text(self.tokenizer(list(texts))))


def softmax(values: np.ndarray) -> np.ndarray:
    values = values - values.max()
    exp = np.exp(values)
    return exp / exp.sum()


def classify_kind(embedding: np.ndarray, personal: np.ndarray, generic: np.ndarray) -> tuple[str, float]:
    probs = softmax(100 * np.concatenate([personal @ embedding, generic @ embedding]))
    p_personal = float(probs[: len(personal)].sum())
    if p_personal >= PERSONAL_THRESHOLD:
        return "personal", p_personal
    return "generica", 1 - p_personal


def suggest_topics(embedding: np.ndarray, topic_vectors: np.ndarray, topics: Sequence[str], limit: int = 3) -> list[str]:
    probs = softmax(100 * (topic_vectors @ embedding))
    order = np.argsort(-probs)
    picked = [topics[i] for i in order[:limit] if probs[i] >= TOPIC_SHARE]
    return picked or [topics[order[0]]]


def topic_prompt(topic: str) -> str:
    return f"una imagen escolar de {topic}"


def analyse(store, engine: Engine, thumbs: Path, topics: Sequence[str], batch: int = 16,
            progress: Callable[[int], None] | None = None) -> int:
    """Classify every image not analysed yet (from its thumbnail) and keep its embedding for search."""
    personal = engine.embed_texts(PERSONAL)
    generic = engine.embed_texts(GENERIC)
    topic_vectors = engine.embed_texts([topic_prompt(t) for t in topics])
    done = 0
    while rows := store.without_ai(batch):
        _analyse_rows(store, engine, thumbs, topics, rows, personal, generic, topic_vectors)
        done += len(rows)
        if progress:
            progress(done)
    return done


def analyse_some(store, engine: Engine, thumbs: Path, topics: Sequence[str], sha1s: Sequence[str]) -> None:
    """Same as analyse, only for the given images (just saved from Pixabay), so search finds them at once."""
    if not sha1s:
        return
    _analyse_rows(store, engine, thumbs, topics, [{"sha1": s} for s in sha1s],
                  engine.embed_texts(PERSONAL), engine.embed_texts(GENERIC),
                  engine.embed_texts([topic_prompt(t) for t in topics]))


def _analyse_rows(store, engine, thumbs, topics, rows, personal, generic, topic_vectors) -> None:
    present = [r for r in rows if (thumbs / f"{r['sha1']}.jpg").is_file()]
    for row in rows:
        if row not in present:
            store.set_ai(row["sha1"], "sin miniatura", 0.0, [], b"")
    if present:
        embeddings = engine.embed_images([thumbs / f"{r['sha1']}.jpg" for r in present])
        for row, embedding in zip(present, embeddings):
            kind, score = classify_kind(embedding, personal, generic)
            suggested = suggest_topics(embedding, topic_vectors, topics) if kind == "generica" else []
            store.set_ai(row["sha1"], kind, score, suggested, embedding.astype(np.float32).tobytes())
    store.commit()


# Image-text similarity (cosine) from which a result really shows what was asked.
# CLIP rarely goes above ~0.35; unrelated images sit around 0.10-0.20.
GOOD_MATCH = 0.24


def search_scored(store, engine: Engine, query: str, limit: int = 240) -> list[tuple[str, float]]:
    """(sha1, similarity) of the images closest to a Spanish description, best first."""
    sha1s, matrix = store.embeddings()
    if not sha1s:
        return []
    vector = engine.embed_texts([query.strip()])[0]
    scores = matrix @ vector
    return [(sha1s[i], float(scores[i])) for i in np.argsort(-scores)[:limit]]


def search(store, engine: Engine, query: str, limit: int = 240) -> list[str]:
    """Images closest to a Spanish description, best first."""
    return [sha1 for sha1, _ in search_scored(store, engine, query, limit)]
