"""Stage reviewed desktop builds outside the shared root and apply at launch.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import argparse
from contextlib import contextmanager
import hashlib
import json
import os
import re
import shutil
from pathlib import Path
from tempfile import NamedTemporaryFile


def _digest(path):
    with Path(path).open('rb') as stream:
        fingerprint = hashlib.sha256()
        for block in iter(lambda: stream.read(1024 * 1024), b''):
            fingerprint.update(block)
    return fingerprint.hexdigest()


def runtime_digest(folder):
    """Hash all bundle paths and contents. No redirected files are eligible."""
    folder = Path(folder).absolute()
    if folder.resolve() != folder or not folder.is_dir():
        raise ValueError('The runtime bundle must be an ordinary directory.')
    inventory = []
    for file in sorted(folder.rglob('*')):
        if file.resolve() != file:
            raise ValueError('The runtime bundle contains a redirected path.')
        if file.is_file():
            inventory.append((file.relative_to(folder).as_posix(), _digest(file)))
    if not inventory:
        raise ValueError('The runtime bundle has no files.')
    return hashlib.sha256(json.dumps(inventory, separators=(',', ':')).encode('utf-8')).hexdigest()


def _write_receipt(path, receipt):
    path.parent.mkdir(parents=True, exist_ok=True)
    with NamedTemporaryFile(mode='w', encoding='utf-8', dir=path.parent, delete=False) as stream:
        temp = Path(stream.name)
        try:
            json.dump(receipt, stream)
            stream.close()
            os.replace(temp, path)
        finally:
            temp.unlink(missing_ok=True)


@contextmanager
def _slot_lock(folder):
    folder.mkdir(parents=True, exist_ok=True)
    with (folder / 'slot.lock').open('a+b') as stream:
        stream.seek(0)
        if os.name == 'nt':
            import msvcrt
            try:
                msvcrt.locking(stream.fileno(), msvcrt.LK_NBLCK, 1)
            except OSError as exc:
                raise ValueError('Another SNAP HQ operation is using this pending slot.') from exc
        else:
            import fcntl
            fcntl.flock(stream.fileno(), fcntl.LOCK_EX)
        yield


class PendingBuilds:
    def __init__(self, state_dir, targets):
        self.state_dir = Path(state_dir).resolve()
        self.targets = {slot: Path(target).absolute() for slot, target in targets.items()}

    def _state(self, slot):
        if slot not in self.targets:
            raise ValueError(f'Unknown SNAP HQ tool: {slot}')
        return self.state_dir / slot

    def _receipt(self, slot, name):
        path = self._state(slot) / f'{name}.json'
        try:
            receipt = json.loads(path.read_text(encoding='utf-8'))
        except FileNotFoundError:
            return None
        if (not isinstance(receipt, dict) or receipt.get('tool') != slot
                or not re.fullmatch(r'[a-f0-9]{64}', str(receipt.get('sha256', '')))
                or not re.fullmatch(r'[a-f0-9]{40}', str(receipt.get('commit', '')))
                or (receipt.get('runtime_sha256') is not None
                    and not re.fullmatch(r'[a-f0-9]{64}', str(receipt['runtime_sha256'])))
                or ('dirty' in receipt and not isinstance(receipt['dirty'], bool))
                or not re.fullmatch(r'[0-9][a-zA-Z0-9.\-]{0,31}', str(receipt.get('version', '')))):
            raise ValueError(f'Invalid {name} build record for {slot}')
        return receipt

    def _check_runtime(self, slot, expected):
        installed = self.targets[slot].parent / '_internal'
        if expected is None and not installed.exists():
            return
        if expected is not None and installed.is_dir() and runtime_digest(installed) == expected:
            return
        raise ValueError(f'{slot} needs its complete runtime bundle installed together. No executable was replaced.')

    def stage(self, slot, executable, version, commit, sha256):
        folder = self._state(slot)
        with _slot_lock(folder):
            return self._stage(slot, executable, version, commit, sha256, folder)

    def _stage(self, slot, executable, version, commit, sha256, folder):
        executable = Path(executable).resolve(strict=True)
        runtime = executable.parent / '_internal'
        expected_runtime = runtime_digest(runtime) if runtime.exists() else None
        self._check_runtime(slot, expected_runtime)
        if executable.suffix.lower() != '.exe' or executable == self.targets[slot]:
            raise ValueError('Select the separate, reviewed Windows executable.')
        if (not re.fullmatch(r'[a-f0-9]{64}', sha256) or not re.fullmatch(r'[a-f0-9]{40}', commit)
                or not re.fullmatch(r'[0-9][a-zA-Z0-9.\-]{0,31}', version)):
            raise ValueError('Supply the version and full source commit and executable SHA-256 from review.')
        folder.mkdir(parents=True, exist_ok=True)
        payload = folder / f'{sha256}.exe'
        with NamedTemporaryFile(dir=folder, delete=False) as stream:
            temp = Path(stream.name)
        try:
            shutil.copyfile(executable, temp)
            if _digest(temp) != sha256:
                raise ValueError('The executable SHA-256 differs from its reviewed value.')
            os.replace(temp, payload)
            receipt = dict(tool=slot, version=version, commit=commit, sha256=sha256)
            if expected_runtime is not None:
                receipt['runtime_sha256'] = expected_runtime
            _write_receipt(folder / 'pending.json', receipt)
            self.add_to_catalog(receipt)
        finally:
            temp.unlink(missing_ok=True)
        return payload

    def pending(self, slot):
        return self._receipt(slot, 'pending')

    def installed(self, slot):
        receipt = self._receipt(slot, 'installed')
        target = self.targets[slot]
        if receipt and target.is_file() and _digest(target) == receipt['sha256']:
            return receipt
        return None

    # ── Known-build catalog (SS-1891) ──────────────────────────────────────
    # Every build record HQ or the agent scripts ever write lands here, keyed
    # by executable SHA-256, so an installed exe whose installed.json was
    # skipped, overwritten or lost can still be named by its fingerprint. It
    # cannot name a build nobody ever recorded; that one is reported unknown.

    def _catalog_path(self):
        return self.state_dir / 'catalog.json'

    def _read_catalog(self):
        try:
            data = json.loads(self._catalog_path().read_text(encoding='utf-8'))
        except FileNotFoundError:
            return None
        except (OSError, ValueError):
            return []
        builds = data.get('builds') if isinstance(data, dict) else None
        return [b for b in (builds or []) if self._valid_entry(b)]

    @staticmethod
    def _valid_entry(entry):
        return (isinstance(entry, dict) and isinstance(entry.get('tool'), str)
                and re.fullmatch(r'[a-f0-9]{64}', str(entry.get('sha256', '')))
                and re.fullmatch(r'[a-f0-9]{40}', str(entry.get('commit', '')))
                and re.fullmatch(r'[0-9][a-zA-Z0-9.\-]{0,31}', str(entry.get('version', ''))))

    def _seed_receipts(self):
        seed = []
        for slot in self.targets:
            for name in ('installed', 'pending'):
                try:
                    receipt = self._receipt(slot, name)
                except ValueError:
                    receipt = None
                if receipt:
                    seed.append(receipt)
        return seed

    def catalog(self):
        """All known builds. The first use seeds it from every receipt on disk."""
        builds = self._read_catalog()
        return builds if builds is not None else self.add_to_catalog()

    def add_to_catalog(self, *receipts):
        """Remember builds by (tool, sha256). Returns the whole catalog."""
        with _slot_lock(self.state_dir / '_catalog'):
            builds = self._read_catalog()
            if builds is None:
                builds, receipts = [], (*self._seed_receipts(), *receipts)
            known = {(b['tool'], b['sha256']) for b in builds}
            for receipt in receipts:
                entry = {key: receipt.get(key) for key in ('tool', 'version', 'commit', 'sha256')}
                if self._valid_entry(entry) and (entry['tool'], entry['sha256']) not in known:
                    builds.append(entry)
                    known.add((entry['tool'], entry['sha256']))
            _write_receipt(self._catalog_path(), {'builds': builds})
            return builds

    def identify(self, slot):
        """('recorded'|'matched', receipt), ('unknown', {'sha256'}) or ('missing', None)."""
        receipt = self.installed(slot)
        if receipt:
            return 'recorded', receipt
        target = self.targets[slot]
        if not target.is_file():
            return 'missing', None
        actual = _digest(target)
        for entry in self.catalog():
            if entry['tool'] == slot and entry['sha256'] == actual:
                return 'matched', entry
        return 'unknown', {'sha256': actual}

    def apply(self, slot):
        folder = self._state(slot)
        if not (folder / 'pending.json').is_file():
            return None
        with _slot_lock(folder):
            return self._apply(slot, folder)

    def _apply(self, slot, folder):
        pending = self.pending(slot)
        if not pending:
            return None
        target = self.targets[slot]
        if target.resolve() != target:
            raise ValueError(f'{slot} launch path is redirected. The build is still staged.')
        payload = folder / f"{pending['sha256']}.exe"
        self._check_runtime(slot, pending.get('runtime_sha256'))
        target.parent.mkdir(parents=True, exist_ok=True)
        with NamedTemporaryFile(prefix='.hq-pending-', dir=target.parent, delete=False) as stream:
            temp = Path(stream.name)
        try:
            shutil.copyfile(payload, temp)
            if _digest(temp) != pending['sha256']:
                raise ValueError(f'The staged {slot} executable no longer matches its reviewed hash.')
            if not target.is_file() or _digest(target) != pending['sha256']:
                try:
                    os.replace(temp, target)
                except PermissionError as exc:
                    raise ValueError(f'Windows refused to replace {slot}. Close it if it is running and try again. The build is still staged.') from exc
            _write_receipt(folder / 'installed.json', pending)
            self.add_to_catalog(pending)
            (folder / 'pending.json').unlink(missing_ok=True)
            return pending
        finally:
            temp.unlink(missing_ok=True)

    def record_installed(self, slot, version, commit, sha256=None, dirty=False,
                         replace_same_version=False):
        """Record an already-installed executable in installed.json via _write_receipt.

        dirty=True means the executable was built from `commit` PLUS uncommitted
        changes (SS-1419). Only then does the receipt get "dirty": true; without
        it the receipt is exactly what it was before the flag existed.

        replace_same_version=True lets a different executable replace the
        receipt of the version already recorded (SS-1419, PM ruling). Only
        SUYB's build.bat passes it, and only after it has warned that it is
        reinstalling the same or an older version. Every other caller keeps
        the refusal below.
        """
        folder = self._state(slot)
        with _slot_lock(folder):
            target = self.targets[slot]
            if not target.is_file() or target.resolve() != target:
                raise ValueError(f'{slot} executable is missing or redirected at {target}.')
            actual = _digest(target)
            if sha256 is not None and actual != sha256:
                raise ValueError(f'{slot} executable hash does not match the supplied SHA-256.')
            if (not re.fullmatch(r'[a-f0-9]{40}', commit)
                    or not re.fullmatch(r'[0-9][a-zA-Z0-9.\-]{0,31}', version)):
                raise ValueError('Supply the version and full 40-char git commit SHA.')
            existing = self._receipt(slot, 'installed')
            if (existing and existing.get('version') == version and existing.get('sha256') != actual
                    and not replace_same_version):
                raise ValueError(
                    f'{slot} {version} is already recorded with a different executable SHA-256; bump the version first.'
                )
            runtime = target.parent / '_internal'
            receipt = {
                'tool': slot,
                'version': version,
                'commit': commit,
                'sha256': actual,
                'runtime_sha256': runtime_digest(runtime) if runtime.is_dir() else None,
            }
            if dirty:
                receipt['dirty'] = True
            path = folder / 'installed.json'
            _write_receipt(path, receipt)
            self.add_to_catalog(receipt)
            return path


def main():
    import main as hub

    parser = argparse.ArgumentParser(description='Stage a reviewed build for an existing SNAP HQ tool.')
    parser.add_argument('tool', choices=sorted(hub._tool_launch_paths()))
    parser.add_argument('executable')
    parser.add_argument('--version', required=True)
    parser.add_argument('--commit', required=True)
    parser.add_argument('--sha256', required=True)
    args = parser.parse_args()
    try:
        path = hub._pending_builds().stage(args.tool, args.executable, args.version, args.commit, args.sha256)
    except (OSError, ValueError) as exc:
        parser.exit(1, f'{exc}\n')
    print(f'{args.tool} {args.version} staged at {path}.')


if __name__ == '__main__':
    main()

# ===== SNAPSMACK EOF =====
