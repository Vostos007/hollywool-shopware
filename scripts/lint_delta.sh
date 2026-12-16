#!/usr/bin/env bash
# What new linter complaints did MY changes introduce?
#
# Absolute lint counts say nothing in this repo — plenty of files carry old
# violations nobody is going to fix today. The only honest number is the
# difference between the file as committed and the file as it now stands.
#
# Line numbers are stripped before comparing, so moving code around does not
# register as a new complaint; only a new rule+message does.
#
# Usage:  scripts/lint_delta.sh            # every file changed vs HEAD
#         scripts/lint_delta.sh a.py b.php # only these
#
# Exit: 0 nothing new, 1 new violations (they are printed), 2 misuse.
# ponytail: plain bash 3.2 — no mapfile, no arrays; macOS ships the old shell.

set -uo pipefail

cd "$(git rev-parse --show-toplevel)" || exit 2

if [ "$#" -gt 0 ]; then
  files="$(printf '%s\n' "$@")"
else
  files="$(git diff --name-only HEAD -- '*.py' '*.php' '*.sh')"
fi

if [ -z "$files" ]; then
  echo "нечего проверять"
  exit 0
fi

strip_lines() { sed 's/:[0-9][0-9]*:[0-9][0-9]*:/:/'; }

new_total=0

while IFS= read -r f; do
  [ -n "$f" ] || continue
  [ -f "$f" ] || continue
  case "$f" in
    *.py)
      if ! command -v ruff >/dev/null; then
        echo "ruff не установлен — питон не проверен"
        continue
      fi
      after="$(ruff check --output-format=concise "$f" 2>/dev/null | strip_lines | sort)"
      before="$(git show "HEAD:$f" 2>/dev/null | ruff check --output-format=concise --stdin-filename "$f" - 2>/dev/null | strip_lines | sort)"
      ;;
    *.php)
      after="$(php -l "$f" 2>&1 | grep -v '^No syntax errors' | sort)"
      before="$(git show "HEAD:$f" 2>/dev/null | php -l 2>&1 | grep -v '^No syntax errors' | sort)"
      ;;
    *.sh)
      after="$(bash -n "$f" 2>&1 | sort)"
      before="$(git show "HEAD:$f" 2>/dev/null | bash -n 2>&1 | sort)"
      ;;
    *) continue ;;
  esac

  delta="$(comm -13 <(printf '%s\n' "$before") <(printf '%s\n' "$after") | grep -v '^$' | grep -v '^Found [0-9]* error' | grep -vx 'All checks passed!' || true)"
  if [ -n "$delta" ]; then
    echo "НОВОЕ в $f:"
    printf '%s\n' "$delta" | sed 's/^/  /'
    new_total=$(( new_total + $(printf '%s\n' "$delta" | grep -c '') ))
  fi
done <<EOF2
$files
EOF2

if [ "$new_total" -gt 0 ]; then
  echo "итого новых нарушений: $new_total — правка не закончена"
  exit 1
fi

echo "новых нарушений нет"
