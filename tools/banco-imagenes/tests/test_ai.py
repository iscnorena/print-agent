import json
import sys
import threading
import urllib.request
from pathlib import Path

import numpy as np
from PIL import Image

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from ai import GENERIC, PERSONAL, analyse, classify_kind, search, suggest_topics  # noqa: E402
from banco import main  # noqa: E402
from gallery import make_handler  # noqa: E402
from http.server import ThreadingHTTPServer  # noqa: E402
from store import Store  # noqa: E402

TOPICS = ["planetas", "aparato digestivo", "mapa de méxico"]


def unit(*values):
    v = np.array(values, dtype=np.float32)
    return v / np.linalg.norm(v)


class FakeEngine:
    """Red thumbnails look like people; blue ones like a school chart of the planets."""

    def embed_images(self, paths):
        out = []
        for path in paths:
            r, g, b = Image.open(path).convert("RGB").resize((1, 1)).getpixel((0, 0))
            out.append(unit(1, 0, 0, 0) if r > b else unit(0, 1, 0.6, 0))
        return np.stack(out)

    def embed_texts(self, texts):
        out = []
        for text in texts:
            if text in PERSONAL:
                out.append(unit(1, 0, 0, 0))
            elif text in GENERIC:
                out.append(unit(0, 1, 0, 0))
            elif "planetas" in text or "sistema solar" in text:
                out.append(unit(0, 0, 1, 0))
            else:
                out.append(unit(0, 0, 0, 1))
        return np.stack(out)


class Lazy:
    def __init__(self, engine):
        self.engine, self.error = engine, None

    def get(self):
        return self.engine


def scanned(tmp_path):
    files = tmp_path / "archivos"
    files.mkdir()
    Image.new("RGB", (900, 1200), (220, 40, 40)).save(files / "familia.jpg")
    Image.new("RGB", (1200, 900), (30, 60, 220)).save(files / "planetas.jpg")
    Image.new("RGB", (1000, 1000), (40, 40, 200)).save(files / "otra-lamina.jpg")
    data = tmp_path / "datos"
    main(["--datos", str(data), "escanear", str(files)])
    return Store(data / "banco.sqlite"), data


def test_kind_and_topics_from_similarities():
    personal = np.stack([unit(1, 0, 0, 0)])
    generic = np.stack([unit(0, 1, 0, 0)])
    assert classify_kind(unit(1, 0.1, 0, 0), personal, generic)[0] == "personal"
    kind, score = classify_kind(unit(0.1, 1, 0, 0), personal, generic)
    assert kind == "generica" and score > 0.9
    topic_vectors = np.stack([unit(0, 0, 1, 0), unit(0, 0, 0, 1), unit(0, 1, 0, 0)])
    assert suggest_topics(unit(0, 0, 1, 0), topic_vectors, TOPICS)[0] == "planetas"


def test_analyses_each_image_once_and_searches_in_spanish(tmp_path):
    store, data = scanned(tmp_path)
    assert store.pending_ai() == 3

    assert analyse(store, FakeEngine(), data / "miniaturas", TOPICS) == 3
    assert store.pending_ai() == 0
    assert analyse(store, FakeEngine(), data / "miniaturas", TOPICS) == 0

    rows = {r["name"]: r for r in store.page(None, None, 0, 10)[0]}
    assert rows["familia.jpg"]["ai_kind"] == "personal"
    assert rows["familia.jpg"]["suggested"] == ""
    assert rows["planetas.jpg"]["ai_kind"] == "generica"
    assert rows["planetas.jpg"]["suggested"].split(",")[0] == "planetas"
    # Suggestions never become topics or decisions on their own.
    assert rows["planetas.jpg"]["topics"] == "" and rows["planetas.jpg"]["state"] == "pendiente"
    assert store.ai_counts() == {"personal": 1, "generica": 2}

    found = search(store, FakeEngine(), "sistema solar")
    assert store.get(found[0])["name"] in ("planetas.jpg", "otra-lamina.jpg")
    assert store.get(found[-1])["name"] == "familia.jpg"


def test_gallery_filters_by_ai_and_searches(tmp_path):
    store, data = scanned(tmp_path)
    analyse(store, FakeEngine(), data / "miniaturas", TOPICS)
    server = ThreadingHTTPServer(("127.0.0.1", 0), make_handler(store, data / "miniaturas", Lazy(FakeEngine())))
    threading.Thread(target=server.serve_forever, daemon=True).start()
    base = f"http://127.0.0.1:{server.server_address[1]}"
    try:
        personal = json.load(urllib.request.urlopen(f"{base}/api/images?state=&ai=personal"))
        assert [i["name"] for i in personal["items"]] == ["familia.jpg"]
        assert personal["ai_counts"] == {"personal": 1, "generica": 2}

        found = json.load(urllib.request.urlopen(f"{base}/api/images?q=" + urllib.parse.quote("planetas")))
        assert found["total"] == 3 and found["items"][-1]["name"] == "familia.jpg"
    finally:
        server.shutdown()


def test_gallery_says_when_the_local_ai_is_missing(tmp_path):
    store, data = scanned(tmp_path)

    class Missing:
        error = "No module named 'open_clip'"

        def get(self):
            return None

    server = ThreadingHTTPServer(("127.0.0.1", 0), make_handler(store, data / "miniaturas", Missing()))
    threading.Thread(target=server.serve_forever, daemon=True).start()
    try:
        urllib.request.urlopen(f"http://127.0.0.1:{server.server_address[1]}/api/images?q=volcan")
        raise AssertionError("expected 503")
    except urllib.error.HTTPError as e:
        assert e.code == 503
        assert "instalar.cmd" in json.load(e)["error"]
    finally:
        server.shutdown()
