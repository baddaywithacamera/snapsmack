# -*- mode: python ; coding: utf-8 -*-
# UNZUCKER's Windows recipe is command-line flags inside build.bat, so unlike the
# other apps there is no spec to share. Keep this list in step with that file.
# SNAPSMACK_EOF_HEADER
import os, runpy
_src = os.path.normpath(os.path.join(SPECPATH, '..', '..', 'unzucker'))
_shared = os.path.normpath(os.path.join(_src, '..', '_shared'))
a = Analysis([os.path.join(_src, 'main.py')], pathex=[_src, _shared],
             hiddenimports=['tkinter', 'tkinter.ttk', 'PIL', 'PIL.Image', 'PIL.ImageTk', 'piexif',
                            'snap_connections', 'snap_profiles', 'snap_creds', 'snap_home',
                            'snap_site_settings', 'snap_vault'])
exe = EXE(PYZ(a.pure), a.scripts, a.binaries, a.datas, name='unzucker', console=False)
_meta = runpy.run_path(os.path.join(SPECPATH, '..', 'desktop_version.py'))
_meta['write_sidecar'](exe.name, _meta['read_python_version'](os.path.join(_src, 'main.py')))
# ===== SNAPSMACK EOF =====
