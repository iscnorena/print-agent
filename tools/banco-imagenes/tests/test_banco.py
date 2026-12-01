import json
import sys
from pathlib import Path

from PIL import Image

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from banco import main  # noqa: E402
from scanner import classify, is_screenshot  # noqa: E402
from store import Store  # noqa: E402


def make_folder(root: Path) -> Path:
    files = root / "archivos"
    (files / "2024" / "tareas").mkdir(parents=True)
    Image.new("RGB", (1200, 900), (200, 30, 30)).save(files / "2024" / "planetas.jpg")
    Image.new("RGB", (1200, 900), (200, 30, 30)).save(files / "2024" / "tareas" / "planetas (1).jpg")  # same bytes
    Image.new("RGB", (800, 1000), (30, 30, 200)).save(files / "2024" / "tareas" / "cuerpo.png")
    Image.new("RGB", (200, 150), (0, 200, 0)).save(files / "icono.png")  # too small
    Image.new("RGB", (1080, 2340), (240, 240, 240)).save(files / "Screenshot_chat.jpg")  # phone screenshot
    (files / "acta.pdf").write_bytes(b"%PDF-1.4 secret")
    (files / "tarea.docx").write_bytes(b"PK secret")
    (files / "roto.jpg").write_bytes(b"not an image")
    return files


def test_classifies_small_images_and_phone_screenshots():
    assert classify(200, 900, ".jpg") == "chica"
    assert classify(1080, 2340, ".jpg") == "captura"
    assert classify(1000, 2100, ".png") == "captura"
    assert classify(1200, 1600, ".jpg") == "pendiente"
    assert not is_screenshot(1600, 1200, ".png")


def test_scan_indexes_images_once_and_only_counts_other_files(tmp_path, capsys):
    files = make_folder(tmp_path)
    data = tmp_path / "datos"

    assert main(["--datos", str(data), "escanear", str(files)]) == 0

    store = Store(data / "banco.sqlite")
    counts = store.counts()
    assert counts == {"pendiente": 2, "sirve": 0, "descartada": 0, "chica": 1, "captura": 1}
    items, total = store.page("pendiente", None, 0, 50)
    assert total == 2
    planets = next(i for i in items if i["name"].startswith("planetas"))
    assert planets["copies"] == 2
    assert store.skipped() == {".pdf": 1, ".docx": 1}
    assert len(list((data / "miniaturas").glob("*.jpg"))) == 4
    assert "1 no se pudieron abrir" in capsys.readouterr().out

    # Scanning again adds nothing new.
    store.close()
    main(["--datos", str(data), "escanear", str(files)])
    assert Store(data / "banco.sqlite").counts()["pendiente"] == 2


def test_marks_topics_and_exports_only_kept_images(tmp_path):
    files = make_folder(tmp_path)
    data = tmp_path / "datos"
    main(["--datos", str(data), "escanear", str(files)])
    store = Store(data / "banco.sqlite")
    items, _ = store.page("pendiente", None, 0, 50)
    planets = next(i for i in items if i["name"].startswith("planetas"))
    body = next(i for i in items if i["name"] == "cuerpo.png")

    store.mark([planets["sha1"]], state="sirve", topics=["Sistema Solar", " planetas ", "sistema solar"])
    store.mark([body["sha1"]], state="descartada")
    assert store.get(planets["sha1"])["topics"] == "sistema solar,planetas"
    assert store.page(None, "Planetas", 0, 50)[1] == 1
    store.close()

    out = tmp_path / "listo"
    assert main(["--datos", str(data), "exportar", str(out)]) == 0
    manifest = json.loads((out / "banco.json").read_text(encoding="utf-8"))
    assert [m["topics"] for m in manifest] == [["sistema solar", "planetas"]]
    assert (out / manifest[0]["file"]).is_file()
    assert sorted(p.name for p in out.rglob("*") if p.is_file()) == sorted(["banco.json", Path(manifest[0]["file"]).name])
