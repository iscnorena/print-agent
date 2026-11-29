import shutil
import sys
from pathlib import Path

import yaml

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from api_client import ApiError, AuthError  # noqa: E402
from printing import find_sumatra  # noqa: E402
from setup_wizard import (  # noqa: E402
    Io, normalize_server, run_check, run_setup, set_env_value, set_yaml_value,
)
from single_instance import SingleInstance  # noqa: E402

AGENT_DIR = Path(__file__).resolve().parents[1]


class Script:
    """Answers prompts in order and records everything said."""

    def __init__(self, answers, secrets=()):
        self.answers = list(answers)
        self.secrets = list(secrets)
        self.said = []

    def io(self):
        return Io(ask=self._ask, ask_secret=self._secret, say=self.said.append)

    def _ask(self, prompt):
        self.said.append(prompt)
        return self.answers.pop(0)

    def _secret(self, prompt):
        self.said.append(prompt)
        return self.secrets.pop(0)

    def text(self):
        return "\n".join(self.said)


class FakeClient:
    tokens_seen = []
    reject = set()
    offline = False

    def __init__(self, base_url, token):
        self.base_url = base_url
        self.token = token
        FakeClient.tokens_seen.append((base_url, token))

    def heartbeat(self):
        if FakeClient.offline:
            raise ApiError("connection refused")
        if self.token in FakeClient.reject:
            raise AuthError("401")


def fresh_dir(tmp_path):
    shutil.copy(AGENT_DIR / "config.example.yaml", tmp_path / "config.example.yaml")
    FakeClient.tokens_seen = []
    FakeClient.reject = set()
    FakeClient.offline = False
    return tmp_path


def setup(tmp_path, script, printers=("Microsoft Print to PDF", "Brother DCP-T720DW"), windows=False, env=None):
    return run_setup(tmp_path, io=script.io(), printers_fn=lambda: list(printers),
                     client_factory=FakeClient, env=env or {}, windows=windows)


def test_first_setup_writes_config_and_token(tmp_path):
    fresh_dir(tmp_path)
    script = Script(answers=["", "2", ""], secrets=["tok-123"])

    assert setup(tmp_path, script) == 0

    cfg = yaml.safe_load((tmp_path / "config.yaml").read_text(encoding="utf-8"))
    assert cfg["printer_name"] == "Brother DCP-T720DW"
    assert cfg["api_base_url"] == "https://impresiones.allsytems.tech"
    assert cfg["paper"] == "letter"
    assert (tmp_path / ".env").read_text(encoding="utf-8") == "AGENT_TOKEN=tok-123\n"
    assert FakeClient.tokens_seen == [("https://impresiones.allsytems.tech", "tok-123")]
    # Comments from the example survive, so the file still explains itself.
    assert "# Exact name from" in (tmp_path / "config.yaml").read_text(encoding="utf-8")


def test_rerun_keeps_previous_answers_on_enter(tmp_path):
    fresh_dir(tmp_path)
    setup(tmp_path, Script(answers=["papeleria.example.com/", "2", "oficio"], secrets=["tok-1"]))
    (tmp_path / ".env").write_text("OTHER=1\nAGENT_TOKEN=tok-1\n", encoding="utf-8")

    script = Script(answers=["", "", ""], secrets=[""])
    assert setup(tmp_path, script) == 0

    cfg = yaml.safe_load((tmp_path / "config.yaml").read_text(encoding="utf-8"))
    assert cfg["api_base_url"] == "https://papeleria.example.com"
    assert cfg["printer_name"] == "Brother DCP-T720DW"
    assert cfg["paper"] == "legal"
    assert (tmp_path / ".env").read_text(encoding="utf-8") == "OTHER=1\nAGENT_TOKEN=tok-1\n"
    assert "Enter deja el que ya está" in script.text()


def test_rejected_token_asks_again(tmp_path):
    fresh_dir(tmp_path)
    FakeClient.reject = {"malo"}
    script = Script(answers=["", "", "", "1", "a4"], secrets=["malo", "bueno"])

    assert setup(tmp_path, script) == 0

    assert "rechazó el token" in script.text()
    assert (tmp_path / ".env").read_text(encoding="utf-8") == "AGENT_TOKEN=bueno\n"
    assert yaml.safe_load((tmp_path / "config.yaml").read_text(encoding="utf-8"))["paper"] == "a4"


def test_gives_up_without_writing_when_the_server_is_unreachable(tmp_path):
    fresh_dir(tmp_path)
    FakeClient.offline = True
    script = Script(answers=["", "n"], secrets=["tok"])

    assert setup(tmp_path, script) == 1

    assert "No se pudo conectar" in script.text()
    assert not (tmp_path / "config.yaml").exists()
    assert not (tmp_path / ".env").exists()


def test_invalid_printer_number_and_paper_are_asked_again(tmp_path):
    fresh_dir(tmp_path)
    script = Script(answers=["", "9", "x", "1", "tabloide", "carta"], secrets=["tok"])

    assert setup(tmp_path, script) == 0

    assert "Escribe un número del 1 al 2." in script.text()
    assert "Escribe carta, oficio o a4." in script.text()
    assert yaml.safe_load((tmp_path / "config.yaml").read_text(encoding="utf-8"))["printer_name"] == "Microsoft Print to PDF"


def test_stops_when_windows_has_no_printers(tmp_path):
    fresh_dir(tmp_path)
    script = Script(answers=[""], secrets=["tok"])

    assert setup(tmp_path, script, printers=()) == 1
    assert "No hay impresoras instaladas" in script.text()


def test_on_windows_saves_the_sumatra_it_finds(tmp_path):
    fresh_dir(tmp_path)
    local = tmp_path / "Local"
    (local / "SumatraPDF").mkdir(parents=True)
    (local / "SumatraPDF" / "SumatraPDF.exe").write_bytes(b"")
    script = Script(answers=["", "", ""], secrets=["tok"])

    assert setup(tmp_path, script, windows=True, env={"LOCALAPPDATA": str(local)}) == 0

    cfg = yaml.safe_load((tmp_path / "config.yaml").read_text(encoding="utf-8"))
    assert cfg["sumatra_path"] == str(local / "SumatraPDF" / "SumatraPDF.exe")


def test_find_sumatra_prefers_the_configured_path_then_the_usual_places(tmp_path):
    configured = tmp_path / "mine.exe"
    program_files = tmp_path / "PF"
    (program_files / "SumatraPDF").mkdir(parents=True)
    (program_files / "SumatraPDF" / "SumatraPDF.exe").write_bytes(b"")

    assert find_sumatra(str(configured), {"ProgramFiles": str(program_files)}, tmp_path) == \
        str(program_files / "SumatraPDF" / "SumatraPDF.exe")
    configured.write_bytes(b"")
    assert find_sumatra(str(configured), {"ProgramFiles": str(program_files)}, tmp_path) == str(configured)
    assert find_sumatra(None, {}, tmp_path / "nothing") is None


def test_yaml_and_env_helpers_replace_only_their_line():
    text = '# comment\nprinter_name: "Old"\npaper: "letter"\n'
    assert set_yaml_value(text, "printer_name", 'Brother "X" C:\\a') == \
        '# comment\nprinter_name: "Brother \\"X\\" C:\\\\a"\npaper: "letter"\n'
    assert yaml.safe_load(set_yaml_value(text, "printer_name", 'Brother "X" C:\\a'))["printer_name"] == 'Brother "X" C:\\a'
    assert set_yaml_value(text, "lock_file", "agent.lock").endswith('lock_file: "agent.lock"\n')
    assert set_env_value("", "AGENT_TOKEN", "t") == "AGENT_TOKEN=t\n"
    assert set_env_value("A=1\nAGENT_TOKEN=old\n", "AGENT_TOKEN", "new") == "A=1\nAGENT_TOKEN=new\n"
    assert normalize_server(" impresiones.allsytems.tech/ ") == "https://impresiones.allsytems.tech"
    assert normalize_server("http://localhost:8001") == "http://localhost:8001"


def test_check_reports_each_problem(tmp_path):
    FakeClient.reject = {"malo"}
    FakeClient.offline = False
    script = Script(answers=[])
    cfg = {"printer_name": "Brother", "api_base_url": "https://x", "agent_token": "malo",
           "sumatra_path": str(tmp_path / "missing.exe")}

    code = run_check(tmp_path, cfg, io=script.io(), printers_fn=lambda: ["Otra"],
                     client_factory=FakeClient, windows=True)

    assert code == 1
    text = script.text()
    assert "FALLA  Impresora «Brother» no está instalada" in text
    assert "FALLA  No se encontró SumatraPDF" in text
    assert "rechazó el token" in text
    assert "no está corriendo" in text


def test_check_passes_and_sees_a_running_agent(tmp_path):
    FakeClient.reject = set()
    FakeClient.offline = False
    running = SingleInstance(tmp_path / "agent.lock")
    assert running.acquire()
    script = Script(answers=[])
    cfg = {"printer_name": "Brother", "api_base_url": "https://x", "agent_token": "ok"}

    try:
        code = run_check(tmp_path, cfg, io=script.io(), printers_fn=lambda: ["Brother"],
                         client_factory=FakeClient, windows=False)
    finally:
        running.release()

    assert code == 0
    assert "FALLA" not in script.text()
    assert "El agente está corriendo" in script.text()


def test_single_instance_allows_only_one_holder(tmp_path):
    first = SingleInstance(tmp_path / "agent.lock")
    second = SingleInstance(tmp_path / "agent.lock")

    assert first.acquire()
    assert not second.acquire()
    first.release()
    assert second.acquire()
    second.release()
