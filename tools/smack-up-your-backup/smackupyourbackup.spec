# -*- mode: python ; coding: utf-8 -*-
# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.
# Generic PyInstaller spec for Smack Up Your Backup.
# The version resource comes from BUILD_VERSION in _version.py. build.bat also sets
# SUYB_BUILD_VER from it (changelog-checked, never bumped; SS-1419). One spec for every build — no per-version
# copies. Falls back to "dev" when run directly without the env var.
import sys, os
sys.setrecursionlimit(sys.getrecursionlimit() * 5)

# Absolute path to the directory containing this spec and all .py source files.
_src = SPECPATH
_ver = os.environ.get('SUYB_BUILD_VER', 'dev')

# Bundle the shared tools/_shared modules (snap_home, snap_paths, …) that config.py
# imports dynamically by bare name after a sys.path insert. PyInstaller can't follow
# that, so include them explicitly — flat next to the exe modules — or the C:\snapsmack
# layout silently falls back to next-to-exe on the frozen build.
import glob as _glob
_shared_dir   = os.path.normpath(os.path.join(_src, '..', '_shared'))
_shared_files = _glob.glob(os.path.join(_shared_dir, '*.py'))
_shared_data  = [(f, '.') for f in _shared_files]
_shared_mods  = [os.path.splitext(os.path.basename(f))[0] for f in _shared_files]

# EXIT PACKAGE: bundle TAKE YOUR SHIT WITH YOU's engine into a tyswy/ folder inside the
# exe. exit_package.py appends sys._MEIPASS/tyswy to sys.path at runtime, so these ride
# as plain .py data files (no hidden-import juggling) plus the schema it validates against.
_tyswy_dir   = os.path.normpath(os.path.join(_src, '..', 'take-your-shit-with-you'))
_tyswy_data  = [(f, 'tyswy') for f in _glob.glob(os.path.join(_tyswy_dir, '*.py'))
                if os.path.basename(f) not in ('main.py', 'bump_version.py')]
if os.path.isdir(os.path.join(_tyswy_dir, 'schema')):
    _tyswy_data.append((os.path.join(_tyswy_dir, 'schema'), 'tyswy/schema'))

a = Analysis(
    ['suyb_launcher.py'],
    pathex=[_src, _shared_dir],
    binaries=[],
    # Explicitly bundle every local .py file so PyInstaller cannot miss them.
    datas=[
        (os.path.join(_src, '..', 'hub', 'icons', 'suyb.ico'), 'assets'),
        (os.path.join(_src, 'audit_engine.py'),       '.'),
        (os.path.join(_src, 'exit_package.py'),       '.'),
        (os.path.join(_src, 'backup_engine.py'),      '.'),
        (os.path.join(_src, 'b2_integrity.py'),       '.'),
        (os.path.join(_src, 'batch_job.py'),          '.'),
        (os.path.join(_src, 'checkpoint.py'),         '.'),
        (os.path.join(_src, 'cloud_client.py'),       '.'),
        (os.path.join(_src, 'cloud_manifest.py'),     '.'),
        (os.path.join(_src, 'cloud_sync_engine.py'),  '.'),
        (os.path.join(_src, 'config.py'),             '.'),
        (os.path.join(_src, 'coverage_engine.py'),    '.'),
        (os.path.join(_src, 'file_matcher.py'),       '.'),
        (os.path.join(_src, 'ftp_client.py'),         '.'),
        (os.path.join(_src, 'sftp_client.py'),        '.'),
        (os.path.join(_src, 'http_file_client.py'),   '.'),
        (os.path.join(_src, 'transport.py'),          '.'),
        (os.path.join(_src, 'hub_discovery.py'),      '.'),
        (os.path.join(_src, 'manifest_reader.py'),    '.'),
        (os.path.join(_src, 'path_safety.py'),        '.'),
        (os.path.join(_src, 'profile_manager.py'),    '.'),
        (os.path.join(_src, 'secret_vault.py'),       '.'),
        (os.path.join(_src, 'report_writer.py'),      '.'),
        (os.path.join(_src, 'restore_engine.py'),     '.'),
        (os.path.join(_src, 'scheduler.py'),          '.'),
        (os.path.join(_src, 'slap_happy.py'),         '.'),
        (os.path.join(_src, 'sync_manager.py'),       '.'),
        (os.path.join(_src, 'sync_manifest.py'),      '.'),
        (os.path.join(_src, 'suyb_qt.py'), '.'),
        (os.path.join(_src, 'suyb_qt_common.py'), '.'),
        (os.path.join(_src, 'suyb_qt_audit.py'), '.'),
        (os.path.join(_src, 'suyb_qt_cloudsync.py'), '.'),
        (os.path.join(_src, 'suyb_qt_credentials.py'), '.'),
        (os.path.join(_src, 'suyb_qt_manage.py'), '.'),
        (os.path.join(_src, 'suyb_qt_profiles.py'), '.'),
        (os.path.join(_src, 'suyb_qt_schedule.py'), '.'),
        (os.path.join(_src, 'suyb_qt_settings.py'), '.'),
        (os.path.join(_src, 'suyb_qt_slaphappy.py'), '.'),
        (os.path.join(_src, 'credential_store.py'), '.'),
        (os.path.join(_src, 'os_schedule.py'), '.'),
        (os.path.join(_src, 'headless.py'), '.'),
        (os.path.join(_src, 'ftps_pins.py'), '.'),
    ] + _shared_data + _tyswy_data,
    hiddenimports=_shared_mods + [
        # UI
        'PySide6', 'PySide6.QtCore', 'PySide6.QtGui', 'PySide6.QtWidgets',
        # Network
        'requests',
        # HTTP media transport (lazy-imported inside backup_engine Stage 3)
        'http_file_client',
        # SFTP transport (paramiko + its crypto backends — dynamic imports)
        'paramiko', 'cryptography', 'cffi', 'nacl', 'bcrypt',
        # Google Drive
        'googleapiclient', 'google.auth', 'google.auth.transport.requests',
        'google.oauth2.credentials', 'google_auth_oauthlib.flow',
        'googleapiclient.discovery', 'googleapiclient.http',
        # System tray — pystray's Windows backend is imported dynamically;
        # name it explicitly or PyInstaller drops it and the icon never appears.
        'pystray', 'pystray._win32', 'pystray._base', 'pystray._util',
        'PIL', 'PIL.Image', 'PIL.ImageDraw',
        # MSAL (OneDrive auth)
        'msal',
        # Credential vault (SECAUDIT 037) + machine keychain for unattended runs.
        # keyring discovers backends via entry points, which PyInstaller misses —
        # name the backends explicitly so the frozen build can reach the keychain.
        'keyring', 'keyring.backends', 'keyring.backends.Windows',
        'keyring.backends.macOS', 'keyring.backends.SecretService',
        'keyring.backends.fail', 'keyring.backends.chainer',
        # Local modules
        'secret_vault',
        'audit_engine',
        'backup_engine',
        'b2_integrity',
        'batch_job',
        'checkpoint',
        'cloud_client',
        'cloud_manifest',
        'cloud_sync_engine',
        'config',
        'coverage_engine',
        'file_matcher',
        'ftp_client',
        'sftp_client',
        'transport',
        'hub_discovery',
        'manifest_reader',
        'path_safety',
        'profile_manager',
        'report_writer',
        'restore_engine',
        'scheduler',
        'slap_happy',
        'sync_manager',
        'sync_manifest',
        'suyb_qt',
        'suyb_qt_common',
        'suyb_qt_audit',
        'suyb_qt_cloudsync',
        'suyb_qt_credentials',
        'suyb_qt_manage',
        'suyb_qt_profiles',
        'suyb_qt_schedule',
        'suyb_qt_settings',
        'suyb_qt_slaphappy',
        'credential_store',
        'os_schedule',
        'headless',
        'ftps_pins',
        'exit_package',
    ],
    excludes=[
        # AI file matching — optional, too large to bundle (several GB)
        'sentence_transformers',
        'torch', 'torchvision', 'torchaudio',
        'transformers', 'tokenizers', 'huggingface_hub',
        'scipy', 'sklearn', 'scikit_learn',
        'numpy', 'pandas', 'matplotlib',
        'numba', 'llvmlite',
        'fsspec', 'pyarrow',
        'IPython', 'ipykernel', 'notebook',
        'pytest', 'setuptools', 'pkg_resources',
        'jinja2', 'pygments',
    ],
    hookspath=[],
    hooksconfig={},
    runtime_hooks=[],
    noarchive=False,
    optimize=0,
)
pyz = PYZ(a.pure)

# ── Windows version resource ─────────────────────────────────────────────────
# Without this the exe carries NO version at all: Properties > Details is blank,
# and there is no way to tell 0.7.45 from 0.7.46 on disk. SUYB had never had one
# (checked 2026-09-23 — the installed exe's FileVersion was empty). Generated
# here from SUYB_BUILD_VER so it can never drift from the exe's name.
_vparts = [int(x) for x in _ver.split('.') if x.isdigit()]
while len(_vparts) < 4:
    _vparts.append(0)
_vt = tuple(_vparts[:4])
_version_file = os.path.join(os.path.dirname(os.path.abspath(SPECPATH)), 'suyb_version_info.txt')
with open(_version_file, 'w', encoding='utf-8') as _fh:
    _fh.write(f"""# Auto-generated by smackupyourbackup.spec — do not edit.
VSVersionInfo(
  ffi=FixedFileInfo(
    filevers={_vt}, prodvers={_vt},
    mask=0x3f, flags=0x0, OS=0x40004, fileType=0x1, subtype=0x0, date=(0, 0)
  ),
  kids=[
    StringFileInfo([
      StringTable('040904B0', [
        StringStruct('CompanyName', 'SnapSmack'),
        StringStruct('FileDescription', 'SMACK UP YOUR BACKUP - site backup and restore'),
        StringStruct('FileVersion', '{_ver}'),
        StringStruct('InternalName', 'smackupyourbackup'),
        StringStruct('OriginalFilename', 'suyb.exe'),
        StringStruct('ProductName', 'SMACK UP YOUR BACKUP'),
        StringStruct('ProductVersion', '{_ver}'),
        StringStruct('LegalCopyright', '(c) Sean McCormick'),
      ])
    ]),
    VarFileInfo([VarStruct('Translation', [1033, 1200])])
  ]
)
""")

from pathlib import Path as _desktop_path
from runpy import run_path as _desktop_run_path

_desktop_metadata = _desktop_run_path(str(_desktop_path(SPECPATH).parent / '_build' / 'desktop_version.py'))
_desktop_version = _desktop_metadata['read_python_version'](_desktop_path(SPECPATH) / '_version.py', 'BUILD_VERSION')

exe = EXE(
    pyz,
    a.scripts,
    [],
    exclude_binaries=True,
    name='suyb',
    debug=False,
    bootloader_ignore_signals=False,
    strip=False,
    upx=False,
    console=False,          # debug output goes to suyb-debug.log next to the exe
    disable_windowed_traceback=False,
    argv_emulation=False,
    target_arch=None,
    codesign_identity=None,
    entitlements_file=None,
    icon=os.path.join(_src, '..', 'hub', 'icons', 'suyb.ico'),
    version=_desktop_metadata['windows_resource'](_desktop_version, 'SMACK UP YOUR BACKUP', _version_file),
)

coll = COLLECT(
    exe,
    a.binaries,
    a.datas,
    strip=False,
    upx=False,
    upx_exclude=[],
    name='suyb',
)

_desktop_metadata['write_sidecar'](_desktop_path(coll.name) / _desktop_path(exe.name).name, _desktop_version)

# ===== SNAPSMACK EOF =====
