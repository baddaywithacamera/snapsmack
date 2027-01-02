# SNAPSMACK_EOF_HEADER
#     # ===== SNAPSMACK EOF =====
# Last non-empty line of this file MUST match the line above.
# Missing or different = truncated/corrupted. Restore before saving.
"""
PROTECT YOUR PACKAGE (PTP) — Desktop Release Packager (SS-1523).

Launched from SNAP HQ. Builds SnapSmack core release ZIPs from a named Git
tag or commit using the exact smack-central/sc-release.php exclusion and
SMACKBACK manifest rules, and signs locally using keys read from the OS
keyring (Ed25519 now, reserved post-quantum slot for SS-1842).

NO key generation, NO real keys bundled, NO upload path.
"""

from __future__ import annotations

import json
import os
import re
import sys
from pathlib import Path

_HERE = os.path.dirname(os.path.abspath(__file__))
_SHARED = os.path.abspath(os.path.join(_HERE, "..", "_shared"))
for _p in (_HERE, _SHARED):
    if _p not in sys.path:
        sys.path.insert(0, _p)

from PySide6.QtCore import Qt
from PySide6.QtWidgets import (
    QApplication,
    QCheckBox,
    QComboBox,
    QFileDialog,
    QFormLayout,
    QGroupBox,
    QHBoxLayout,
    QLabel,
    QLineEdit,
    QMainWindow,
    QMessageBox,
    QPushButton,
    QTextEdit,
    QVBoxLayout,
    QWidget,
)

from _version import BUILD_VERSION
from ptp_dual_output import DualReleaseMetadata, build_dual_manifests, write_dual_manifests
from ptp_keyring import default_keyring
from ptp_packager import (
    build_release_from_git,
    list_git_tags,
)
from ptp_signing import (
    MultiAlgorithmSigner,
)

try:
    import snap_home
    _DEFAULT_OUT = snap_home.app_out_dir("protect-the-package")
except Exception:
    _DEFAULT_OUT = os.path.join(os.path.expanduser("~"), "snapsmack-ptp-out")


APP_TITLE = "PROTECT YOUR PACKAGE"


class ProtectThePackageWindow(QMainWindow):
    """Main desktop window for PROTECT YOUR PACKAGE (PTP)."""

    def __init__(self) -> None:
        super().__init__()
        self.setWindowTitle(f"{APP_TITLE} — v{BUILD_VERSION}")
        self.resize(760, 620)
        self._keyring = default_keyring()
        self._signer = MultiAlgorithmSigner()

        root = QWidget(self)
        self.setCentralWidget(root)
        layout = QVBoxLayout(root)
        layout.setContentsMargins(16, 16, 16, 16)
        layout.setSpacing(12)

        hdr = QLabel(f"{APP_TITLE} (PTP) v{BUILD_VERSION}")
        heading_font = hdr.font()
        heading_font.setPixelSize(18)
        heading_font.setBold(True)
        hdr.setFont(heading_font)
        layout.addWidget(hdr)

        sub = QLabel(
            "Local release packager (sc-release.php parity). "
            "Reads signing keys from OS keyring only. No upload path."
        )
        sub.setWordWrap(True)
        layout.addWidget(sub)

        # Source & Target Group
        src_box = QGroupBox("Release Source & Output")
        src_form = QFormLayout(src_box)

        repo_row = QHBoxLayout()
        default_repo = os.path.abspath(os.path.join(_HERE, "..", ".."))
        self.repo_edit = QLineEdit(default_repo)
        repo_btn = QPushButton("Browse…")
        repo_btn.clicked.connect(self._browse_repo)
        repo_row.addWidget(self.repo_edit)
        repo_row.addWidget(repo_btn)
        src_form.addRow("Git Repo:", repo_row)

        ref_row = QHBoxLayout()
        self.ref_combo = QComboBox()
        self.ref_combo.setEditable(True)
        refresh_btn = QPushButton("Load Tags")
        refresh_btn.clicked.connect(self._load_tags)
        ref_row.addWidget(self.ref_combo, 1)
        ref_row.addWidget(refresh_btn)
        src_form.addRow("Tag / Commit:", ref_row)

        self.dist_combo = QComboBox()
        self.dist_combo.addItems(["blog", "fedistructure"])
        src_form.addRow("Distribution:", self.dist_combo)

        self.version_edit = QLineEdit()
        self.version_edit.setPlaceholderText("Defaults to the release tag")
        src_form.addRow("Stamp Version:", self.version_edit)
        self.version_full_edit = QLineEdit()
        self.version_full_edit.setPlaceholderText("Defaults to Alpha and the version")
        src_form.addRow("Version Full:", self.version_full_edit)
        self.codename_edit = QLineEdit()
        src_form.addRow("Codename:", self.codename_edit)

        out_row = QHBoxLayout()
        self.out_edit = QLineEdit(_DEFAULT_OUT)
        out_btn = QPushButton("Browse…")
        out_btn.clicked.connect(self._browse_out)
        out_row.addWidget(self.out_edit)
        out_row.addWidget(out_btn)
        src_form.addRow("Output Dir:", out_row)

        layout.addWidget(src_box)

        # Signing & Keyring Group
        sig_box = QGroupBox("Signing & OS Keyring (Read-Only Lookup)")
        sig_form = QFormLayout(sig_box)

        self.sign_chk = QCheckBox("Sign built package locally using OS keyring (writes TEST DRAFT sidecars)")
        self.sign_chk.setChecked(False)
        sig_form.addRow(self.sign_chk)

        key_row = QHBoxLayout()
        self.key_id_edit = QLineEdit("release-ed25519")
        check_key_btn = QPushButton("Check Keyring")
        check_key_btn.clicked.connect(self._check_keyring)
        key_row.addWidget(self.key_id_edit)
        key_row.addWidget(check_key_btn)
        sig_form.addRow("Ed25519 Key ID:", key_row)

        pq_row = QHBoxLayout()
        self.pq_key_id_edit = QLineEdit("release-slh-dsa-192s")
        check_pq_btn = QPushButton("Check PQ Key")
        check_pq_btn.clicked.connect(self._check_pq_keyring)
        pq_row.addWidget(self.pq_key_id_edit)
        pq_row.addWidget(check_pq_btn)
        sig_form.addRow("SLH-DSA Key ID:", pq_row)

        algs = ", ".join(self._signer.registered_algorithms())
        self.alg_label = QLabel(
            f"Registered slots: {algs} (Ed25519 + SLH-DSA-SHA2-192s active; ML-DSA-65 reserved)"
        )
        self.alg_label.setWordWrap(True)
        sig_form.addRow("Algorithms:", self.alg_label)

        layout.addWidget(sig_box)

        # Actions
        btn_row = QHBoxLayout()
        self.build_btn = QPushButton("Build Package")
        self.build_btn.setMinimumHeight(36)
        self.build_btn.clicked.connect(self._build_package)
        btn_row.addWidget(self.build_btn)
        layout.addLayout(btn_row)

        # Log output
        self.log_view = QTextEdit()
        self.log_view.setReadOnly(True)
        self.log_view.setPlaceholderText("Build and verification output will appear here…")
        layout.addWidget(self.log_view, 1)

        self._load_tags()

    def _log(self, text: str) -> None:
        self.log_view.append(text)

    def _browse_repo(self) -> None:
        d = QFileDialog.getExistingDirectory(self, "Select SnapSmack Git Repository", self.repo_edit.text())
        if d:
            self.repo_edit.setText(d)
            self._load_tags()

    def _browse_out(self) -> None:
        d = QFileDialog.getExistingDirectory(self, "Select Output Directory", self.out_edit.text())
        if d:
            self.out_edit.setText(d)

    def _load_tags(self) -> None:
        repo = self.repo_edit.text().strip()
        if not os.path.isdir(repo):
            return
        tags = list_git_tags(repo, limit=30)
        self.ref_combo.clear()
        if tags:
            self.ref_combo.addItems(tags)
        else:
            self.ref_combo.addItem("HEAD")

    def _check_keyring(self) -> None:
        key_id = self.key_id_edit.text().strip()
        if not self._keyring.available():
            self._log("OS keyring backend is not available on this host.")
            return
        present = self._keyring.get_secret(key_id) is not None
        status = "FOUND in OS keyring" if present else "NOT FOUND in OS keyring"
        self._log(f"Keyring check for '{key_id}': {status}.")

    def _check_pq_keyring(self) -> None:
        pq_id = self.pq_key_id_edit.text().strip()
        if not self._keyring.available():
            self._log("OS keyring backend is not available on this host.")
            return
        present = self._keyring.get_secret(pq_id) is not None
        status = "FOUND in OS keyring" if present else "NOT FOUND in OS keyring"
        self._log(f"PQ keyring check for '{pq_id}': {status}.")

    def _build_package(self) -> None:
        repo = self.repo_edit.text().strip()
        ref = self.ref_combo.currentText().strip()
        dist = self.dist_combo.currentText()
        out_dir = self.out_edit.text().strip()
        stamp = self.version_edit.text().strip()
        version_full = self.version_full_edit.text().strip()
        codename = self.codename_edit.text().strip()

        if not os.path.isdir(repo) or not ref or not out_dir:
            QMessageBox.warning(self, APP_TITLE, "Repository, Git ref, and Output Dir are required.")
            return

        if not stamp and re.fullmatch(r"v\d+\.\d+\.\d+D?", ref):
            stamp = ref[1:]
        if version_full and not stamp:
            QMessageBox.warning(self, APP_TITLE, "Provide a version when overriding Version Full.")
            return
        file_version = stamp or ref
        safe_version = "".join(c if c.isalnum() or c in "._-" else "-" for c in file_version)
        prefix = "snapsmack-fedistructure-" if dist == "fedistructure" else "snapsmack-"
        zip_path = os.path.join(out_dir, f"{prefix}{safe_version}.zip")
        version_full = version_full or (f"Alpha {stamp}" if stamp else ref)
        stamp_tuple = (stamp, version_full) if stamp else None

        self._log(f"Building {dist} package from {ref} → {zip_path}")
        res = build_release_from_git(
            repo,
            ref,
            zip_path,
            distribution=dist,
            stamp_version=stamp_tuple,
            codename=codename,
        )
        if not res.ok:
            self._log(f"BUILD FAILED: {res.message}")
            return

        self._log(
            f"OK: {res.message} | source={res.source_commit[:9]} | size={res.size_bytes} B | "
            f"monitored={res.monitored_count} | sha256={res.checksum_sha256}"
        )
        if res.fedup_path:
            self._log(f"fedup.php, published on its own → {res.fedup_path}")
        if res.publication_dir:
            self._log(f"UNSIGNED publication draft → {res.publication_dir}")

        if self.sign_chk.isChecked():
            key_id = self.key_id_edit.text().strip()
            secret_hex = self._keyring.get_secret(key_id)
            if not secret_hex:
                self._log(f"SIGNING SKIPPED: key_id '{key_id}' not found in OS keyring.")
                return
            pq_key_id = self.pq_key_id_edit.text().strip()
            pq_secret_hex = self._keyring.get_secret(pq_key_id) if pq_key_id else None
            try:
                meta = DualReleaseMetadata(
                    version=stamp or ref,
                    version_full=version_full,
                    commit=res.source_commit,
                    checksum_sha256=res.checksum_sha256,
                    download_size=res.size_bytes,
                    distribution=dist,
                    track="dev" if stamp.upper().endswith("D") else "stable",
                    codename=codename,
                )
                legacy_m, v2_env = build_dual_manifests(
                    meta,
                    ed25519_key_id=key_id,
                    ed25519_secret_key=bytes.fromhex(secret_hex.strip()),
                    pq_key_id=pq_key_id if pq_secret_hex else None,
                    pq_secret_key=bytes.fromhex(pq_secret_hex.strip()) if pq_secret_hex else None,
                    signer=self._signer,
                )
                legacy_path, v2_path = write_dual_manifests(zip_path, legacy_m, v2_env)
                mode_str = "Ed25519 + SLH-DSA-SHA2-192s" if pq_secret_hex else "Ed25519 only (no PQ key in keyring)"
                self._log(f"SIGNED locally TEST DRAFT ({mode_str}) → {legacy_path} & {v2_path}")
            except Exception as exc:
                self._log(f"SIGNING FAILED: {exc}")


def main() -> int:
    app = QApplication(sys.argv)
    app.setApplicationName(APP_TITLE)
    win = ProtectThePackageWindow()
    win.show()
    return app.exec()


if __name__ == "__main__":
    raise SystemExit(main())
# ===== SNAPSMACK EOF =====
