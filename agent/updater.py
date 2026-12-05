"""Updates the agent from the backend: downloads the newest package and copies it over
this folder, keeping this computer's own settings (config.yaml, .env, logs, state).

Run with actualizar.cmd (double click), which also restarts the agent.
"""
from __future__ import annotations

import hashlib
import logging
import shutil
import tempfile
import zipfile
from pathlib import Path, PurePosixPath

from version import agent_version

log = logging.getLogger("agent.update")

# Never replaced: they belong to this computer.
PROTECTED_FILES = {"config.yaml", "state.json", "agent.lock"}
PROTECTED_DIRS = {"logs", "downloads", ".venv", "tests"}


class UpdateError(Exception):
    """The package could not be downloaded or is not valid."""


def is_protected(name: str) -> bool:
    parts = PurePosixPath(name).parts
    return (parts[-1] in PROTECTED_FILES or parts[-1].startswith(".env")
            or any(part in PROTECTED_DIRS for part in parts[:-1]))


def safe_members(archive: zipfile.ZipFile) -> list[zipfile.ZipInfo]:
    """The files to copy; refuses names that would land outside the folder."""
    members = []
    for info in archive.infolist():
        name = info.filename.replace("\\", "/")
        path = PurePosixPath(name)
        if path.is_absolute() or ".." in path.parts or ":" in name:
            raise UpdateError(f"nombre no permitido en el paquete: {info.filename}")
        if info.is_dir() or is_protected(name):
            continue
        members.append(info)
    return members


def install_package(zip_path: Path, agent_dir: Path) -> list[str]:
    """Copy the package's files over agent_dir. Returns the names copied."""
    with zipfile.ZipFile(zip_path) as archive:
        members = safe_members(archive)
        if not any(m.filename == "agent.py" for m in members):
            raise UpdateError("el paquete no trae agent.py")
        with tempfile.TemporaryDirectory(dir=agent_dir) as tmp:
            for info in members:
                archive.extract(info, tmp)
            for info in members:
                target = agent_dir / info.filename
                target.parent.mkdir(parents=True, exist_ok=True)
                shutil.copyfile(Path(tmp) / info.filename, target)
    return [m.filename for m in members]


def update(client, agent_dir: Path) -> str | None:
    """Install the newest version if this one is older. Returns the new version, or None."""
    info = client.update_info()
    newest = info.get("version")
    if not newest:
        raise UpdateError("el servidor no dijo cuál es la versión nueva")
    if newest == agent_version(agent_dir):
        return None

    with tempfile.TemporaryDirectory() as tmp:
        zip_path = client.download_update(Path(tmp) / "agente-impresion.zip")
        digest = hashlib.sha256(zip_path.read_bytes()).hexdigest()
        if info.get("sha256") and digest != info["sha256"]:
            raise UpdateError("el paquete llegó incompleto o dañado; vuelve a intentar")
        names = install_package(zip_path, agent_dir)

    log.info("agent updated to %s (%d files)", newest, len(names))
    return newest
