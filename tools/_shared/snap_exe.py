"""Program file names per operating system, for tools that launch each other.

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.

Windows programs are named "<name>.exe". The native Linux builds install in the
same folders under the same names with no suffix.
"""

import os


def program(name):
    """'coldsnap' -> 'coldsnap.exe' on Windows, 'coldsnap' everywhere else."""
    return name + ".exe" if os.name == "nt" else name


def venv_python(venv):
    """The interpreter inside a virtual environment on this system."""
    parts = ("Scripts", "python.exe") if os.name == "nt" else ("bin", "python")
    return os.path.join(venv, *parts)

# ===== SNAPSMACK EOF =====
