<?php
declare(strict_types=1);

// Mini-IMAP-Server für MailImportTest: eine Mail (UID 7), schreibt alle Befehle ins Protokoll.
// Aufruf: php fake_imap_server.php mail.eml log.txt  (gibt den Port auf stdout aus)

[$mailFile, $logFile] = [$argv[1], $argv[2]];
$mail = (string) file_get_contents($mailFile);
$server = stream_socket_server('tcp://127.0.0.1:' . ($argv[4] ?? 0), $errno, $error);
echo explode(':', stream_socket_get_name($server, false))[1], "\n";
fflush(STDOUT);
$c = stream_socket_accept($server, (float) ($argv[3] ?? 10));
$log = fopen($logFile, 'w');
fwrite($c, "* OK IMAP4rev1 Testserver bereit\r\n");
while (($line = fgets($c)) !== false) {
    $line = rtrim($line, "\r\n");
    fwrite($log, $line . "\n");
    [$tag, $cmd] = explode(' ', $line, 2) + [1 => ''];
    if (str_starts_with($cmd, 'LOGIN')) {
        fwrite($c, "$tag OK LOGIN fertig\r\n");
    } elseif ($cmd === 'SELECT INBOX') {
        fwrite($c, "* FLAGS (\\Answered \\Deleted)\r\n* 1 EXISTS\r\n* 0 RECENT\r\n$tag OK [READ-WRITE] SELECT fertig\r\n");
    } elseif ($cmd === 'UID FETCH 1:* (UID RFC822.SIZE)') {
        fwrite($c, "* 1 FETCH (UID 7 RFC822.SIZE " . strlen($mail) . ")\r\n$tag OK FETCH fertig\r\n");
    } elseif ($cmd === 'UID FETCH 7 (BODY.PEEK[])') {
        fwrite($c, "* 1 FETCH (UID 7 BODY[] {" . strlen($mail) . "}\r\n" . $mail . ")\r\n$tag OK FETCH fertig\r\n");
    } elseif (str_starts_with($cmd, 'UID STORE 7')) {
        fwrite($c, "$tag OK STORE fertig\r\n");
    } elseif ($cmd === 'EXPUNGE') {
        fwrite($c, "* 1 EXPUNGE\r\n$tag OK EXPUNGE fertig\r\n");
    } elseif ($cmd === 'LOGOUT') {
        fwrite($c, "* BYE\r\n$tag OK LOGOUT fertig\r\n");
        break;
    } else {
        fwrite($c, "$tag BAD unbekannt\r\n");
    }
}
fclose($log);
