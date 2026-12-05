"""What the operating system knows about the printer: on, off, out of paper, jammed…

Sent with every heartbeat so the backend can warn the shop. Windows reads it from
Win32_Printer; Linux from CUPS. When it cannot be read the state is "unknown" and the
backend only uses the heartbeat itself.
"""
from __future__ import annotations

import json
import logging
import subprocess

from printing import is_windows

log = logging.getLogger("agent.status")

# Win32_Printer.DetectedErrorState values worth a warning.
ERROR_STATES = {
    4: ("no_paper", "sin papel"),
    6: ("no_ink", "sin tinta"),
    7: ("door_open", "tapa abierta"),
    8: ("jammed", "papel atorado"),
    9: ("offline", "apagada o desconectada"),
    10: ("error", "pide servicio"),
    11: ("error", "bandeja de salida llena"),
}
PRINTER_STATUS_OFFLINE = 7
CREATE_NO_WINDOW = 0x08000000  # no console window flashing under pythonw


def from_windows(info: dict | None) -> dict:
    """{"state", "detail"} from a Win32_Printer record (None when the printer is not installed)."""
    if not info:
        return {"state": "missing", "detail": "Windows no encuentra la impresora configurada"}
    error = ERROR_STATES.get(info.get("DetectedErrorState") or 0)
    if error:
        return {"state": error[0], "detail": error[1]}
    if info.get("WorkOffline") or info.get("PrinterStatus") == PRINTER_STATUS_OFFLINE:
        return {"state": "offline", "detail": "apagada o desconectada"}
    return {"state": "ok", "detail": None}


def from_cups(lpstat_output: str) -> dict:
    text = lpstat_output.lower()
    if "disabled" in text or "not accepting" in text:
        return {"state": "offline", "detail": lpstat_output.strip()[:120]}
    return {"state": "ok", "detail": None}


def printer_status(printer: str, run=subprocess.run) -> dict:
    try:
        if is_windows():
            name = printer.replace("\\", "\\\\").replace("'", "\\'")
            command = (f"Get-CimInstance Win32_Printer -Filter \"Name='{name}'\" | "
                       "Select-Object WorkOffline, PrinterStatus, DetectedErrorState | ConvertTo-Json -Compress")
            out = run(["powershell", "-NoProfile", "-Command", command], capture_output=True, text=True,
                      timeout=20, creationflags=CREATE_NO_WINDOW)
            return from_windows(json.loads(out.stdout) if out.stdout.strip() else None)
        out = run(["lpstat", "-p", printer], capture_output=True, text=True, timeout=20)
        if out.returncode != 0:
            return {"state": "missing", "detail": "CUPS no encuentra la impresora configurada"}
        return from_cups(out.stdout)
    except (OSError, subprocess.SubprocessError, ValueError) as e:
        log.warning("could not read the printer status: %s", e)
        return {"state": "unknown", "detail": None}
