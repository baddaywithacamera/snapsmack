// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====
// Where test scripts write when no folder is given. See scratch-dir.php, which
// must give the same answer.
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

module.exports = (name, root = path.resolve(__dirname, '../..')) => {
  const full = fs.realpathSync(root).replace(/\\/g, '/');
  const key = process.platform === 'win32' ? full.replace(/[A-Z]/g, letter => letter.toLowerCase()) : full;
  const mark = crypto.createHash('sha256').update(key).digest('hex').slice(0, 10);
  return path.join(os.tmpdir(), 'snapsmack-scratch', `${path.basename(full)}-${mark}`, name);
};
// ===== SNAPSMACK EOF =====
