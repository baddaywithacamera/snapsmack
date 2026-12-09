"""Read-only web log sources shared by SUYB and LOG FLOGGER.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""
from contextlib import contextmanager
import ftplib
import getpass
import io
from pathlib import Path, PurePosixPath
import re
import sys
import time


_MAX_REMOTE_BYTES = 128 * 1024 * 1024


def _kind(filename, site, dedicated):
    name = filename.lower()
    rotation = r'(?:\.\d+|[.-]\d{4}-\d{2}(?:-\d{2})?|-[a-z]{3}-\d{4})?(?:\.gz)?'
    named_access = re.escape(site) + r'(?:-ssl_log)?' + rotation
    if re.fullmatch(named_access, name):
        return 'access'
    prefix = r'(?:' + re.escape(site) + r'[-_.])?' if dedicated else re.escape(site) + r'[-_.]'
    match = re.fullmatch(prefix + r'(access|error)(?:\.log|_log)?' + rotation, name)
    return match[1] if match else None


def _confirm(message, host):
    if not sys.stdin.isatty():
        return False
    print(message, file=sys.stderr)
    print(f'Type {host} to accept:', file=sys.stderr, flush=True)
    return sys.stdin.readline().strip() == host


def _certificate(host, port, previous, offered, confirm):
    return confirm(
        f'FTPS certificate on {host}:{port}\nRemembered: {previous or "none"}\n'
        f'Offered SHA-256: {offered}\nConfirm this fingerprint with your hosting provider.',
        host,
    )


class _Buffer(io.BytesIO):
    def __init__(self, max_bytes=_MAX_REMOTE_BYTES):
        super().__init__()
        self.max_bytes = max_bytes

    def write(self, data):
        if self.max_bytes and self.tell() + len(data) > self.max_bytes:
            raise OSError('The remote log exceeds the in-memory size limit.')
        return super().write(data)


class Local:
    def list(self, directory):
        return [p.name for p in Path(directory).iterdir() if p.is_file() and not p.is_symlink()]

    def open(self, path):
        return Path(path).open('rb')


class SharedHost:
    def __init__(self, client, source, max_bytes=_MAX_REMOTE_BYTES):
        self.client = client
        self.source = source
        self.max_bytes = max_bytes

    def list(self, directory):
        if self.source == 'sftp':
            return self.client._sftp.listdir(directory)
        return [PurePosixPath(p).name for p in self.client._ftp.nlst(directory)]

    def open(self, path):
        if self.source == 'sftp':
            return self.client._sftp.open(path, 'rb')
        buffer = _Buffer(self.max_bytes)
        self.client._ftp.retrbinary('RETR ' + path, buffer.write)
        buffer.seek(0)
        return buffer


class ProxVox:
    def __init__(self, args):
        sys.path.insert(0, str(Path(args.proxvox_dir).resolve()))
        from proxvox.audit import AuditBuffer
        from proxvox.root_read import RootReadBroker
        from proxvox.broker import Refused
        from proxvox.session_access import call
        from snap_home import log_path

        self.call = call
        self.require_session()
        self.reader = RootReadBroker(args.host, 'proxvox-root-ro',
                                     AuditBuffer(log_path('proxvox', 'web-read')))
        self.vmid = args.container
        self.site = args.site.lower().rstrip('.')
        self.days = args.days
        max_mb = getattr(args, 'max_file_mb', None)
        self.max_bytes = _MAX_REMOTE_BYTES if max_mb is None else (int(max_mb) * 1024 * 1024 if int(max_mb) > 0 else 0)
        self.refused = Refused

    def require_session(self):
        for attempt in range(4):
            try:
                status = self.call({'operation': 'status'})
            except Exception as exc:
                if getattr(exc, 'winerror', None) != 231 or attempt == 3:
                    raise RuntimeError('Could not reach the PROX VOX authorization window.') from exc
                time.sleep(0.2 * (attempt + 1))
                continue
            if not status.get('ok') or status['data']['seconds_remaining'] <= 0:
                raise RuntimeError('Open an active PROX VOX authorization window.')
            return

    def list(self, directory):
        try:
            return self.reader.listdir(directory, vmid=self.vmid)
        except self.refused as exc:
            # The older wrapper cannot list containers with GNU find's NUL
            # format. Use metadata on the standard named rotations only.
            if directory != '/var/log/apache2' or 'embedded null byte' not in str(exc):
                raise OSError('Log folder unavailable through PROX VOX.') from exc
            names = []
            suffixes = ['', '.1', *(f'.{i}.gz' for i in range(2, min(self.days + 2, 367)))]
            for kind in ('access', 'error'):
                for suffix in suffixes:
                    name = f'{self.site}-{kind}.log{suffix}'
                    try:
                        info = self.reader.stat(directory + '/' + name, vmid=self.vmid)
                    except self.refused:
                        continue
                    if info.get('kind') in ('regular file', 'regular empty file'):
                        names.append(name)
            return names

    def open(self, path):
        self.require_session()
        buffer = _Buffer(self.max_bytes)
        try:
            result = self.reader.read_to(path, buffer, vmid=self.vmid)
        except self.refused as exc:
            raise OSError('Log file unavailable through PROX VOX.') from exc
        if isinstance(result, dict):
            raise OSError('PROX VOX did not return log contents.')
        buffer.seek(0)
        return buffer


@contextmanager
def source_for(args):
    if args.source == 'local':
        yield Local()
        return
    if args.source == 'proxvox':
        yield ProxVox(args)
        return

    confirm = getattr(args, 'confirm_host', _confirm)
    secret = getattr(args, 'prompt_secret', None)
    profile = {}
    if args.profile:
        from profile_manager import load_profile
        import secret_vault
        if not re.fullmatch(r'[A-Za-z0-9 _.-]+', args.profile) or args.profile in ('.', '..'):
            raise ValueError('Choose an existing SUYB profile by name.')
        profile = load_profile(args.profile) or {}
        if not profile:
            raise ValueError('No matching SUYB profile was found.')
        if profile.get('_unreadable_credentials') and (secret or sys.stdin.isatty()):
            password = secret('SUYB vault passphrase') if secret else getpass.getpass('SUYB vault passphrase: ')
            if password and secret_vault.unlock(password):
                profile = load_profile(args.profile) or {}
        if profile.get('_unreadable_credentials') or not profile:
            raise ValueError('The SUYB profile credentials could not be unlocked.')

    host = args.host or profile.get('ftp_host')
    user = args.user or profile.get('ftp_user')
    if not host or not user:
        raise ValueError('Provide a host and login, or an existing SUYB profile.')
    if args.source == 'ftp' and not confirm(
            f'Plain FTP sends the login and logs to {host} unencrypted.', host):
        raise RuntimeError('Plain FTP was not approved for this host.')
    if profile and (args.host or args.user or args.port):
        raise ValueError('Use a saved profile as configured, or enter credentials for a different endpoint.')

    password = profile.get('ftp_pass') or profile.get('ftp_password') or ''
    key_file = args.sftp_key or profile.get('sftp_key_file') or ''
    if not password and not key_file:
        if not secret and not sys.stdin.isatty():
            raise ValueError('Enter this login interactively or use an existing SUYB profile.')
        password = secret('Web log password') if secret else getpass.getpass('Web log password: ')
        if not password:
            raise ValueError('A password is needed for this login.')

    from transport import make_client
    connection = {**profile, 'ftp_host': host, 'ftp_user': user, 'ftp_pass': password,
                  'ftp_port': args.port or profile.get('ftp_port'),
                  'ftp_ssl': args.source == 'ftps', 'ftp_verify_cert': not args.trust_certificate,
                  'transport': 'sftp' if args.source == 'sftp' else 'ftp',
                  'sftp_key_file': key_file}
    options = {'transfer_delay': 0}
    if args.source == 'ftps':
        options['confirm_certificate'] = lambda *cert: _certificate(*cert, confirm)
    client = make_client(connection, **options)
    try:
        client.connect()
        yield SharedHost(client, args.source)
    finally:
        client.disconnect()


def discover_site_logs(source, site, directory=None):
    preferred = [directory] if directory else ['/logs', '/access-logs', '/domlogs', '/var/log/apache2']
    for base in preferred:
        for folder in (str(PurePosixPath(base) / site), base):
            try:
                names = set(source.list(folder))
            except (OSError, ftplib.Error):
                continue
            files = []
            dedicated = PurePosixPath(folder).name == site
            for name in sorted(names):
                if name.endswith('.gz') and name[:-3] in names:
                    continue
                if PurePosixPath(name).name != name or any(ord(ch) < 32 for ch in name):
                    continue
                kind = _kind(name, site, dedicated)
                if kind:
                    files.append((kind, str(PurePosixPath(folder) / name)))
            if files:
                return files
    return []


# ===== SNAPSMACK EOF =====
