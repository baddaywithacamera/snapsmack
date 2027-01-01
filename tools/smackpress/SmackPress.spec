# -*- mode: python ; coding: utf-8 -*-
# SMACKPRESS runs COLD SNAP's editor, so it needs what that editor needs: the web
# engine and the CMS's own mosaic files. Keep this in step with
# ../coldsnap/coldsnap-qt.spec. Like COLD SNAP it is a folder, not one file: one
# file would unpack the whole web engine each time the program starts.
import os

_cms_assets = os.path.join(SPECPATH, '..', '..', 'assets')
_preview_engines = [
    (os.path.join(_cms_assets, 'js', name), 'preview_engines/js')
    for name in ('ss-engine-mosaic.js', 'ss-engine-columns.js', 'ss-engine-rows.js')
] + [
    (os.path.join(_cms_assets, 'css', name), 'preview_engines/css')
    for name in ('ss-engine-mosaic.css', 'ss-engine-scroll-wall.css')
] + [(os.path.join(SPECPATH, '..', 'coldsnap', 'assets', 'coldsnap-mosaic-preview.js'), 'assets')]

a = Analysis(
    ['smackpress_qt_launcher.py'],
    pathex=['../coldsnap', 'smackpress', '../_shared'],
    binaries=[],
    datas=_preview_engines,
    hiddenimports=['app_cli', 'snap_cli', 'snap_connections', 'snap_profiles', 'snap_creds', 'snap_home', 'snap_hq_gate', 'snap_paths', 'snap_session_gate', 'snap_site_settings', 'snap_stepup', 'snap_vault', 'snap_single_instance', 'snap_imgsafe', 'sumna_offline', 'sumna_post', 'coldsnap_qt',
                   'PySide6.QtWebEngineCore', 'PySide6.QtWebEngineWidgets'],
    hookspath=[],
    hooksconfig={},
    runtime_hooks=[],
    excludes=[
        'tkinter',
        'torch', 'torchvision', 'torchaudio', 'tensorflow', 'keras',
        'scipy', 'sklearn', 'skimage', 'matplotlib', 'matplotlib.pyplot',
        'transformers', 'tokenizers', 'huggingface_hub', 'timm', 'numba',
        'llvmlite', 'pandas', 'numpy.distutils', 'altair', 'streamlit',
        'gradio', 'IPython', 'ipykernel', 'notebook', 'uvicorn', 'fastapi',
        'starlette', 'fsspec', 'pyarrow',
        # With unittest in the bundle, snap_home takes the program for a test run.
        'unittest',
        'PySide6.QtQml', 'PySide6.QtQuick', 'PySide6.Qt3DCore',
        'PySide6.QtMultimedia', 'PySide6.QtCharts', 'PySide6.QtPdf',
    ],
    noarchive=False,
    optimize=0,
)
pyz = PYZ(a.pure)

from pathlib import Path as _desktop_path
from runpy import run_path as _desktop_run_path

_desktop_metadata = _desktop_run_path(str(_desktop_path(SPECPATH).parent / '_build' / 'desktop_version.py'))
_desktop_version = _desktop_metadata['read_python_version'](_desktop_path(SPECPATH) / 'smackpress/__init__.py', '__version__')

exe = EXE(
    pyz,
    a.scripts,
    [],
    exclude_binaries=True,
    version=_desktop_metadata['windows_resource'](_desktop_version, 'SMACKPRESS'), name='SmackPress',
    debug=False,
    bootloader_ignore_signals=False,
    strip=False,
    upx=False,
    console=False,
    disable_windowed_traceback=False,
    argv_emulation=False,
    target_arch=None,
    codesign_identity=None,
    entitlements_file=None,
)

coll = COLLECT(
    exe,
    a.binaries,
    a.datas,
    strip=False,
    upx=False,
    upx_exclude=[],
    name='SmackPress',
)

_desktop_metadata['write_sidecar'](_desktop_path(coll.name) / _desktop_path(exe.name).name, _desktop_version)

# ===== SNAPSMACK EOF =====
