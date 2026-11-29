import json
import re
from pathlib import Path

import pytest

FILES = sorted((Path(__file__).resolve().parent.parent / "n8n").glob("*.json"))


@pytest.mark.parametrize("path", FILES, ids=lambda p: p.name)
def test_workflow_is_wired(path):
    wf = json.loads(path.read_text(encoding="utf-8"))
    names = [n["name"] for n in wf["nodes"]]
    assert len(names) == len(set(names)), "duplicate node names"
    ids = [n["id"] for n in wf["nodes"]]
    assert len(ids) == len(set(ids))
    for src, outs in wf["connections"].items():
        assert src in names
        for branch in outs["main"]:
            for link in branch:
                assert link["node"] in names
    targets = {link["node"] for outs in wf["connections"].values() for b in outs["main"] for link in b}
    triggers = {n["name"] for n in wf["nodes"] if "Trigger" in n["type"] or n["type"].endswith(".webhook")}
    for n in wf["nodes"]:
        assert n["name"] in targets or n["name"] in triggers, f"{n['name']} is unreachable"
    assert wf["active"] is False


def test_no_secrets_in_workflows():
    for p in FILES:
        t = p.read_text(encoding="utf-8")
        assert not re.search(r"sk-[A-Za-z0-9]{20,}|EAAG[A-Za-z0-9]{10,}", t)
        assert "$env." in t
