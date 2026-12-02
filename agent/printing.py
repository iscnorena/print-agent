"""Print backends for the local print agent.

Windows: SumatraPDF in silent mode.
Linux (Raspberry Pi): CUPS `lp`.
"""
from __future__ import annotations

import logging
import platform
import re
import shutil
import subprocess
from dataclasses import dataclass
from pathlib import Path

log = logging.getLogger("agent.printing")

PAGE_RANGE_RE = re.compile(r"^\s*\d+(\s*-\s*\d+)?(\s*,\s*\d+(\s*-\s*\d+)?)*\s*$")
DUPLEX_VALUES = {"simplex", "long", "short"}
# "oficio" is the Mexican 21.6 x 34 cm sheet; "legal" the US 21.6 x 35.6 cm one.
PAPER_VALUES = {"letter": "Letter", "legal": "Legal", "a4": "A4", "oficio": "Custom.216x340mm"}
OFICIO_MM10 = (2159, 3400)  # tenths of a millimeter, as Windows drivers report sizes


class PrintError(Exception):
    pass


@dataclass
class PrintOptions:
    copies: int = 1
    color: bool = False  # False = black & white
    duplex: str = "simplex"  # simplex | long | short
    page_range: str | None = None  # e.g. "1-3,5"
    fit_to_page: bool = True
    paper: str = "letter"  # letter | legal | a4 | oficio

    def validate(self) -> None:
        if not 1 <= self.copies <= 99:
            raise PrintError("copies must be between 1 and 99")
        if self.duplex not in DUPLEX_VALUES:
            raise PrintError(f"duplex must be one of {sorted(DUPLEX_VALUES)}")
        if self.paper not in PAPER_VALUES:
            raise PrintError(f"paper must be one of {sorted(PAPER_VALUES)}")
        if self.page_range and not PAGE_RANGE_RE.match(self.page_range):
            raise PrintError(f"invalid page range: {self.page_range!r}")

    def normalized_range(self) -> str | None:
        return re.sub(r"\s+", "", self.page_range) if self.page_range else None


def oficio_paper_kind(forms: list[tuple[int, int, int]]) -> int | None:
    """The driver's own number for a Mexican oficio sheet among (kind, width, height), if it has one."""
    best = None
    for kind, width, height in forms:
        if abs(width - OFICIO_MM10[0]) <= 30 and abs(height - OFICIO_MM10[1]) <= 60:
            distance = abs(width - OFICIO_MM10[0]) + abs(height - OFICIO_MM10[1])
            if best is None or distance < best[0]:
                best = (distance, kind)
    return best[1] if best else None


def windows_paper_forms(printer: str) -> list[tuple[int, int, int]]:
    """(kind, width, height) of every paper the printer's driver offers, in tenths of a millimeter."""
    import ctypes
    from ctypes import wintypes

    dc_papers, dc_papersize = 2, 3
    capabilities = ctypes.WinDLL("winspool.drv").DeviceCapabilitiesW
    capabilities.argtypes = [wintypes.LPCWSTR, wintypes.LPCWSTR, wintypes.WORD, ctypes.c_void_p, ctypes.c_void_p]
    capabilities.restype = ctypes.c_int

    count = capabilities(printer, None, dc_papers, None, None)
    if count <= 0:
        return []
    kinds = (wintypes.WORD * count)()
    sizes = (wintypes.POINT * count)()
    if capabilities(printer, None, dc_papers, kinds, None) <= 0 or capabilities(printer, None, dc_papersize, sizes, None) <= 0:
        return []
    return [(kinds[i], sizes[i].x, sizes[i].y) for i in range(count)]


def windows_paper_setting(printer: str, paper: str, forms=windows_paper_forms) -> str:
    """SumatraPDF's paper setting. Drivers without a Mexican oficio use legal, 1.6 cm longer."""
    if paper != "oficio":
        return f"paper={paper}"
    try:
        kind = oficio_paper_kind(forms(printer))
    except OSError as e:
        log.warning("could not read the papers of %r: %s", printer, e)
        kind = None
    return f"paperkind={kind}" if kind is not None else "paper=legal"


def build_windows_command(sumatra_path: str, printer: str, pdf: Path, opts: PrintOptions,
                          paper_setting=windows_paper_setting) -> list[str]:
    opts.validate()
    settings = [f"{opts.copies}x", "fit" if opts.fit_to_page else "noscale", paper_setting(printer, opts.paper)]
    settings.append("color" if opts.color else "monochrome")
    settings.append({"simplex": "simplex", "long": "duplexlong", "short": "duplexshort"}[opts.duplex])
    if opts.normalized_range():
        settings.append(opts.normalized_range())
    return [
        sumatra_path,
        "-print-to", printer,
        "-print-settings", ",".join(settings),
        "-silent",
        "-exit-when-done",
        str(pdf),
    ]


def build_linux_command(printer: str, pdf: Path, opts: PrintOptions) -> list[str]:
    opts.validate()
    cmd = ["lp", "-d", printer, "-n", str(opts.copies), "-o", f"media={PAPER_VALUES[opts.paper]}"]
    if opts.fit_to_page:
        cmd += ["-o", "fit-to-page"]
    cmd += ["-o", "print-color-mode=" + ("color" if opts.color else "monochrome")]
    cmd += ["-o", "sides=" + {
        "simplex": "one-sided",
        "long": "two-sided-long-edge",
        "short": "two-sided-short-edge",
    }[opts.duplex]]
    if opts.normalized_range():
        cmd += ["-o", f"page-ranges={opts.normalized_range()}"]
    cmd.append(str(pdf))
    return cmd


def is_windows() -> bool:
    return platform.system() == "Windows"


def sumatra_candidates(configured: str | None, env: dict[str, str], agent_dir: Path) -> list[Path]:
    """Places SumatraPDF usually lives, in the order they are tried."""
    candidates = [Path(configured)] if configured else []
    for var in ("ProgramFiles", "ProgramFiles(x86)", "LOCALAPPDATA"):
        if env.get(var):
            candidates.append(Path(env[var]) / "SumatraPDF" / "SumatraPDF.exe")
    candidates.append(agent_dir / "SumatraPDF.exe")  # portable copy next to the agent
    on_path = shutil.which("SumatraPDF")
    if on_path:
        candidates.append(Path(on_path))
    return candidates


def find_sumatra(configured: str | None, env: dict[str, str], agent_dir: Path,
                 is_file=Path.is_file) -> str | None:
    """The configured SumatraPDF when it exists, else the first one found in the usual places."""
    for candidate in sumatra_candidates(configured, env, agent_dir):
        if is_file(candidate):
            return str(candidate)
    return None


def list_printers() -> list[str]:
    if is_windows():
        out = subprocess.run(
            ["powershell", "-NoProfile", "-Command", "Get-Printer | Select-Object -ExpandProperty Name"],
            capture_output=True, text=True, timeout=30,
        )
    else:
        if not shutil.which("lpstat"):
            raise PrintError("lpstat not found: install CUPS (sudo apt install cups)")
        out = subprocess.run(["lpstat", "-e"], capture_output=True, text=True, timeout=30)
    if out.returncode != 0:
        raise PrintError(out.stderr.strip() or "could not list printers")
    return [line.strip() for line in out.stdout.splitlines() if line.strip()]


def print_pdf(pdf: Path, printer: str, opts: PrintOptions, sumatra_path: str | None = None,
              timeout: int = 300) -> None:
    pdf = Path(pdf)
    if not pdf.is_file():
        raise PrintError(f"file not found: {pdf}")
    if pdf.suffix.lower() != ".pdf":
        raise PrintError("only PDF files can be printed by the agent")

    if is_windows():
        if not sumatra_path or not Path(sumatra_path).is_file():
            raise PrintError(f"SumatraPDF not found at {sumatra_path!r}; check sumatra_path in config.yaml")
        cmd = build_windows_command(sumatra_path, printer, pdf, opts)
    else:
        if not shutil.which("lp"):
            raise PrintError("lp not found: install CUPS (sudo apt install cups)")
        cmd = build_linux_command(printer, pdf, opts)

    log.info("printing %s on %r with %s", pdf.name, printer, opts)
    try:
        result = subprocess.run(cmd, capture_output=True, text=True, timeout=timeout)
    except subprocess.TimeoutExpired as e:
        raise PrintError(f"print command timed out after {timeout}s") from e
    except OSError as e:
        raise PrintError(f"could not run print command: {e}") from e
    if result.returncode != 0:
        raise PrintError(result.stderr.strip() or f"print command failed with code {result.returncode}")
    log.info("sent to spooler: %s", pdf.name)
