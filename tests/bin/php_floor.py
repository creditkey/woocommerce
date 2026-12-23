import json
import re
import sys
from pathlib import Path


FLOOR_FILE = Path(__file__).resolve().parents[1] / "php-security-floor.json"
SERIES = r"[0-9]+\.[0-9]+"
VERSION = re.compile(rf"({SERIES})\.([0-9]+)(\S*)")
PRERELEASE = re.compile(r"-?(dev|alpha|beta|rc)", re.IGNORECASE)


def load_floors(path=FLOOR_FILE):
    data = json.loads(path.read_text())
    floors = data.get("floor") if isinstance(data, dict) else None
    if not isinstance(floors, dict) or not floors:
        raise ValueError(f"Missing or empty PHP security floor map in {path}")
    for series, floor in floors.items():
        if (not re.fullmatch(SERIES, series) or not isinstance(floor, str)
                or not re.fullmatch(rf"{re.escape(series)}\.[0-9]+", floor)):
            raise ValueError(f"Invalid PHP security floor for {series!r} in {path}: {floor!r}")
    return floors


def evaluate(version, floors):
    floor = meets = None
    parsed = VERSION.fullmatch(version) if isinstance(version, str) else None
    if parsed:
        series, patch, suffix = parsed.groups()
        floor = floors.get(series)
        meets = False
        if floor is not None:
            installed_patch = int(patch)
            minimum_patch = int(floor.rsplit(".", 1)[1])
            meets = installed_patch > minimum_patch or (
                installed_patch == minimum_patch and not PRERELEASE.match(suffix)
            )
    return {"php_security_floor": floor, "php_meets_security_floor": meets}


def check_probe(record, floors):
    checked = dict(record, **evaluate(record.get("php"), floors))
    checked["ok"] = checked["php_meets_security_floor"] is True and record.get("sapi") == "apache2handler"
    return checked


if __name__ == "__main__":
    checked = check_probe(json.load(sys.stdin), load_floors())
    print(json.dumps(checked))
    sys.exit(0 if checked["ok"] else 1)
