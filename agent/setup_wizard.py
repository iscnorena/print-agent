"""Interactive setup (--setup) and health check (--check).

Lets a shop install the agent on a new computer without editing files by hand.
Prompts are in Spanish because the shop staff answer them.
"""
from __future__ import annotations

import getpass
import json
import os
import re
from dataclasses import dataclass, field
from pathlib import Path
from typing import Callable

import yaml
from dotenv import dotenv_values

from api_client import ApiClient, ApiError, AuthError
from printing import PrintError, find_sumatra, is_windows, list_printers
from single_instance import SingleInstance

DEFAULT_SERVER = "https://impresiones.allsytems.tech"
PAPER_CHOICES = {"carta": "letter", "oficio": "legal", "a4": "a4"}


@dataclass
class Io:
    ask: Callable[[str], str] = input
    ask_secret: Callable[[str], str] = getpass.getpass
    say: Callable[[str], None] = field(default=print)


def set_yaml_value(text: str, key: str, value: str) -> str:
    """Replace a top-level `key: value` line, keeping every comment in the file."""
    line = f"{key}: {json.dumps(value, ensure_ascii=False)}"
    pattern = re.compile(rf"^{re.escape(key)}:.*$", re.MULTILINE)
    if pattern.search(text):
        return pattern.sub(lambda _: line, text, count=1)
    return text.rstrip("\n") + "\n" + line + "\n"


def set_env_value(text: str, key: str, value: str) -> str:
    line = f"{key}={value}"
    pattern = re.compile(rf"^{re.escape(key)}=.*$", re.MULTILINE)
    if pattern.search(text):
        return pattern.sub(lambda _: line, text, count=1)
    return (text.rstrip("\n") + "\n" if text.strip() else "") + line + "\n"


def normalize_server(url: str) -> str:
    url = url.strip().rstrip("/")
    if url and not url.startswith(("http://", "https://")):
        url = "https://" + url
    return url


def check_connection(server: str, token: str, client_factory: Callable = ApiClient) -> str | None:
    """None when the server accepts the token; otherwise what went wrong, for the shop staff."""
    try:
        client_factory(server, token).heartbeat()
    except AuthError:
        return "El servidor rechazó el token. Revisa que lo copiaste completo y que es de esta impresora."
    except ApiError as e:
        return f"No se pudo conectar con {server}. Revisa el internet y la dirección. ({e})"
    return None


def run_setup(agent_dir: Path, io: Io | None = None, printers_fn: Callable[[], list[str]] = list_printers,
              client_factory: Callable = ApiClient, env: dict[str, str] | None = None,
              windows: bool | None = None) -> int:
    io = io or Io()
    env = os.environ if env is None else env
    windows = is_windows() if windows is None else windows
    config_path = agent_dir / "config.yaml"
    env_path = agent_dir / ".env"

    base_text = (config_path if config_path.is_file() else agent_dir / "config.example.yaml").read_text(encoding="utf-8")
    current = yaml.safe_load(base_text) or {}
    current_token = (dotenv_values(env_path).get("AGENT_TOKEN") or "") if env_path.is_file() else ""

    io.say("Configuración del agente de impresión. Con Enter se queda lo que está entre corchetes.")
    io.say("")

    default_server = normalize_server(current.get("api_base_url") or DEFAULT_SERVER)
    while True:
        server = normalize_server(io.ask(f"Dirección del servidor [{default_server}]: ")) or default_server
        prompt = ("Token de la impresora (Enter deja el que ya está): " if current_token
                  else "Token de la impresora (lo da el servidor al registrarla): ")
        token = io.ask_secret(prompt).strip() or current_token
        if not token:
            io.say("Falta el token.")
            continue
        io.say("Probando la conexión...")
        error = check_connection(server, token, client_factory)
        if error is None:
            io.say("Conexión correcta.")
            break
        io.say(error)
        if io.ask("¿Intentar otra vez? [S/n]: ").strip().lower() in ("n", "no"):
            return 1

    try:
        printers = printers_fn()
    except PrintError as e:
        io.say(f"No se pudieron leer las impresoras: {e}")
        return 1
    if not printers:
        io.say("No hay impresoras instaladas. Instala la impresora en Windows y vuelve a correr la configuración.")
        return 1
    io.say("")
    io.say("Impresoras de esta computadora:")
    for number, name in enumerate(printers, start=1):
        io.say(f"  {number}. {name}")
    default_number = printers.index(current["printer_name"]) + 1 if current.get("printer_name") in printers else 1
    while True:
        answer = io.ask(f"Número de la impresora [{default_number}]: ").strip() or str(default_number)
        if answer.isdigit() and 1 <= int(answer) <= len(printers):
            printer = printers[int(answer) - 1]
            break
        io.say(f"Escribe un número del 1 al {len(printers)}.")

    paper_names = {value: name for name, value in PAPER_CHOICES.items()}
    default_paper = paper_names.get(current.get("paper") or "letter", "carta")
    while True:
        answer = io.ask(f"Tamaño de papel: carta, oficio o a4 [{default_paper}]: ").strip().lower() or default_paper
        if answer in PAPER_CHOICES:
            paper = PAPER_CHOICES[answer]
            break
        io.say("Escribe carta, oficio o a4.")

    values = {"printer_name": printer, "paper": paper, "api_base_url": server}
    if windows:
        sumatra = find_sumatra(current.get("sumatra_path"), env, agent_dir)
        while sumatra is None:
            answer = io.ask("No encontré SumatraPDF. Escribe la ruta de SumatraPDF.exe (Enter para salir): ").strip().strip('"')
            if not answer:
                return 1
            if Path(answer).is_file():
                sumatra = answer
            else:
                io.say("Ese archivo no existe.")
        io.say(f"SumatraPDF: {sumatra}")
        values["sumatra_path"] = sumatra

    text = base_text
    for key, value in values.items():
        text = set_yaml_value(text, key, value)
    config_path.write_text(text, encoding="utf-8")
    env_text = env_path.read_text(encoding="utf-8") if env_path.is_file() else ""
    env_path.write_text(set_env_value(env_text, "AGENT_TOKEN", token), encoding="utf-8")

    io.say("")
    io.say(f"Listo. Impresora: {printer}. Servidor: {server}.")
    return 0


def run_check(agent_dir: Path, cfg: dict, io: Io | None = None,
              printers_fn: Callable[[], list[str]] = list_printers, client_factory: Callable = ApiClient,
              windows: bool | None = None) -> int:
    """Print one OK / FALLA line per requirement; 0 when everything needed to print is fine."""
    io = io or Io()
    windows = is_windows() if windows is None else windows
    failures = 0

    def report(ok: bool, message: str) -> None:
        nonlocal failures
        failures += 0 if ok else 1
        io.say(f"{'OK   ' if ok else 'FALLA'}  {message}")

    try:
        printers = printers_fn()
    except PrintError as e:
        printers = []
        io.say(f"No se pudieron leer las impresoras: {e}")
    printer = cfg.get("printer_name")
    report(printer in printers, f"Impresora «{printer}»" + ("" if printer in printers else " no está instalada en Windows"))

    if windows:
        sumatra = cfg.get("sumatra_path")
        found = bool(sumatra) and Path(sumatra).is_file()
        report(found, f"SumatraPDF en {sumatra}" if found else "No se encontró SumatraPDF")

    server = cfg.get("api_base_url") or ""
    if not cfg.get("agent_token"):
        report(False, "Falta el token (AGENT_TOKEN en .env)")
    else:
        error = check_connection(server, cfg["agent_token"], client_factory)
        report(error is None, f"Servidor {server} acepta el token" if error is None else error)

    lock = SingleInstance(agent_dir / cfg.get("lock_file", "agent.lock"))
    if lock.acquire():
        lock.release()
        io.say("Aviso  El agente no está corriendo ahora (arranca solo al entrar a Windows o con iniciar.cmd).")
    else:
        io.say("OK     El agente está corriendo.")

    return 1 if failures else 0
