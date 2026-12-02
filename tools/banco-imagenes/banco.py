"""Banco de imágenes de la papelería: find reusable images among years of customer files.

    py banco.py escanear "E:\\Papeleria"     index the images (other files are only counted)
    py banco.py ia                           local AI: personal or generic, topic suggestions, search
    py banco.py galeria                      review them in the browser (127.0.0.1 only); a search
                                             with few good local matches also looks on Pixabay
    py banco.py pixabay-clave                save the Pixabay API key on this computer
    py banco.py resumen                      counts per state and topic
    py banco.py exportar "C:\\banco-listo"   copy the approved images by topic, with banco.json

The index and thumbnails live in %USERPROFILE%\\BancoImagenes (or --datos); the
original files are never moved or changed.
"""
from __future__ import annotations

import argparse
import json
import shutil
import sys
import webbrowser
from pathlib import Path

from scanner import HEIC, scan
from store import Store

DEFAULT_DATA = Path.home() / "BancoImagenes"


def cmd_scan(args, store: Store, data: Path) -> int:
    folder = Path(args.carpeta)
    if not folder.is_dir():
        print(f"No existe la carpeta {folder}")
        return 1
    print(f"Revisando {folder} (solo se abren imágenes; PDF, Word y demás solo se cuentan)...")
    if not HEIC:
        print("Aviso: sin pillow-heif, las fotos HEIC de iPhone se cuentan pero no se abren.")

    def progress(files: int, images: int) -> None:
        print(f"\r  {files:,} archivos vistos, {images:,} imágenes", end="", flush=True)

    stats = scan(folder, store, data / "miniaturas", progress)
    print(f"\rListo: {stats['images']:,} imágenes, {stats['new']:,} nuevas, {stats['repeated']:,} repetidas, "
          f"{stats['unreadable']:,} no se pudieron abrir, {stats['skipped']:,} archivos que no son imagen.")
    return cmd_summary(args, store, data)


def cmd_summary(args, store: Store, data: Path) -> int:
    labels = {"pendiente": "Por revisar", "sirve": "Sirven", "descartada": "No sirven",
              "chica": "Muy chicas (se apartan solas)", "captura": "Capturas de pantalla (se apartan solas)"}
    print("\nImágenes:")
    for state, count in store.counts().items():
        print(f"  {labels[state]:<42} {count:>8,}")
    topics = store.topics()
    if topics:
        print("\nTemas:")
        for topic, count in topics[:30]:
            print(f"  {topic:<42} {count:>8,}")
    skipped = store.skipped()
    if skipped:
        print("\nNo se abrieron (no son imagen):")
        for extension, count in list(skipped.items())[:12]:
            print(f"  {extension:<42} {count:>8,}")
    return 0


def cmd_ai(args, store: Store, data: Path) -> int:
    try:
        from ai import ClipEngine, analyse
    except ImportError:
        print("Falta instalar la IA local: corre instalar.cmd.")
        return 1
    from gallery import SCHOOL_TOPICS

    print("Cargando la IA local (la primera vez descarga el modelo, ~1.5 GB)...")
    engine = ClipEngine(data / "modelo")
    if args.solo_descargar:
        print("Modelo listo.")
        return 0
    pending = store.pending_ai()
    print(f"Analizando {pending:,} imágenes en esta computadora (nada se envía a internet)...")
    done = analyse(store, engine, data / "miniaturas", SCHOOL_TOPICS,
                   progress=lambda n: print(f"\r  {n:,} de {pending:,}", end="", flush=True))
    counts = store.ai_counts()
    print(f"\rListo: {done:,} analizadas. Parecen personales: {counts.get('personal', 0):,}; "
          f"parecen genéricas: {counts.get('generica', 0):,}.")
    return 0


def cmd_gallery(args, store: Store, data: Path) -> int:
    from gallery import serve

    server = serve(store, data / "miniaturas", args.puerto, data / "modelo", data)
    url = f"http://127.0.0.1:{args.puerto}/"
    print(f"Galería en {url} (solo en esta computadora). Cierra esta ventana o Ctrl+C para terminar.")
    if not args.sin_navegador:
        webbrowser.open(url)
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass
    return 0


def cmd_pixabay_key(args, store: Store, data: Path) -> int:
    from getpass import getpass

    from pixabay import Pixabay, PixabayError, save_key

    key = (args.clave or getpass("Pega tu clave de la API de Pixabay (no se ve al pegar) y Enter: ")).strip()
    if not key:
        print("No se guardó nada.")
        return 1
    try:
        Pixabay(key).search("planetas", per_page=3)
    except PixabayError as e:
        print(e)
        return 1
    save_key(data, key)
    print(f"Clave guardada en {data / 'pixabay.key'} (solo en esta computadora). Ya puedes buscar en la galería.")
    return 0


def cmd_export(args, store: Store, data: Path) -> int:
    target = Path(args.destino)
    target.mkdir(parents=True, exist_ok=True)
    manifest, missing = [], 0
    for row in store.kept():
        source = Path(row["path"])
        if not source.is_file():
            missing += 1
            continue
        topics = [t for t in row["topics"].split(",") if t]
        folder = target / (topics[0] if topics else "sin tema")
        folder.mkdir(parents=True, exist_ok=True)
        name = f"{row['sha1'][:10]}{source.suffix.lower()}"
        shutil.copy2(source, folder / name)
        entry = {"file": f"{folder.name}/{name}", "topics": topics, "width": row["width"], "height": row["height"]}
        if row["source"]:
            entry.update(source=row["source"], source_url=row["source_url"], author=row["author"])
        manifest.append(entry)
    (target / "banco.json").write_text(json.dumps(manifest, ensure_ascii=False, indent=1), encoding="utf-8")
    print(f"Se copiaron {len(manifest):,} imágenes aprobadas a {target}" + (f" ({missing} ya no estaban en su lugar)." if missing else "."))
    return 0


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Banco de imágenes de la papelería")
    parser.add_argument("--datos", type=Path, default=DEFAULT_DATA, help="carpeta del índice y las miniaturas")
    sub = parser.add_subparsers(dest="comando", required=True)
    scan_p = sub.add_parser("escanear", help="buscar imágenes en una carpeta")
    scan_p.add_argument("carpeta")
    gallery_p = sub.add_parser("galeria", help="revisar en el navegador")
    gallery_p.add_argument("--puerto", type=int, default=8765)
    gallery_p.add_argument("--sin-navegador", action="store_true")
    sub.add_parser("resumen", help="cuántas hay por estado y tema")
    ai_p = sub.add_parser("ia", help="IA local: personales o genéricas, temas sugeridos y búsqueda")
    ai_p.add_argument("--solo-descargar", action="store_true", help="solo descargar el modelo")
    key_p = sub.add_parser("pixabay-clave", help="guardar la clave de la API de Pixabay")
    key_p.add_argument("clave", nargs="?")
    export_p = sub.add_parser("exportar", help="copiar las aprobadas por tema")
    export_p.add_argument("destino")
    args = parser.parse_args(argv)

    data: Path = args.datos
    store = Store(data / "banco.sqlite")
    try:
        return {"escanear": cmd_scan, "ia": cmd_ai, "galeria": cmd_gallery, "resumen": cmd_summary,
                "pixabay-clave": cmd_pixabay_key, "exportar": cmd_export}[args.comando](args, store, data)
    finally:
        store.close()


if __name__ == "__main__":
    sys.exit(main())
