"""bin/reap: removes only marked sf-01 stands older than N hours; dry run by default."""

from __future__ import annotations

import subprocess

from tests.shopware import sf01_reap as reap

OLD = "11111111-2222-3333-4444-555555555555"
NEW = "aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee"
UNMARKED = "99999999-8888-7777-6666-555555555555"
NOW = 1_000_000.0


def _labels(run: str, created: int | None, project: str | None = "auto") -> dict[str, str]:
    labels = {reap.RUN_KEY: run, reap.RUN_DIR_KEY: f"/x/.agent/artifacts/sf-01/{run}"}
    if created is not None:
        labels[reap.CREATED_KEY] = str(created)
    if project == "auto":
        labels[reap.PROJECT_KEY] = f"sf01-{run}"
    elif project is not None:
        labels[reap.PROJECT_KEY] = project
    return labels


def _fleet():
    return [
        ("container", _labels(OLD, int(NOW) - 30 * 3600), "18094"),
        ("volume", _labels(OLD, int(NOW) - 30 * 3600, project=None), ""),
        ("container", _labels(NEW, int(NOW) - 3600), "18095"),
        ("container", _labels(UNMARKED, None), "18080"),
        ("container", {reap.RUN_KEY: "not-a-uuid"}, ""),
    ]


class Recorder:
    def __init__(self) -> None:
        self.calls: list[tuple[list[str], dict]] = []

    def __call__(self, cmd, **kw):
        self.calls.append((cmd, kw))
        return subprocess.CompletedProcess(cmd, 0, "", "")


def test_dry_run_removes_nothing_and_lists_each_stand(capsys) -> None:
    rec = Recorder()
    assert reap.main(["--max-age-hours", "24"], resources=_fleet, run=rec, now=lambda: NOW) == 0
    out = capsys.readouterr().out
    assert rec.calls == []
    assert f"remove {OLD}" in out
    assert f"keep   {NEW}" in out
    assert f"skip   {UNMARKED}" in out and "no creation mark" in out
    assert "not-a-uuid" not in out
    assert "dry run: nothing removed" in out


def test_apply_removes_only_old_marked_stand_with_its_run_dir() -> None:
    rec = Recorder()
    assert reap.main(["--max-age-hours", "24", "--apply"], resources=_fleet, run=rec,
                     now=lambda: NOW) == 0
    assert [c[0][1:] for c in rec.calls] == [[OLD]]
    assert rec.calls[0][0][0].endswith("shopware/local-fixture/bin/down")
    assert rec.calls[0][1]["env"]["SF01_RUN_DIR"] == f"/x/.agent/artifacts/sf-01/{OLD}"


def test_unmarked_stand_is_never_removed_even_at_zero_hours() -> None:
    rec = Recorder()
    reap.main(["--max-age-hours", "0", "--apply", "--only-run", UNMARKED], resources=_fleet,
              run=rec, now=lambda: NOW)
    assert rec.calls == []


def test_only_run_narrows_to_one_stand() -> None:
    rec = Recorder()
    reap.main(["--max-age-hours", "0", "--apply", "--only-run", NEW], resources=_fleet, run=rec,
              now=lambda: NOW)
    assert [c[0][1:] for c in rec.calls] == [[NEW]]


def test_foreign_compose_project_is_skipped() -> None:
    stands = reap.collect([("container", _labels(OLD, 1, project="other-project"), "")])
    assert reap.decide(stands[OLD], NOW, 0)[0] == "skip"


def test_run_dir_label_of_wrong_shape_is_refused() -> None:
    stand = reap.Stand(OLD, created_at=1, run_dir=f"/x/.agent/artifacts/sf-01/{NEW}")
    assert reap.valid_run_dir(stand) is None
    stand.run_dir = "/etc"
    assert reap.valid_run_dir(stand) is None
    stand.run_dir = f"/x/../.agent/artifacts/sf-01/{OLD}"
    assert reap.valid_run_dir(stand) is None


def test_bin_down_failure_is_reported_as_failure() -> None:
    def failing(cmd, **kw):
        return subprocess.CompletedProcess(cmd, 1, "", "boom")

    assert reap.main(["--apply"], resources=_fleet, run=failing, now=lambda: NOW) == 1


def test_bad_arguments_are_refused() -> None:
    assert reap.main(["--max-age-hours", "-1"], resources=_fleet) == 2
    assert reap.main(["--only-run", "nope"], resources=_fleet) == 2
