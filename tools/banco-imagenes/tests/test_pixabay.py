import io
import json
import sys
import threading
import urllib.error
import urllib.parse
import urllib.request
from http.server import ThreadingHTTPServer
from pathlib import Path

import numpy as np
from PIL import Image

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from ai import analyse  # noqa: E402
from gallery import make_handler  # noqa: E402
from pixabay import Pixabay, PixabayError, load_key, save, save_key  # noqa: E402
from store import Store  # noqa: E402
from test_ai import TOPICS, FakeEngine, Lazy, scanned  # noqa: E402


def png(color) -> bytes:
    out = io.BytesIO()
    Image.new("RGB", (1200, 900), color).save(out, "PNG")
    return out.getvalue()


class FakePixabay:
    """Answers like the Pixabay API, offline, and remembers what was asked."""

    def __init__(self):
        self.calls = []

    def __call__(self, url: str) -> bytes:
        self.calls.append(url)
        if url.startswith("https://cdn.example/"):
            n = int(url.rsplit("/", 1)[1].split("_")[0])
            return png((30, 60, 120 + n))
        query = dict(urllib.parse.parse_qsl(urllib.parse.urlparse(url).query))
        if query["key"] == "mala":
            raise urllib.error.HTTPError(url, 400, "[ERROR 400] key is wrong", {}, None)
        hits = [{
            "id": 100 + i, "pageURL": f"https://pixabay.com/illustrations/volcan-{100 + i}/",
            "tags": "volcán, lava, montaña", "previewURL": "", "webformatURL": f"https://cdn.example/{100 + i}_640.png",
            "largeImageURL": f"https://cdn.example/{100 + i}_1280.png", "imageWidth": 1920, "imageHeight": 1280,
            "user": "autora",
        } for i in range(3)]
        if "id" in query:
            hits = [h for h in hits if str(h["id"]) == query["id"]]
        return json.dumps({"total": 3, "totalHits": 3, "hits": hits}).encode()


def test_search_is_safe_in_spanish_and_cached(tmp_path):
    fetch = FakePixabay()
    client = Pixabay("clave", fetch)
    result = client.search("  volcán  ")
    assert result["total"] == 3 and result["hits"][0]["user"] == "autora"
    query = dict(urllib.parse.parse_qsl(urllib.parse.urlparse(fetch.calls[0]).query))
    assert query["safesearch"] == "true" and query["lang"] == "es" and query["q"] == "volcán"
    assert query["image_type"] == "illustration"
    client.search("volcán")
    assert len(fetch.calls) == 1  # same search within 24 h: from the cache

    try:
        Pixabay("mala", fetch).search("volcán")
        raise AssertionError("expected PixabayError")
    except PixabayError as e:
        assert "clave" in str(e)
    try:
        Pixabay("", fetch).search("volcán")
        raise AssertionError("expected PixabayError")
    except PixabayError as e:
        assert "pixabay-clave.cmd" in str(e)


def test_key_stays_in_the_data_folder(tmp_path, monkeypatch):
    monkeypatch.delenv("PIXABAY_KEY", raising=False)
    assert load_key(tmp_path) == ""
    save_key(tmp_path, " abc123 ")
    assert load_key(tmp_path) == "abc123"
    monkeypatch.setenv("PIXABAY_KEY", "desde-entorno")
    assert load_key(tmp_path) == "desde-entorno"


def test_saving_downloads_into_the_bank_once(tmp_path):
    store = Store(tmp_path / "banco.sqlite")
    client = Pixabay("clave", FakePixabay())
    client.search("volcán")
    result = save(client, store, tmp_path, [100, 101], ["volcanes"])
    assert len(result["saved"]) == 2
    row = store.get(result["saved"][0])
    assert row["state"] == "sirve" and row["topics"] == "volcanes"
    assert row["source"] == "pixabay:100" and row["author"] == "autora"
    assert Path(row["path"]).parent == tmp_path / "pixabay"
    assert (tmp_path / "miniaturas" / f"{row['sha1']}.jpg").is_file()
    # Saving again does not download nor duplicate.
    assert save(client, store, tmp_path, [100], ["volcanes"])["already"] == 1
    # A Pixabay picture identical to one already in the bank keeps the bank's row as it was.
    Image.open(io.BytesIO(png((30, 60, 222)))).save(tmp_path / "del-cliente.png")
    from scanner import add_image
    add_image(store, tmp_path / "miniaturas", tmp_path / "del-cliente.png")
    assert save(client, store, tmp_path, [102], [])["already"] == 1
    assert not (tmp_path / "pixabay" / "pixabay-102.png").exists()


def test_few_good_local_matches_look_on_pixabay(tmp_path, monkeypatch):
    monkeypatch.delenv("PIXABAY_KEY", raising=False)
    store, data = scanned(tmp_path)
    analyse(store, FakeEngine(), data / "miniaturas", TOPICS)
    save_key(data, "clave")
    fetch = FakePixabay()
    handler = make_handler(store, data / "miniaturas", Lazy(FakeEngine()), data, Pixabay("", fetch))
    server = ThreadingHTTPServer(("127.0.0.1", 0), handler)
    threading.Thread(target=server.serve_forever, daemon=True).start()
    base = f"http://127.0.0.1:{server.server_address[1]}"
    try:
        # Only 2 of the 3 local images are good for "planetas": fewer than 6, so look outside.
        local = json.load(urllib.request.urlopen(f"{base}/api/images?q=" + urllib.parse.quote("planetas")))
        assert local["search"] == {"good": 2, "external": True}
        assert [i["good"] for i in local["items"]] == [True, True, False]

        outside = json.load(urllib.request.urlopen(f"{base}/api/pixabay?q=" + urllib.parse.quote("volcán")))
        assert [h["saved"] for h in outside["hits"]] == [False, False, False]

        body = json.dumps({"ids": [100], "topics": ["volcanes"]}).encode()
        request = urllib.request.Request(f"{base}/api/pixabay/guardar", body, {"Content-Type": "application/json"})
        saved = json.load(urllib.request.urlopen(request))
        assert len(saved["saved"]) == 1 and saved["counts"]["sirve"] == 1

        again = json.load(urllib.request.urlopen(f"{base}/api/pixabay?q=" + urllib.parse.quote("volcán")))
        assert [h["saved"] for h in again["hits"]] == [True, False, False]

        # Marking still works after the AI stored its embeddings (bytes are never sent as JSON).
        sha1 = local["items"][0]["sha1"]
        body = json.dumps({"sha1s": [sha1], "state": "descartada"}).encode()
        marked = json.load(urllib.request.urlopen(urllib.request.Request(f"{base}/api/mark", body, {"Content-Type": "application/json"})))
        assert marked["items"][0]["state"] == "descartada"
    finally:
        server.shutdown()
