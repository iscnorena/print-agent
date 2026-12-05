import hashlib
import sys
import zipfile
from pathlib import Path

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

from updater import UpdateError, install_package, update  # noqa: E402
from version import agent_version  # noqa: E402


def make_zip(path: Path, files: dict[str, str]) -> Path:
    with zipfile.ZipFile(path, "w") as archive:
        for name, content in files.items():
            archive.writestr(name, content)
    return path


class FakeClient:
    def __init__(self, zip_path: Path, version: str, sha256: str | None = None):
        self.zip_path = zip_path
        self.version = version
        self.sha256 = sha256 if sha256 is not None else hashlib.sha256(zip_path.read_bytes()).hexdigest()
        self.downloads = 0

    def update_info(self):
        return {"version": self.version, "sha256": self.sha256}

    def download_update(self, dest):
        self.downloads += 1
        Path(dest).write_bytes(self.zip_path.read_bytes())
        return Path(dest)


@pytest.fixture
def agent_dir(tmp_path):
    folder = tmp_path / "agent"
    (folder / "logs").mkdir(parents=True)
    (folder / "agent.py").write_text("old")
    (folder / "config.yaml").write_text("printer_name: Epson")
    (folder / ".env").write_text("AGENT_TOKEN=secret")
    (folder / "logs" / "agent.log").write_text("log")
    (folder / "VERSION").write_text("v1\n")
    return folder


def test_installs_the_new_files_and_keeps_this_computers_settings(tmp_path, agent_dir):
    package = make_zip(tmp_path / "p.zip", {
        "agent.py": "new", "updater.py": "u", "VERSION": "v2\n",
        "config.yaml": "printer_name: OTHER", ".env": "AGENT_TOKEN=other", "logs/agent.log": "x",
    })
    client = FakeClient(package, "v2")

    assert update(client, agent_dir) == "v2"
    assert (agent_dir / "agent.py").read_text() == "new"
    assert (agent_dir / "updater.py").read_text() == "u"
    assert agent_version(agent_dir) == "v2"
    assert (agent_dir / "config.yaml").read_text() == "printer_name: Epson"
    assert (agent_dir / ".env").read_text() == "AGENT_TOKEN=secret"
    assert (agent_dir / "logs" / "agent.log").read_text() == "log"


def test_does_nothing_when_already_up_to_date(tmp_path, agent_dir):
    client = FakeClient(make_zip(tmp_path / "p.zip", {"agent.py": "new"}), "v1")

    assert update(client, agent_dir) is None
    assert client.downloads == 0
    assert (agent_dir / "agent.py").read_text() == "old"


def test_refuses_a_damaged_download(tmp_path, agent_dir):
    client = FakeClient(make_zip(tmp_path / "p.zip", {"agent.py": "new"}), "v2", sha256="0" * 64)

    with pytest.raises(UpdateError):
        update(client, agent_dir)
    assert (agent_dir / "agent.py").read_text() == "old"


def test_refuses_files_outside_the_folder(tmp_path, agent_dir):
    package = make_zip(tmp_path / "p.zip", {"agent.py": "new", "../evil.py": "x"})

    with pytest.raises(UpdateError):
        install_package(package, agent_dir)
    assert not (agent_dir.parent / "evil.py").exists()
    assert (agent_dir / "agent.py").read_text() == "old"
