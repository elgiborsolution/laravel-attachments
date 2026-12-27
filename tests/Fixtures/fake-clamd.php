<?php

// Minimal clamd INSTREAM server for tests: php fake-clamd.php <port>. Answers FOUND when the stream contains "EICAR".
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
    }
    $reply = $command !== "zINSTREAM\0" ? "UNKNOWN COMMAND\0"
        : (str_contains($data, 'EICAR') ? "stream: Eicar-Test-Signature FOUND\0" : "stream: OK\0");
    fwrite($conn, $reply);
    fclose($conn);
}
