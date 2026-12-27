<?php

// Minimal clamd INSTREAM server for tests: php fake-clamd.php <port> [StreamMaxLength bytes]. Answers FOUND when the stream contains "EICAR".
$server = stream_socket_server('tcp://127.0.0.1:'.$argv[1], $errno, $error);
if ($server === false) {
    fwrite(STDERR, $error);
    exit(1);
}
while ($conn = @stream_socket_accept($server, 30)) {
    $read = function (int $n) use ($conn): string {
        $buf = '';
        while (strlen($buf) < $n && ! feof($conn)) {
            $buf .= fread($conn, $n - strlen($buf));
        }

        return $buf;
    };
    $command = $read(10);
    $data = '';
    $chunks = 0;
    while (true) {
        $header = $read(4);
        $len = strlen($header) === 4 ? unpack('N', $header)[1] : 0;
        if ($len === 0) {
            break;
        }
        $data .= $read($len);
        $chunks++;
        if (isset($argv[2]) && strlen($data) > (int) $argv[2]) {
            fwrite($conn, "INSTREAM size limit exceeded. ERROR\0");
            fclose($conn);
            continue 2;
        }
    }
    $reply = $command !== "zINSTREAM\0" ? "UNKNOWN COMMAND\0"
        : (str_contains($data, 'EICAR') ? "stream: Eicar-Signature FOUND\0" : "stream: OK\0");
    fwrite($conn, $reply);
    fclose($conn);
}
