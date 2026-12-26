<?php

/*
 * A mail server without STARTTLS for one connection, on a free port of
 * 127.0.0.1. Prints the port, then every command it gets. It offers AUTH, so
 * a client that doesn't insist on TLS would send its login in clear. Every
 * wait has a limit, so it ends by itself. With the argument "refuse-ehlo" it
 * answers EHLO with an error. With "refuse-auth" it refuses every sign-in,
 * names the user in its answer, and takes connections until none comes.
 */

$server = stream_socket_server('tcp://127.0.0.1:0');
echo substr(strrchr(stream_socket_get_name($server, false), ':'), 1), "\n";
$mode = $argv[1] ?? '';
$client = stream_socket_accept($server, 20);
if ($client === false) {
    exit(1);
}
do {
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
            'EHLO' => $mode === 'refuse-ehlo' ? "502 EHLO not implemented\r\n" : "250-test\r\n250 AUTH PLAIN LOGIN\r\n",
            // AUTH PLAIN's last part is base64 of "\0user\0password".
            'AUTH' => $mode === 'refuse-auth'
                ? '535 5.7.8 No such user '.(explode("\0", (string) base64_decode(trim(substr($line, 11))))[1] ?? '')."\r\n"
                : "235 OK\r\n",
            'DATA' => "354 end with .\r\n",
            default => "250 OK\r\n",
        });
    }
} while ($mode === 'refuse-auth' && ($client = @stream_socket_accept($server, 5)) !== false);
