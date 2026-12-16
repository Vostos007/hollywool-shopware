"""prepare_cutout: a one-yarn item on a colourless backdrop is cut out; anything else is refused."""

from __future__ import annotations

import json

import numpy as np
import pytest
from PIL import Image

from scripts.kit_tryon.colour import srgb8_to_oklab
from scripts.kit_tryon.prepare_cutout import cutout, main, prepare
from scripts.kit_tryon.prepare_masks import zone_lhi


def _photo(backdrop: tuple[int, int, int]) -> np.ndarray:
    img = np.empty((120, 90, 3), np.uint8)
    img[:] = backdrop
    img[30:95, 25:65] = (150, 175, 105)  # a green sock
    return img


def _noisy_photo() -> np.ndarray:
    """A sock with a noisy bright patch: WebP q90 shifts its P95 lightness, so a lHi measured
    before compression would not match the shipped photo (review, finding 5). The noise scales
    the sock's own colour (same hue) so the cut-out still accepts it."""
    img = _photo((236, 236, 240))
    rng = np.random.default_rng(11)
    factor = rng.uniform(1.0, 1.45, size=(65, 40, 1))
    sock = np.clip(np.array([150, 175, 105], np.float64) * factor, 0, 255).astype(np.uint8)
    img[30:95, 25:65] = sock
    return img


def test_cutout_keeps_the_item_and_leaves_the_backdrop(tmp_path) -> None:
    src = tmp_path / "p.png"
    Image.fromarray(_photo((236, 236, 240))).save(src)
    data = prepare(src, tmp_path / "out", "main", "kit/", {"galleryPosition": 7})
    mask = np.asarray(Image.open(tmp_path / "out/zone-main.png"), float) / 255
    assert mask[60, 45] > 0.9 and mask[5, 5] < 0.05
    assert data["source"]["galleryPosition"] == 7 and data["photo"] == "kit/textile.webp"
    assert json.loads((tmp_path / "out/zones.json").read_text())["w"] == 90
    with Image.open(tmp_path / "out/textile.webp") as im:
        assert im.size == (90, 120)


def test_cutout_l_hi_is_measured_on_the_shipped_webp(tmp_path) -> None:
    """Finding 5: lHi must be recomputable from the bundle's own output - the decoded saved
    textile.webp, the exact file the page serves - and not from the source before compression.
    On the noisy photo the two differ, so this pins which one the generator wrote."""
    src = tmp_path / "p.png"
    Image.fromarray(_noisy_photo()).save(src)
    out = tmp_path / "out"
    data = prepare(src, out, "main", "kit/", {"galleryPosition": 7})
    zone = data["zones"][0]

    def lhi_of(photo: Image.Image) -> float:
        lightness = srgb8_to_oklab(np.asarray(photo.convert("RGB")))[..., 0]
        m8 = np.asarray(Image.open(out / "zone-main.png"))
        return round(zone_lhi(lightness, m8, float(zone["mean"][0])), 5)

    shipped = lhi_of(Image.open(out / "textile.webp"))
    source = lhi_of(Image.open(src))
    assert zone["lHi"] == shipped, "lHi must be measured on the photo the page serves"
    assert source != shipped, "the fixture must make the compressed and source P95 differ"


def test_cutout_refuses_a_coloured_backdrop() -> None:
    with pytest.raises(ValueError, match="backdrop is coloured"):
        cutout(_photo((150, 90, 50)))


def test_cutout_refuses_an_item_without_colour() -> None:
    img = _photo((236, 236, 240))
    img[30:95, 25:65] = (120, 120, 120)  # grey yarn on white: no chroma split
    with pytest.raises(ValueError, match="too close"):
        cutout(img)


def test_cutout_refuses_a_coloured_prop_beside_the_item() -> None:
    img = _photo((236, 236, 240))
    img[5:30, 66:88] = (140, 90, 50)  # a brown prop next to the green sock
    with pytest.raises(ValueError, match="second colour"):
        cutout(img)


def test_cutout_takes_a_small_item_on_a_clean_backdrop() -> None:
    img = np.empty((200, 200, 3), np.uint8)
    img[:] = (236, 236, 240)
    img[80:135, 80:135] = (150, 175, 105)  # 7.6 % of the frame
    soft, stats = cutout(img)
    assert soft[100, 100] > 0.9 and soft[5, 5] < 0.05 and stats["share"] >= 0.05


def test_a_failed_rebuild_keeps_the_previous_bundle_whole(tmp_path, monkeypatch) -> None:
    import scripts.kit_tryon.prepare_cutout as pc

    src = tmp_path / "p.png"
    Image.fromarray(_photo((236, 236, 240))).save(src)
    out = tmp_path / "kit"
    prepare(src, out, "main", "kit/", {"galleryPosition": 7})
    before = {f.name: f.read_bytes() for f in out.iterdir()}
    real = pc._save

    def broken(img, path):
        if path.name.startswith("zone-"):
            raise OSError("disk full")
        real(img, path)

    monkeypatch.setattr(pc, "_save", broken)
    Image.fromarray(_photo((240, 240, 236))).save(src)
    with pytest.raises(OSError):
        prepare(src, out, "main", "kit/", {"galleryPosition": 8})
    assert {f.name: f.read_bytes() for f in out.iterdir()} == before
    assert sorted(p.name for p in tmp_path.iterdir()) == ["kit", "p.png"]


def test_cutout_refuses_a_small_prop_beside_a_large_item() -> None:
    img = np.empty((200, 200, 3), np.uint8)
    img[:] = (236, 236, 240)
    img[50:150, 30:130] = (150, 175, 105)  # the item
    img[20:33, 160:173] = (140, 90, 50)  # a 13x13 brown prop: under 3 % of the coloured pixels
    with pytest.raises(ValueError, match="second colour"):
        cutout(img)


def test_a_swap_killed_half_way_is_recovered_on_the_next_run(tmp_path) -> None:
    src = tmp_path / "p.png"
    Image.fromarray(_photo((236, 236, 240))).save(src)
    out = tmp_path / "kit"
    prepare(src, out, "main", "kit/", {"galleryPosition": 7})
    before = {f.name: f.read_bytes() for f in out.iterdir()}
    out.rename(tmp_path / ".kit.old")  # killed between the two renames: only .old is left
    img = _photo((236, 236, 240))
    img[5:30, 66:88] = (140, 90, 50)  # the next run is refused ...
    Image.fromarray(img).save(src)
    with pytest.raises(ValueError):
        prepare(src, out, "main", "kit/", {"galleryPosition": 8})
    assert {f.name: f.read_bytes() for f in out.iterdir()} == before  # restored even by a refused run
    assert not (tmp_path / ".kit.old").exists()
    Image.fromarray(_photo((236, 236, 240))).save(src)
    prepare(src, out, "main", "kit/", {"galleryPosition": 8})  # ... a good one starts from the old bundle
    assert not (tmp_path / ".kit.old").exists()
    assert json.loads((out / "zones.json").read_text())["source"]["galleryPosition"] == 8
    assert set(before) == {f.name for f in out.iterdir()}
    assert oct(out.stat().st_mode & 0o777) == "0o755" and all(oct(f.stat().st_mode & 0o777) == "0o644" for f in out.iterdir())


def test_cutout_refuses_two_similar_sized_items_of_different_hues() -> None:
    img = np.empty((200, 200, 3), np.uint8)
    img[:] = (236, 236, 240)
    img[40:160, 20:90] = (150, 175, 105)  # green
    img[40:160, 110:180] = (175, 150, 105)  # ochre, same size: the median falls between them
    with pytest.raises(ValueError, match="second colour"):
        cutout(img)


def test_cutout_refuses_a_small_prop_touching_the_item() -> None:
    img = np.empty((200, 200, 3), np.uint8)
    img[:] = (236, 236, 240)
    img[50:150, 30:130] = (150, 175, 105)
    img[45:54, 126:135] = (140, 90, 50)  # 9x9 brown prop overlapping the item's corner
    with pytest.raises(ValueError, match="second colour"):
        cutout(img)


def test_a_rebuild_refuses_to_delete_files_that_are_not_the_bundle(tmp_path) -> None:
    """The bundle directory is replaced whole; a source photo or a note kept there is refused, not
    deleted (#2282 review)."""
    src = tmp_path / "p.png"
    Image.fromarray(_photo((236, 236, 240))).save(src)
    out = tmp_path / "kit"
    prepare(src, out, "main", "kit/", {"galleryPosition": 7})
    (out / "notes.txt").write_text("keep me", encoding="utf-8")
    with pytest.raises(ValueError, match="notes.txt"):
        prepare(src, out, "main", "kit/", {"galleryPosition": 7})
    assert (out / "notes.txt").read_text(encoding="utf-8") == "keep me"
    (out / "notes.txt").unlink()
    inside = out / "textile.png"
    Image.fromarray(_photo((236, 236, 240))).save(inside)
    with pytest.raises(ValueError, match="source photo"):
        prepare(inside, out, "main", "kit/", {"galleryPosition": 7})
    assert inside.is_file()
    inside.unlink()
    # A directory named like a mask is not a mask.
    (out / "zone-backup.png").mkdir()
    (out / "zone-backup.png" / "keep.txt").write_text("keep me", encoding="utf-8")
    with pytest.raises(ValueError, match="zone-backup.png"):
        prepare(src, out, "main", "kit/", {"galleryPosition": 7})
    assert (out / "zone-backup.png" / "keep.txt").is_file()


def test_a_rebuild_never_deletes_foreign_data_in_the_old_copy(tmp_path) -> None:
    src = tmp_path / "p.png"
    Image.fromarray(_photo((236, 236, 240))).save(src)
    out = tmp_path / "kit"
    prepare(src, out, "main", "kit/", {"galleryPosition": 7})
    old = tmp_path / ".kit.old"
    old.mkdir()
    (old / "notes.txt").write_text("keep me", encoding="utf-8")
    with pytest.raises(ValueError, match="notes.txt"):
        prepare(src, out, "main", "kit/", {"galleryPosition": 7})
    assert (old / "notes.txt").is_file()
    (old / "notes.txt").unlink()
    kept = old / "p.png"
    Image.fromarray(_photo((236, 236, 240))).save(kept)
    with pytest.raises(ValueError, match="source photo"):
        prepare(kept, out, "main", "kit/", {"galleryPosition": 7})
    assert kept.is_file()


def test_the_command_line_writes_a_bundle_the_page_can_find(tmp_path, capsys) -> None:
    """Gallery positions start at 1 (0 would show the gallery's first photo as this kit's own
    original), and zones.json paths always name the kit's own directory under kit-fit."""
    src = tmp_path / "p.png"
    Image.fromarray(_photo((236, 236, 240))).save(src)
    out = tmp_path / "anatomy-socks"
    for bad in (["--source-position", "0"], ["--source-position", "1", "--prefix", "anatomy-sock/"]):
        with pytest.raises(SystemExit):  # position 0, and no free-form prefix to mistype
            main(["--photo", str(src), "--out-dir", str(out), *bad])
    assert not out.exists()
    assert main(["--photo", str(src), "--out-dir", str(out), "--source-position", "2"]) == 0
    data = json.loads((out / "zones.json").read_text(encoding="utf-8"))
    assert data["photo"] == "anatomy-socks/textile.webp" and data["zones"][0]["mask"] == "anatomy-socks/zone-main.png"
    assert data["source"]["galleryPosition"] == 2


def test_a_bundle_directory_that_is_a_link_is_refused(tmp_path) -> None:
    """A link to another kit's bundle would delete that kit's files (#2282 review, round 4)."""
    src = tmp_path / "p.png"
    Image.fromarray(_photo((236, 236, 240))).save(src)
    other = tmp_path / "other"
    prepare(src, other, "main", "other/", {"galleryPosition": 7})
    before = sorted(f.name for f in other.iterdir())
    for link in (tmp_path / "kit", tmp_path / ".kit.old"):
        link.symlink_to(other, target_is_directory=True)
        with pytest.raises(ValueError, match="is a link"):
            prepare(src, tmp_path / "kit", "main", "kit/", {"galleryPosition": 7})
        link.unlink()
    assert sorted(f.name for f in other.iterdir()) == before
