#!/usr/bin/env bash
set -eo pipefail

paths=()

add_path() {
  local path="$1"
  local source="${2:-explicit}"
  case "$path" in
    work/*)
      [ "$source" = "auto" ] && return 0
      ;;
    *.py)
      ;;
    *)
      return 0
      ;;
  esac
  [ -f "$path" ] || return 0
  for existing in "${paths[@]}"; do
    [ "$existing" = "$path" ] && return 0
  done
  paths+=("$path")
}

if [ "$#" -gt 0 ]; then
  for path in "$@"; do
    add_path "$path"
  done
else
  while IFS= read -r path; do
    add_path "$path" auto
  done < <(git diff --cached --name-only --diff-filter=ACMRTUXB -- '*.py')
  while IFS= read -r path; do
    add_path "$path" auto
  done < <(git diff --name-only --diff-filter=ACMRTUXB -- '*.py')
  while IFS= read -r path; do
    add_path "$path" auto
  done < <(git ls-files --others --exclude-standard -- '*.py')
fi

if [ "${#paths[@]}" -eq 0 ]; then
  echo "No changed Python files to lint."
  exit 0
fi

echo "Running linting for ${#paths[@]} changed Python file(s)..."
ruff check "${paths[@]}" --output-format=github
echo "Changed-file linting completed!"
