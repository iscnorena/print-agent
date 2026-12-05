import subprocess
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import printer_status as ps  # noqa: E402


def test_reads_windows_states():
    assert ps.from_windows({"WorkOffline": True, "PrinterStatus": 3, "DetectedErrorState": 0})["state"] == "offline"
    assert ps.from_windows({"WorkOffline": False, "PrinterStatus": 3, "DetectedErrorState": 4}) == {"state": "no_paper", "detail": "sin papel"}
    assert ps.from_windows({"WorkOffline": False, "PrinterStatus": 3, "DetectedErrorState": 8})["state"] == "jammed"
    assert ps.from_windows({"WorkOffline": False, "PrinterStatus": 4, "DetectedErrorState": 2}) == {"state": "ok", "detail": None}
    assert ps.from_windows(None)["state"] == "missing"


def test_reads_cups_states():
    assert ps.from_cups("printer epson disabled since Thu")["state"] == "offline"
    assert ps.from_cups("printer epson is idle.  enabled since Thu")["state"] == "ok"


def test_never_breaks_the_heartbeat(monkeypatch):
    def broken(*args, **kwargs):
        raise subprocess.TimeoutExpired("powershell", 20)

    monkeypatch.setattr(ps, "is_windows", lambda: True)
    assert ps.printer_status("Epson", run=broken) == {"state": "unknown", "detail": None}


def test_asks_windows_for_the_configured_printer(monkeypatch):
    seen = {}

    def run(cmd, **kwargs):
        seen["cmd"] = cmd
        return subprocess.CompletedProcess(cmd, 0, stdout='{"WorkOffline":false,"PrinterStatus":3,"DetectedErrorState":0}', stderr="")

    monkeypatch.setattr(ps, "is_windows", lambda: True)
    assert ps.printer_status("Epson L3250", run=run)["state"] == "ok"
    assert "Name='Epson L3250'" in seen["cmd"][-1]
