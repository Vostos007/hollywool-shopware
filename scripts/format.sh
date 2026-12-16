#!/usr/bin/env bash
set -e

echo "Formatting code..."
ruff format ${SRC_DIR:-src}/ ${TEST_DIR:-tests}/

echo "Formatting completed!"
