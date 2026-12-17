<?php

/*
 * A mail server without STARTTLS for one connection, on a free port of
 * 127.0.0.1. Prints the port, then every command it gets. It offers AUTH, so
 * a client that doesn't insist on TLS would send its login in clear. Every
 * wait has a limit, so it ends by itself. With the argument "refuse-ehlo" it
 * answers EHLO with an error.
 */

$server = stream_socket_server('tcp://127.0.0.1:0');
echo substr(strrchr(stream_socket_get_name($server, false), ':'), 1), "\n";
$client = stream_socket_accept($server, 20);
if ($client === false) {
    exit(1);
}
stream_set_timeout($client, 10);
$body = false;
fwrite($client, "220 test ESMTP\r\n");
while (($line = fgets($client)) !== false) {
    if ($body) {
        if ($line !== ".\r\n") {
            continue;
        }
        $body = false;
        fwrite($client, "250 kept\r\n");

        continue;
    }
    echo $line;
    $verb = strtoupper(strtok($line, " \r\n"));
    $body = $verb === 'DATA';
    fwrite($client, match ($verb) {
        'EHLO' => ($argv[1] ?? '') === 'refuse-ehlo' ? "502 EHLO not implemented\r\n" : "250-test\r\n250 AUTH PLAIN LOGIN\r\n",
        'AUTH' => "235 OK\r\n",
        'DATA' => "354 end with .\r\n",
        default => "250 OK\r\n",
    });
}
