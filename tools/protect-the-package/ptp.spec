# -*- mode: python ; coding: utf-8 -*-
# PyInstaller spec for PROTECT THE PACKAGE (ptp.exe)

block_cipher = None

a = Analysis(
    ['main.py'],
    pathex=['.', '../_shared'],
    binaries=[],
    datas=[],
    hiddenimports=['nacl', 'nacl.signing', 'nacl.bindings'],
    hookspath=[],
    hooksconfig={},
    runtime_hooks=[],
    excludes=[],
    win_no_prefer_redirects=False,
    win_private_assemblies=False,
    cipher=block_cipher,
    noarchive=False,
)
pyz = PYZ(a.pure, a.zipped_data, cipher=block_cipher)
exe = EXE(
    pyz,
    a.scripts,
    a.binaries,
    a.zipfiles,
    a.datas,
    [],
    name='ptp',
    debug=False,
    bootloader_ignore_signals=False,
    strip=False,
    upx=True,
    upx_exclude=[],
    runtime_tmpdir=None,
    console=False,
)
