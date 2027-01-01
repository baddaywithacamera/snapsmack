<?php
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

/**
 * Put the files too big for the static host on the GitHub Release "release-files",
 * and prove each one can be downloaded before anything points at it.
 *
 *   php tools/_build/keep-oversize-files.php OUT.oversize
 *
 * Every file here is NAMED BY ITS OWN SHA-256 (collect-release-files.php writes them
 * so). A new package therefore never takes the place of an old one, and the
 * addresses already live keep their bytes whatever happens in this run.
 *
 * NOTHING IS EVER DELETED OR OVERWRITTEN HERE. A public "not found" can be stale, and
 * an upload can be refused because the file is there after all; clearing the name on
 * either would take a live address down. A broken upload is named and left for a person.
 *
 * Exit 0 = every file is there, byte for byte, at its public address. Exit 1 = one
 * is not, and the job must stop before it publishes the set that names it.
 */

/**
 * @param callable(list<string>):int            $gh    runs the gh command, returns its exit code
 * @param callable(string):array{int,string}    $fetch [status, sha256 of the body] of a public address; status 0 = no answer
 * @return list<string> what went wrong; empty = all kept and proven
 */
function kof_keep(string $dir, string $base, callable $gh, callable $fetch, int $tries = 6, int $wait = 5): array {
    $problems = []; $haveRelease = false;
    foreach (array_values(array_diff(scandir($dir) ?: [], ['.', '..'])) as $name) {
        $file = $dir . '/' . $name;
        if (!is_file($file) || !preg_match('/^([0-9a-f]{64})(\.[a-z0-9]+)?$/', $name, $m) || hash_file('sha256', $file) !== $m[1]) {
            $problems[] = "{$name} is not named by its own checksum"; continue;
        }
        [$status, $sum] = $fetch($base . $name);
        if ($status === 200 && $sum === $m[1]) continue;   // kept by an earlier run
        if ($status === 200) { $problems[] = "{$name}: its address gives other bytes. Look at that file on the GitHub Release"; continue; }
        if ($status !== 404) { $problems[] = "{$name}: its address answered " . ($status ?: 'nothing'); continue; }
        if (!$haveRelease) {
            if ($gh(['release', 'view', 'release-files']) !== 0
                && $gh(['release', 'create', 'release-files', '--target', 'dev', '--prerelease', '--title', 'Large skin packages',
                    '--notes', 'Kept here for installed sites. Nothing to download by hand.']) !== 0) return ['the GitHub Release could not be made'];
            $haveRelease = true;
        }
        // A refused upload may mean the file is already there, so the address decides either way.
        $sent = $gh(['release', 'upload', 'release-files', $file]) === 0;
        for ($i = 0; $i < $tries; $i++) {
            if ($i) sleep($wait);
            [$status, $sum] = $fetch($base . $name);
            if ($status === 200 && $sum === $m[1]) continue 2;
        }
        $problems[] = $name . ($sent ? ' was uploaded but does not download correctly' : ' could not be uploaded, and is not at its address')
            . '. If the GitHub Release lists it unfinished, remove that one by hand';
    }
    return $problems;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require __DIR__ . '/collect-release-files.php';
    $dir = rtrim($argv[1] ?? '', '/\\');
    if ($dir === '') { fwrite(STDERR, "usage: keep-oversize-files.php OUT.oversize\n"); exit(1); }
    if (!is_dir($dir)) { echo "no oversize files\n"; exit(0); }
    $gh = static function (array $args): int {
        $p = proc_open(['gh', ...$args], [1 => STDOUT, 2 => STDERR], $pipes);
        return is_resource($p) ? proc_close($p) : 1;
    };
    $fetch = static function (string $url): array {
        $hash = hash_init('sha256'); $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 300,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; release-file-check)',
            CURLOPT_WRITEFUNCTION => static function ($c, string $part) use ($hash): int { hash_update($hash, $part); return strlen($part); }]);
        $ok = curl_exec($ch) !== false; $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return [$ok ? $status : 0, hash_final($hash)];
    };
    $problems = kof_keep($dir, SRF_OVERSIZE_BASE, $gh, $fetch);
    foreach ($problems as $why) fwrite(STDERR, "REFUSED: {$why}\n");
    if (!$problems) echo "every oversize file is in place and downloads correctly\n";
    exit($problems ? 1 : 0);
}
// ===== SNAPSMACK EOF =====
