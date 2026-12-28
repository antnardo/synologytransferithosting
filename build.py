#!/usr/bin/env python3
"""Build the installable .host archive from INFO and the PHP module."""

import io
import json
import tarfile
from pathlib import Path

HERE = Path(__file__).resolve().parent


def build() -> Path:
    """Write "<name>(<version>).host", both read from INFO, and return its path."""
    info = json.loads((HERE / "INFO").read_text(encoding="utf-8"))
    target = HERE / f"{info['name']}({info['version']}).host"
    with tarfile.open(target, "w:gz") as archive:
        for name in ("INFO", info["module"]):
            data = (HERE / name).read_bytes()
            entry = tarfile.TarInfo(name)
            entry.size = len(data)
            # World-readable: with 0o600, Download Station extracts the archive
            # but cannot read INFO, and refuses it with error 1608.
            entry.mode = 0o755
            archive.addfile(entry, io.BytesIO(data))
    return target


if __name__ == "__main__":
    path = build()
    with tarfile.open(path) as archive:
        print(f"{path.name}: {', '.join(archive.getnames())}")
