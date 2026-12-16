#!/usr/bin/env bash
set -e

echo "Running linting..."
RUFF_CONFIG=()
if [[ -f tests/_private_ruff.toml ]]; then
  RUFF_CONFIG=(--config tests/_private_ruff.toml)
fi
ruff check "${RUFF_CONFIG[@]}" ${SRC_DIR:-src}/ ${TEST_DIR:-tests}/ --output-format=github

echo "Linting completed!"
