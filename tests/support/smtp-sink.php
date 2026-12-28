<?php
/**
 * A tiny local SMTP sink for tests: accepts every message and appends one line
 * per recipient ("RCPT <address>") to the log file. Nothing is delivered.
 *
 * Usage: php smtp-sink.php <port> <logfile>
 *        php smtp-sink.php --sendmail <logfile>   (reads one message on stdin)
 * It runs until it is killed. Loopback only.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

[$_, $port, $log] = $argv + [null, null, null];

// Non-Windows: PHP's mail() pipes the message to sendmail_path instead of
// speaking SMTP, so the same file also serves as that command:
//   sendmail_path = "php smtp-sink.php --sendmail <logfile>"
if ($port === '--sendmail') {
    $message = (string)stream_get_contents(STDIN);
    if (preg_match('/^To:\s*(.+)$/mi', $message, $m)) {
        foreach (explode(',', $m[1]) as $to) {
            $to = trim($to);
            if (preg_match('/<([^>]*)>/', $to, $a)) $to = $a[1];
            file_put_contents($log, 'RCPT ' . strtolower($to) . "\n", FILE_APPEND | LOCK_EX);
        }
    }
    exit(0);
}
$server = stream_socket_server('tcp://127.0.0.1:' . (int)$port, $errno, $errstr);
if ($server === false) { fwrite(STDERR, "smtp-sink: {$errstr}\n"); exit(1); }

while (true) {
    $conn = @stream_socket_accept($server, 3600);
    if ($conn === false) continue;
    stream_set_timeout($conn, 30);
    fwrite($conn, "220 sink ESMTP\r\n");
    $inData = false;
    while (($line = fgets($conn)) !== false) {
        if ($inData) {
            if (rtrim($line, "\r\n") === '.') { $inData = false; fwrite($conn, "250 queued\r\n"); }
            continue;
        }
        $cmd = strtoupper(substr(trim($line), 0, 4));
        if ($cmd === 'EHLO' || $cmd === 'HELO') { fwrite($conn, "250 sink\r\n"); }
        elseif ($cmd === 'MAIL') { fwrite($conn, "250 ok\r\n"); }
        elseif ($cmd === 'RCPT') {
            if (preg_match('/<([^>]*)>/', $line, $m)) file_put_contents($log, 'RCPT ' . strtolower($m[1]) . "\n", FILE_APPEND | LOCK_EX);
            fwrite($conn, "250 ok\r\n");
        }
        elseif ($cmd === 'DATA') { $inData = true; fwrite($conn, "354 go\r\n"); }
        elseif ($cmd === 'QUIT') { fwrite($conn, "221 bye\r\n"); break; }
        else { fwrite($conn, "250 ok\r\n"); }
    }
    fclose($conn);
}
// ===== SNAPSMACK EOF =====
