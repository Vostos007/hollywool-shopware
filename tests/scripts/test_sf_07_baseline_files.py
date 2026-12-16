import pytest
from scripts.sf_07_baseline_files import capture_files, verify_files


def test_capture_and_verify_both_owners(tmp_path):
    perf = tmp_path / "perf"
    theme = tmp_path / "theme"
    perf.mkdir()
    theme.mkdir()
    (perf / "asset.js").write_bytes(b"perf")
    (theme / "asset.css").write_bytes(b"theme")
    snapshot = capture_files({"Perf": perf, "Theme": theme})
    verify_files(snapshot, {"Perf": perf, "Theme": theme})
    (perf / "asset.js").write_bytes(b"changed")
    with pytest.raises(ValueError):
        verify_files(snapshot, {"Perf": perf, "Theme": theme})


def test_refuse_missing_owner_and_symlink(tmp_path):
    perf = tmp_path / "perf"
    theme = tmp_path / "theme"
    perf.mkdir()
    theme.mkdir()
    (perf / "file").write_bytes(b"x")
    (theme / "link").symlink_to(perf / "file")
    with pytest.raises(ValueError):
        capture_files({"Perf": perf, "Theme": theme})
    with pytest.raises(ValueError):
        capture_files({"Perf": perf})


def test_refuse_empty_owner_and_detect_added_file(tmp_path):
    perf = tmp_path / "perf"
    theme = tmp_path / "theme"
    perf.mkdir()
    theme.mkdir()
    (perf / "file").write_bytes(b"p")
    with pytest.raises(ValueError):
        capture_files({"Perf": perf, "Theme": theme})
    (theme / "file").write_bytes(b"t")
    roots = {"Perf": perf, "Theme": theme}
    snapshot = capture_files(roots)
    (theme / "extra").write_bytes(b"new")
    with pytest.raises(ValueError):
        verify_files(snapshot, roots)
