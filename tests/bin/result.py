import json
import re
import sys
import xml.etree.ElementTree as ET
from datetime import datetime, timezone
from pathlib import Path

import php_floor


def skip_reasons(path):
    if not path.exists():
        return {}
    escapes = {"n": "\n", "r": "\r"}
    reasons = {}
    for line in path.read_text().splitlines():
        if line.startswith("##teamcity[testIgnored "):
            fields = dict(re.findall(r"(\w+)='((?:\|.|[^'|])*)'", line))
            fields = {key: re.sub(r"\|(.)", lambda match: escapes.get(match[1], match[1]), value)
                      for key, value in fields.items()}
            reasons[fields.get("name")] = fields.get("message")
    return reasons


def php_report(directory, status, phase):
    path = directory / "php.xml"
    if not path.exists():
        return {"status": "not_run", "tests": 0, "failures": 0, "skipped": [],
                "reason": f"No PHPUnit report (phase: {phase})."}
    try:
        root = ET.parse(path).getroot()
    except (OSError, ET.ParseError) as error:
        return {"status": "failed", "tests": 0, "failures": 0, "skipped": [],
                "reason": f"Unreadable PHPUnit report: {error}."}
    cases = root.findall(".//testcase")
    if not cases:
        return {"status": "failed", "tests": 0, "failures": 0, "skipped": [],
                "reason": "PHPUnit ran no tests."}
    reasons = skip_reasons(directory / "php.teamcity")
    failures = sum(any(case.find(tag) is not None for tag in ("failure", "error", "warning")) for case in cases)
    skipped = [
        {"test": case.get("name"), "reason": reasons.get(case.get("name"), "No reason supplied")}
        for case in cases if case.find("skipped") is not None
    ]
    return {
        "status": "failed" if (phase == "php" and status) or failures or len(skipped) == len(cases) else "passed",
        "tests": len(cases),
        "failures": failures,
        "skipped": skipped,
    }


def browser_report(directory, status, phase):
    path = directory / "playwright.xml"
    if not path.exists():
        return {"status": "not_run", "tests": 0, "failures": 0, "skipped": [],
                "reason": f"No Playwright report (phase: {phase})."}
    try:
        root = ET.parse(path).getroot()
    except (OSError, ET.ParseError) as error:
        return {"status": "failed", "tests": 0, "failures": 0, "skipped": [],
                "reason": f"Unreadable Playwright report: {error}."}
    cases = root.findall(".//testcase")
    if not cases:
        return {"status": "failed", "tests": 0, "failures": 0, "skipped": [],
                "reason": "Playwright ran no tests."}
    failures = sum(any(case.find(tag) is not None for tag in ("failure", "error")) for case in cases)
    skipped = [{"test": case.get("name"), "reason": "No reason supplied"}
               for case in cases if case.find("skipped") is not None]
    return {
        "status": "failed" if (phase == "browser" and status) or failures or len(skipped) == len(cases) else "passed",
        "tests": len(cases),
        "failures": failures,
        "skipped": skipped,
    }


directory, cell, source, identity, started, phase, status, php, browser, not_run = sys.argv[1:]
directory = Path(directory)
status = int(status)
installed = dict.fromkeys(("wordpress", "woocommerce", "woocommerce_db_version", "php", "curl", "order_storage", "hpos_sync"))
try:
    installed.update(json.loads((directory / "installed.json").read_text()))
except (OSError, ValueError):
    if status == 0 and php == "true":
        status = 1
installed.update(php_floor.evaluate(installed["php"], php_floor.load_floors()))
if installed["php_meets_security_floor"] is False:
    floor = installed["php_security_floor"]
    message = f"does not meet the security floor {floor}" if floor else "has no security floor declared for its series"
    print(f"{cell}: PHP {installed['php']} {message}", file=sys.stderr)
suites = {}
if php == "true":
    suites["php"] = php_report(directory, status, phase)
    if status == 0 and suites["php"]["status"] != "passed":
        status = 1
if browser == "true":
    suites["browser"] = browser_report(directory, status, phase)
    if status == 0 and suites["browser"]["status"] != "passed":
        status = 1
if status == 0 and installed["php_meets_security_floor"] is False:
    status = 1
report = dict(installed, cell=cell, plugin_source=source, plugin_identity=identity, suites=suites,
              started_at=started, finished_at=datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
              phase=phase, exit_code=status)
before_path = directory / "installed-before.json"
if before_path.exists():
    before = json.loads(before_path.read_text())
    report["upgraded_from"] = {key: before[key] for key in ("woocommerce", "woocommerce_db_version")}
if not_run:
    report["reason"] = not_run
(directory / "result.json").write_text(json.dumps(report, indent=2) + "\n")
