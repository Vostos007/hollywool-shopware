#!/usr/bin/env python3
"""Check the actual objects being pushed, independently of the working tree."""
import ast
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tempfile

MARKER = '# hollywool git_pre_push.py launcher'
LAUNCHER = '''#!/bin/sh
# hollywool git_pre_push.py launcher
root=$(git rev-parse --show-toplevel) || exit 1
script="$root/scripts/git_pre_push.py"
if [ ! -f "$script" ]; then
    echo "pre-push: проверка недоступна в этой ветке"
    exit 0
fi
exec python3 "$script" "$@"
'''


def git(*args, check=True):
    return subprocess.run(['git', *args], stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=check)


def install(restore=False):
    common = Path(os.fsdecode(git('rev-parse', '--git-common-dir').stdout.strip())).resolve()
    hook = common / 'hooks' / 'pre-push'
    if hook.exists() or hook.is_symlink():
        if hook.is_symlink() or MARKER not in hook.read_text(encoding='utf-8'):
            print('pre-push: чужой хук не изменён', file=sys.stderr)
            return 1
        if restore:
            hook.unlink()
            print('pre-push: собственный хук удалён')
            return 0
    elif restore:
        print('pre-push: собственный хук отсутствует')
        return 0
    hook.parent.mkdir(parents=True, exist_ok=True)
    hook.write_text(LAUNCHER, encoding='utf-8')
    hook.chmod(0o755)
    print('pre-push: хук установлен')
    return 0


def blob(commit, path):
    return git('cat-file', 'blob', f'{commit}:{path}').stdout


def allowed_terms(commit):
    source = blob(commit, 'scripts/verify_structured_data_vocabulary.py')
    tree = ast.parse(source)
    for node in tree.body:
        if isinstance(node, ast.AnnAssign) and isinstance(node.target, ast.Name) and node.target.id == 'ALLOWED_TERMS':
            groups = ast.literal_eval(node.value)
            return {term for terms in groups.values() for term in terms}
    raise ValueError('не найден словарь schema.org')


def base_for(local, remote):
    # Старый объект может быть не коммитом (тег на blob) или отсутствовать локально.
    if set(remote) != {'0'} and git('rev-parse', '--verify', '--quiet', f'{remote}^{{commit}}', check=False).returncode == 0:
        return remote
    if git('rev-parse', '--verify', 'refs/remotes/origin/main^{commit}', check=False).returncode == 0:
        return 'refs/remotes/origin/main'
    print(f'pre-push: {local}: origin/main отсутствует, проверяем отправляемые коммиты')
    return None


def changed(local, base):
    if base:
        result = git('diff', '--name-only', '-z', '--diff-filter=AMRT', base, local, '--').stdout
        return [os.fsdecode(item) for item in result.split(b'\0') if item]
    commits = git('rev-list', '--reverse', local, '--not', '--remotes').stdout.splitlines()
    paths = set()
    for commit in commits:
        result = git('diff-tree', '--root', '-m', '--no-commit-id', '-r', '--name-only', '-z',
                     '--diff-filter=AMRT', os.fsdecode(commit)).stdout
        paths.update(os.fsdecode(item) for item in result.split(b'\0') if item)
        if len(paths) > 200:
            print('pre-push: более 200 файлов, проверка пропущена')
            return []
    return sorted(paths)


def materialize_path(root, path):
    candidate = Path(path)
    if candidate.is_absolute() or '..' in candidate.parts:
        raise ValueError(f'небезопасный путь: {path}')
    return root / candidate


def check_update(ref, local, remote):
    if set(local) == {'0'}:
        return False
    commit = git('rev-parse', '--verify', f'{local}^{{}}').stdout.decode().strip()
    if git('cat-file', '-t', commit).stdout.strip() != b'commit':
        print(f'pre-push: {ref}: объект не является коммитом, пропущен')
        return False
    paths = changed(commit, base_for(commit, remote))
    terms = None
    bad = False
    php = shutil.which('php')
    if not php and any(path.endswith('.php') for path in paths):
        print(f'pre-push: {ref}: php отсутствует, проверка PHP пропущена')
    with tempfile.TemporaryDirectory(prefix='git-pre-push-') as temp:
        for path in paths:
            if not (path.endswith(('.py', '.php')) or (path.startswith('shopware/custom/plugins/') and path.endswith('.twig'))):
                continue
            try:
                target = materialize_path(Path(temp), path)
                entry = git('ls-tree', '-z', commit, '--', path).stdout
                if not entry:
                    continue
                metadata = entry.split(b'\t', 1)[0].split()
                if metadata[0] not in (b'100644', b'100755'):
                    continue
                if int(git('cat-file', '-s', os.fsdecode(metadata[2])).stdout) > 2 * 1024 * 1024:
                    print(f'pre-push: {ref}: {path}: больше 2 МиБ, пропущен')
                    continue
                data = git('cat-file', 'blob', os.fsdecode(metadata[2])).stdout
                if path.endswith('.py'):
                    compile(data, path, 'exec')
                elif path.endswith('.php') and php:
                    result = subprocess.run([php, '-l'], input=data, capture_output=True)
                    if result.returncode:
                        raise ValueError((result.stdout + result.stderr).decode(errors='replace').strip())
                elif path.endswith('.twig'):
                    # Only blobs are materialized; never consult the checkout or index.
                    target.parent.mkdir(parents=True, exist_ok=True)
                    target.write_bytes(data)
                    found = re.findall(r'schema\.org/([A-Za-z][A-Za-z0-9_]*)', target.read_text(encoding='utf-8'))
                    if found:
                        if terms is None:
                            terms = allowed_terms(commit)
                        unknown = sorted(set(found) - terms)
                        if unknown:
                            raise ValueError('unknown schema.org term: ' + ', '.join(unknown))
            except (SyntaxError, UnicodeError, ValueError, subprocess.CalledProcessError) as error:
                print(f'pre-push: {ref}: {path}: {error}', file=sys.stderr)
                bad = True
    return bad


def main():
    if sys.argv[1:] == ['--install']:
        return install()
    if sys.argv[1:] == ['--restore']:
        return install(restore=True)
    if len(sys.argv) not in (1, 3):
        raise ValueError('ожидаются --install, --restore или аргументы Git remote и URL')
    bad = False
    for line in sys.stdin:
        fields = line.split()
        if len(fields) != 4:
            raise ValueError(f'неверная строка pre-push: {line!r}')
        local_ref, local_sha, remote_ref, remote_sha = fields
        bad |= check_update(remote_ref or local_ref, local_sha, remote_sha)
    return int(bad)


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (OSError, ValueError, subprocess.CalledProcessError) as error:
        print(f'pre-push: ошибка проверки: {error}', file=sys.stderr)
        sys.exit(2)
