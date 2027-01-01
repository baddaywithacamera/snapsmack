"""First code to run inside every native Linux build.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.
"""

import os
import sys

# The tool family's default home is C:\snapsmack. On Linux it is ~/snapsmack,
# and every tool started from here inherits the same answer.
if not os.environ.get("SNAPSMACK_HOME", "").strip():
    os.environ["SNAPSMACK_HOME"] = os.path.join(os.path.expanduser("~"), "snapsmack")

# An AppImage runs from a read-only mount that vanishes when the app closes. Tools
# that keep files beside the program, start themselves again, or write a schedule
# or start-at-login entry all ask sys.executable where they live, so answer with
# the real installed file, as on Windows.
_image, _mount = os.environ.get("APPIMAGE", ""), os.environ.get("APPDIR", "")
if _image and _mount and sys.executable.startswith(os.path.join(_mount, "")):
    sys.executable = os.path.abspath(_image)

# The launcher points the library path at this app's own bundled copies. This
# process has already loaded what it needs; anything it starts (a file manager,
# a RAW editor, another SNAPSMACK app) must use its own libraries.
_original = os.environ.pop("LD_LIBRARY_PATH_ORIG", None)
if _original:
    os.environ["LD_LIBRARY_PATH"] = _original
else:
    os.environ.pop("LD_LIBRARY_PATH", None)

# ===== SNAPSMACK EOF =====
