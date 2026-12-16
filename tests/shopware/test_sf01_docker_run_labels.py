"""Unit checks for sf-01 Docker run-label teardown (no live Docker required)."""

from __future__ import annotations

import uuid

import pytest

from tests.shopware.sf01_run_labels import (
    build_compose_project_name,
    is_owned_container_line,
    is_valid_run_id,
    label_key,
)


def test_build_compose_project_name_is_stable_prefix() -> None:
    run_id = "11111111-2222-3333-4444-555555555555"
    assert build_compose_project_name(run_id) == "sf01-11111111-2222-3333-4444-555555555555"


def test_build_compose_project_name_rejects_invalid_uuid() -> None:
    with pytest.raises(ValueError):
        build_compose_project_name("not-a-uuid")


def test_is_valid_run_id_accepts_uuid4() -> None:
    assert is_valid_run_id(str(uuid.uuid4()))


def test_is_owned_container_line_matches_label_filter_output() -> None:
    run_id = "aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee"
    line = f"deadbeefcafe  sf01-web  ghcr.io/shopware/docker-dev  {label_key()}={run_id}"
    assert is_owned_container_line(line, run_id)


def test_is_owned_container_line_rejects_foreign_run() -> None:
    line = f"deadbeefcafe  sf01-web  image  {label_key()}=other-run"
    assert not is_owned_container_line(line, "aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee")