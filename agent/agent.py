"""Local print agent — Phase 1.

Usage:
    python agent.py --list-printers
    python agent.py --test-print archivo.pdf [--copies 2] [--color] [--duplex long] [--pages 1-3]
    python agent.py --run          # poll the backend and print queued jobs
    python agent.py --setup        # interactive setup on a new computer (writes config.yaml and .env)
    python agent.py --check        # check printer, SumatraPDF, server and token
    python agent.py --update       # install the newest version from the server (exit 10: already up to date)
"""
from __future__ import annotations

import argparse
import logging
import os
import sys
from logging.handlers import RotatingFileHandler
from pathlib import Path

import yaml
from dotenv import load_dotenv

from api_client import ApiClient
from printing import PrintError, PrintOptions, find_sumatra, is_windows, list_printers, print_pdf
from setup_wizard import run_check, run_setup
from single_instance import SingleInstance
from state import JobState
from worker import Worker

BASE_DIR = Path(__file__).resolve().parent
DEFAULT_CONFIG = BASE_DIR / "config.yaml"


def load_config(path: Path) -> dict:
    if not path.is_file():
        sys.exit(f"No existe {path}. Configura el agente con: python agent.py --setup")
    with path.open(encoding="utf-8") as f:
        cfg = yaml.safe_load(f) or {}
    if not cfg.get("printer_name"):
        sys.exit("Falta printer_name en config.yaml. Configura el agente con: python agent.py --setup")
    # The token is a secret: AGENT_TOKEN (environment or agent/.env) wins over config.yaml.
    cfg["agent_token"] = os.environ.get("AGENT_TOKEN") or cfg.get("agent_token") or ""
    if is_windows():
        cfg["sumatra_path"] = find_sumatra(cfg.get("sumatra_path"), dict(os.environ), BASE_DIR) or cfg.get("sumatra_path")
    return cfg


def setup_logging(log_dir: Path) -> None:
    log_dir.mkdir(parents=True, exist_ok=True)
    fmt = logging.Formatter("%(asctime)s %(levelname)s %(name)s: %(message)s")
    file_handler = RotatingFileHandler(log_dir / "agent.log", maxBytes=1_000_000, backupCount=5, encoding="utf-8")
    file_handler.setFormatter(fmt)
    root = logging.getLogger()
    root.setLevel(logging.INFO)
    root.addHandler(file_handler)
    if sys.stderr is not None:  # pythonw (started hidden at logon) has no console
        console = logging.StreamHandler()
        console.setFormatter(fmt)
        root.addHandler(console)


def main() -> int:
    parser = argparse.ArgumentParser(description="Local print agent")
    parser.add_argument("--config", type=Path, default=DEFAULT_CONFIG)
    parser.add_argument("--list-printers", action="store_true", help="list printers installed on this system")
    parser.add_argument("--test-print", type=Path, metavar="PDF", help="print a local PDF")
    parser.add_argument("--run", action="store_true", help="poll the backend and print queued jobs")
    parser.add_argument("--setup", action="store_true", help="interactive setup: server, token, printer, paper")
    parser.add_argument("--check", action="store_true", help="check printer, SumatraPDF, server and token")
    parser.add_argument("--update", action="store_true", help="install the newest version from the server")
    parser.add_argument("--copies", type=int, default=1)
    parser.add_argument("--color", action="store_true", help="print in color (default: black & white)")
    parser.add_argument("--duplex", choices=["simplex", "long", "short"], default="simplex")
    parser.add_argument("--pages", help='page range, e.g. "1-3,5"')
    parser.add_argument("--paper", choices=["letter", "legal", "a4", "oficio"], help="paper size (default from config)")
    args = parser.parse_args()

    if args.list_printers:
        try:
            for name in list_printers():
                print(name)
        except PrintError as e:
            print(f"Error: {e}", file=sys.stderr)
            return 1
        return 0

    if args.setup:
        return run_setup(BASE_DIR)

    load_dotenv(BASE_DIR / ".env")
    cfg = load_config(args.config)

    if args.check:
        return run_check(BASE_DIR, cfg)

    if args.update:
        return run_update(cfg)

    setup_logging(BASE_DIR / cfg.get("log_dir", "logs"))

    if args.test_print:
        opts = PrintOptions(copies=args.copies, color=args.color, duplex=args.duplex, page_range=args.pages,
                            paper=args.paper or cfg.get("paper", "letter"))
        try:
            print_pdf(args.test_print, cfg["printer_name"], opts, cfg.get("sumatra_path"))
        except PrintError as e:
            logging.getLogger("agent").error("print failed: %s", e)
            return 1
        print("Enviado a la impresora.")
        return 0

    if args.run:
        if not cfg.get("api_base_url") or not cfg["agent_token"]:
            sys.exit("Faltan api_base_url o AGENT_TOKEN. Configura el agente con: python agent.py --setup")
        lock = SingleInstance(BASE_DIR / cfg.get("lock_file", "agent.lock"))
        if not lock.acquire():
            logging.getLogger("agent").error("another agent is already running in %s; exiting", BASE_DIR)
            return 1
        worker = Worker(
            client=ApiClient(cfg["api_base_url"], cfg["agent_token"]),
            state=JobState(BASE_DIR / cfg.get("state_file", "state.json")),
            printer_name=cfg["printer_name"],
            download_dir=BASE_DIR / cfg.get("download_dir", "downloads"),
            sumatra_path=cfg.get("sumatra_path"),
            paper=cfg.get("paper", "letter"),
            poll_interval=float(cfg.get("poll_interval_seconds", 5)),
            heartbeat_interval=float(cfg.get("heartbeat_interval_seconds", 60)),
        )
        try:
            worker.run_forever()
        except KeyboardInterrupt:
            logging.getLogger("agent").info("agent stopped")
        finally:
            lock.release()
        return 0

    parser.print_help()
    return 0


UP_TO_DATE = 10


def run_update(cfg: dict) -> int:
    """0: updated (restart the agent), 10: already the newest, 1: could not update."""
    from api_client import ApiError, AuthError
    from updater import UpdateError, update

    if not cfg.get("api_base_url") or not cfg["agent_token"]:
        print("Faltan el servidor o el token. Corre instalar.cmd primero.")
        return 1
    try:
        version = update(ApiClient(cfg["api_base_url"], cfg["agent_token"], timeout=120), BASE_DIR)
    except AuthError:
        print("El servidor no aceptó el token de esta impresora. Revisa la configuración con instalar.cmd.")
        return 1
    except (ApiError, UpdateError, OSError) as e:
        print(f"No se pudo actualizar: {e}")
        return 1
    if version is None:
        print("Ya tienes la versión más nueva del agente.")
        return UP_TO_DATE
    print(f"Agente actualizado (versión {version}).")
    return 0


if __name__ == "__main__":
    sys.exit(main())
