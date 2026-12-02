"""Local gallery: a small web server on 127.0.0.1 only, to review thousands of images
with thumbnails, filters and keyboard shortcuts. Nothing leaves this computer."""
from __future__ import annotations

import json
import mimetypes
import re
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlparse

from store import SCREENSHOT, SMALL, STATES, Store, normalize_topics

HERE = Path(__file__).resolve().parent
SHA1 = re.compile(r"^[0-9a-f]{40}$")
PAGE_SIZE = 120
# Fewer good local matches than this and the gallery also looks on Pixabay.
ENOUGH_LOCAL = 6

# Suggested topics for school homework; the person can type any other.
SCHOOL_TOPICS = [
    "abecedario", "números", "animales", "animales domésticos", "animales salvajes", "dinosaurios",
    "plantas", "partes de la planta", "frutas", "verduras", "plato del bien comer", "higiene",
    "cuerpo humano", "aparato digestivo", "aparato respiratorio", "aparato circulatorio", "esqueleto", "sentidos",
    "sistema solar", "planetas", "luna", "estaciones del año", "ciclo del agua", "estados de la materia",
    "contaminación", "reciclaje", "cuidado del medio ambiente", "ecosistemas",
    "mapa de méxico", "estados de méxico", "mapas", "banderas", "bandera de méxico", "escudo nacional",
    "himno nacional", "próceres", "independencia de méxico", "revolución mexicana", "benito juárez",
    "miguel hidalgo", "día de muertos", "navidad", "día de la madre", "día del niño", "día de la bandera",
    "fiestas patrias", "valores", "derechos de los niños", "prevención del abuso infantil", "mi cuerpo es mío",
    "bullying", "emociones", "familia", "oficios y profesiones", "medios de transporte", "medios de comunicación",
    "señales de tránsito", "figuras geométricas", "fracciones", "colores", "dibujos para colorear",
]


class LazyEngine:
    """Loads the local AI on the first search, so the gallery opens at once."""

    def __init__(self, cache: Path | None):
        self.cache, self.engine, self.error = cache, None, None

    def get(self):
        if self.engine is None and self.error is None and self.cache is not None:
            try:
                from ai import ClipEngine

                self.engine = ClipEngine(self.cache)
            except Exception as e:  # missing packages or model
                self.error = str(e)
        return self.engine


def usable_match(row: dict, score: float) -> bool:
    """A local result worth giving to a customer: close enough, not personal, not set aside."""
    from ai import GOOD_MATCH

    return (score >= GOOD_MATCH and row["ai_kind"] != "personal"
            and row["state"] not in ("descartada", SMALL, SCREENSHOT))


def make_handler(store: Store, thumbs: Path, engine: LazyEngine | None = None, data: Path | None = None, pixabay=None):
    engine = engine or LazyEngine(None)
    if pixabay is None and data is not None:
        from pixabay import Pixabay

        pixabay = Pixabay("")

    def pixabay_client():
        """Reads the key on every use, so it can be set while the gallery is open."""
        if pixabay is None:
            return None
        if data is not None:
            from pixabay import load_key

            pixabay.key = load_key(data) or pixabay.key
        return pixabay

    class Handler(BaseHTTPRequestHandler):
        def log_message(self, *args):  # quiet console
            pass

        def _send(self, code: int, body: bytes, content_type: str) -> None:
            self.send_response(code)
            self.send_header("Content-Type", content_type)
            self.send_header("Content-Length", str(len(body)))
            self.send_header("Cache-Control", "no-store" if content_type.startswith("application/json") else "max-age=3600")
            self.end_headers()
            self.wfile.write(body)

        def _json(self, data, code: int = 200) -> None:
            self._send(code, json.dumps(data, ensure_ascii=False).encode("utf-8"), "application/json; charset=utf-8")

        def _file(self, path: Path) -> None:
            if not path.is_file():
                self._send(404, b"no encontrado", "text/plain; charset=utf-8")
                return
            content_type = mimetypes.guess_type(path.name)[0] or "application/octet-stream"
            self._send(200, path.read_bytes(), content_type)

        def do_GET(self):
            url = urlparse(self.path)
            if url.path == "/":
                self._send(200, (HERE / "gallery.html").read_bytes(), "text/html; charset=utf-8")
            elif url.path == "/api/images":
                query = {k: v[0] for k, v in parse_qs(url.query).items()}
                page = max(1, int(query.get("page", "1") or 1))
                state = query.get("state") or None
                ai_kind = query.get("ai") if query.get("ai") in ("personal", "generica") else None
                search = (query.get("q") or "").strip()
                search_info = None
                if search:
                    from ai import search_scored

                    found = engine.get()
                    if found is None:
                        error = "La IA local no está instalada: corre instalar.cmd. " + (engine.error or "")
                        if pixabay is None:
                            self._json({"error": error}, 503)
                            return
                        # Without the local AI, the outside search is the only one left.
                        items, total = [], 0
                        search_info = {"good": 0, "external": True, "ai_error": error}
                    else:
                        ranked = search_scored(store, found, search)
                        scores = dict(ranked)
                        rows = store.get_many([sha1 for sha1, _ in ranked])
                        for row in rows:
                            row["score"] = round(scores[row["sha1"]], 3)
                            row["good"] = usable_match(row, scores[row["sha1"]])
                        good = sum(1 for row in rows if row["good"])
                        total = len(rows)
                        items = rows[(page - 1) * PAGE_SIZE: page * PAGE_SIZE]
                        search_info = {"good": good, "external": good < ENOUGH_LOCAL and pixabay is not None}
                else:
                    items, total = store.page(state if state in STATES else None, query.get("topic") or None,
                                              (page - 1) * PAGE_SIZE, PAGE_SIZE, ai_kind)
                self._json({
                    "items": items, "total": total, "page": page, "page_size": PAGE_SIZE,
                    "counts": store.counts(), "topics": store.topics(), "skipped": store.skipped(),
                    "ai_counts": store.ai_counts(), "ai_pending": store.pending_ai(),
                    "school_topics": SCHOOL_TOPICS, "search": search_info,
                })
            elif url.path == "/api/pixabay":
                self._pixabay_search({k: v[0] for k, v in parse_qs(url.query).items()})
            elif url.path.startswith("/thumb/") and SHA1.match(url.path[7:]):
                self._file(thumbs / f"{url.path[7:]}.jpg")
            elif url.path.startswith("/original/") and SHA1.match(url.path[10:]):
                row = store.get(url.path[10:])
                self._file(Path(row["path"])) if row else self._send(404, b"", "text/plain")
            else:
                self._send(404, b"no encontrado", "text/plain; charset=utf-8")

        def _pixabay_search(self, query: dict) -> None:
            from pixabay import PixabayError, source_id

            client = pixabay_client()
            if client is None:
                self._json({"error": "Pixabay no está configurado."}, 400)
                return
            try:
                result = client.search(query.get("q", ""), query.get("tipo", "ilustracion"),
                                       max(1, int(query.get("page", "1") or 1)))
            except PixabayError as e:
                self._json({"error": str(e)}, 400)
                return
            saved = store.sources("pixabay:")
            for hit in result["hits"]:
                hit["saved"] = source_id(hit["id"]) in saved
            self._json(result)

        def _pixabay_save(self, body: dict) -> None:
            from pixabay import save

            client = pixabay_client()
            if client is None or data is None:
                self._json({"error": "Pixabay no está configurado."}, 400)
                return
            ids = [int(i) for i in body.get("ids", []) if str(i).isdigit()]
            topics = [str(t) for t in body.get("topics", []) if str(t).strip()]
            result = save(client, store, data, ids, topics)
            # When the local AI is already loaded, analyse the new images so search finds them now.
            if result["saved"] and engine.engine is not None:
                from ai import analyse_some

                analyse_some(store, engine.engine, thumbs, SCHOOL_TOPICS, result["saved"])
            self._json({**result, "counts": store.counts(), "topics": store.topics()})

        def do_POST(self):
            path = urlparse(self.path).path
            if path not in ("/api/mark", "/api/pixabay/guardar"):
                self._send(404, b"", "text/plain")
                return
            try:
                body = json.loads(self.rfile.read(int(self.headers.get("Content-Length", 0))) or b"{}")
                if path == "/api/pixabay/guardar":
                    self._pixabay_save(body)
                    return
                sha1s = [s for s in body.get("sha1s", []) if SHA1.match(str(s))]
                if "add_topics" in body:
                    for sha1 in sha1s:
                        row = store.get(sha1)
                        if row:
                            current = [t for t in row["topics"].split(",") if t]
                            store.mark([sha1], topics=current + list(body["add_topics"]))
                if "remove_topic" in body:
                    for sha1 in sha1s:
                        row = store.get(sha1)
                        if row:
                            store.mark([sha1], topics=[t for t in row["topics"].split(",") if t and t != body["remove_topic"]])
                if "topics" in body:
                    store.mark(sha1s, topics=list(body["topics"]))
                if "state" in body:
                    store.mark(sha1s, state=body["state"])
            except (ValueError, KeyError) as e:
                self._json({"error": str(e)}, 422)
                return
            self._json({"ok": True, "counts": store.counts(), "topics": store.topics(),
                        "items": store.get_many(sha1s)})

    return Handler


def serve(store: Store, thumbs: Path, port: int, model_cache: Path | None = None,
          data: Path | None = None) -> ThreadingHTTPServer:
    return ThreadingHTTPServer(("127.0.0.1", port), make_handler(store, thumbs, LazyEngine(model_cache), data))


def topics_text(topics: str) -> str:
    return normalize_topics(topics.split(","))
