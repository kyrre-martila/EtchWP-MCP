#!/usr/bin/env python3
"""Compare a successful Plugin Check CLI report against the reviewed baseline."""
import collections
import json
import os
import pathlib
import sys

report = pathlib.Path(sys.argv[1])
baseline = json.loads(pathlib.Path(sys.argv[2]).read_text())
lines = report.read_text().splitlines()
counts = collections.Counter()
totals = collections.Counter()
seen = set()
i = 0
while i < len(lines):
    line = lines[i]
    i += 1
    if not line.strip():
        continue
    if not line.startswith("FILE: "):
        raise ValueError(f"Unexpected report line: {line[:120]}")
    file = line[6:]
    if not file or file in seen or i >= len(lines):
        raise ValueError("Invalid or duplicate report file")
    seen.add(file)
    findings = json.loads(lines[i])
    i += 1
    if not isinstance(findings, list):
        raise ValueError("Expected a JSON array")
    for finding in findings:
        severity = finding["type"]
        code = finding["code"]
        if severity not in ("ERROR", "WARNING") or not isinstance(code, str) or not code:
            raise ValueError("Invalid finding")
        counts[f"{file}|{severity}|{code}"] += 1
        totals[severity] += 1

regressions = counts - collections.Counter(baseline["counts"])
summary = [
    "## WordPress Plugin Check",
    "",
    f"- Errors: {totals['ERROR']}",
    f"- Warnings: {totals['WARNING']}",
    f"- Findings above baseline (per file and rule): {sum(regressions.values())}",
    "",
]
for key, count in sorted(regressions.items()):
    summary.append(f"- {key}: +{count}")
print("\n".join(summary))
with open(os.environ["GITHUB_STEP_SUMMARY"], "a") as out:
    out.write("\n".join(summary) + "\n")
sys.exit(bool(regressions))
