import os
from PyInstaller.utils.hooks import collect_submodules
root=os.path.abspath('.')
a=Analysis(['gyss_qt.py'],pathex=[root,os.path.abspath('../_shared')],binaries=[],datas=[(os.path.join(root,'src-tauri','icons','icon.ico'),'.')],hiddenimports=collect_submodules('cryptography')+['app_cli','gyss_api','snap_cli','snap_connections','snap_creds','snap_enrichment_cache','snap_home','snap_hq_gate','snap_library','snap_paths','snap_profiles','snap_session_gate','snap_site_scope','snap_stepup','snap_vault'],hookspath=[],hooksconfig={},runtime_hooks=[],excludes=[],noarchive=False)
pyz=PYZ(a.pure)
from pathlib import Path as _desktop_path
from runpy import run_path as _desktop_run_path

_desktop_metadata = _desktop_run_path(str(_desktop_path(SPECPATH).parent / '_build' / 'desktop_version.py'))
_desktop_version = _desktop_metadata['read_python_version'](_desktop_path(SPECPATH) / '_version.py', 'BUILD_VERSION')

exe=EXE(pyz,a.scripts,a.binaries,a.datas,[],version=_desktop_metadata['windows_resource'](_desktop_version, 'GET YOUR SHIT SORTED'), name='GET YOUR SHIT SORTED',debug=False,bootloader_ignore_signals=False,strip=False,upx=True,console=False,icon=os.path.join(root,'src-tauri','icons','icon.ico'))

_desktop_metadata['write_sidecar'](exe.name, _desktop_version)

# ===== SNAPSMACK EOF =====
