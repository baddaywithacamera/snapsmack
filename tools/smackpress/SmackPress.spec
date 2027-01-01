# -*- mode: python ; coding: utf-8 -*-


a = Analysis(
    ['smackpress_qt_launcher.py'],
    pathex=['../coldsnap', 'smackpress', '../_shared'],
    binaries=[],
    # COLD SNAP's editor, used here, draws its mosaic preview with the CMS engines
    # in QtWebEngine and imports it at startup; excluding it stops SMACKPRESS opening.
    datas=[('../../assets/js/' + name, 'preview_engines/js') for name in
           ('ss-engine-mosaic.js', 'ss-engine-columns.js', 'ss-engine-rows.js')] +
          [('../../assets/css/' + name, 'preview_engines/css') for name in
           ('ss-engine-mosaic.css', 'ss-engine-scroll-wall.css')] +
          [('../coldsnap/assets/coldsnap-mosaic-preview.js', 'assets')],
    hiddenimports=['app_cli', 'snap_cli', 'snap_connections', 'snap_profiles', 'snap_creds', 'snap_home', 'snap_hq_gate', 'snap_paths', 'snap_session_gate', 'snap_site_settings', 'snap_stepup', 'snap_vault', 'snap_single_instance', 'snap_imgsafe', 'sumna_offline', 'sumna_post', 'coldsnap_qt'],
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
    a.binaries,
    a.datas,
    [],
    version=_desktop_metadata['windows_resource'](_desktop_version, 'SMACKPRESS'), name='SmackPress',
    debug=False,
    bootloader_ignore_signals=False,
    strip=False,
    upx=True,
    upx_exclude=[],
    runtime_tmpdir=None,
    console=False,
    disable_windowed_traceback=False,
    argv_emulation=False,
    target_arch=None,
    codesign_identity=None,
    entitlements_file=None,
)

_desktop_metadata['write_sidecar'](exe.name, _desktop_version)

# ===== SNAPSMACK EOF =====
