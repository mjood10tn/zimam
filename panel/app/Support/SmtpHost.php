<?php

namespace App\Support;

use RuntimeException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The SMTP host rule (R05-D11, OQ7): a private address such as a local
 * relay is fine, a link-local one (cloud metadata) never is. Checked when
 * the owner saves the host and again before each connection, since a name
 * can resolve elsewhere later. The connection then goes to the address that
 * was checked (pinned()), never to the name.
 */
class SmtpHost
{
    public const LINK_LOCAL = ['169.254.0.0/16', 'fe80::/10'];

    /** Loopback, RFC 1918 and unique local addresses: where mail may go without TLS. */
    public const PRIVATE = ['127.0.0.0/8', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7'];

    /** A name with more addresses than this has only the first ones tried. */
    private const MAX_PROBES = 20;

    /** For all tries together: they leave the send the rest of the notification job's 30 s. */
    protected float $probeSeconds = 3.0;

    /**
     * The addresses $host is or resolves to now, IPv4 first: many mail servers
     * refuse an IPv6 sender without reverse DNS. None when it doesn't resolve.
     *
     * @return list<string>
     */
    public function addresses(string $host): array
    {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        // Only without getaddrinfo: after one that found nothing, two more
        // lookups against a dead DNS would use up the job's 30 s.
        $found = $this->lookup($host)
            ?? [...(gethostbynamel($host) ?: []), ...array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6')];
        $v6 = array_filter($found, fn (string $address): bool => str_contains($address, ':'));

        return array_values(array_unique([...array_diff($found, $v6), ...$v6]));
    }

    /**
     * What getaddrinfo answers for $host. It reads /etc/hosts for IPv6 too,
     * which gethostbynamel() and dns_get_record() don't. None when it fails,
     * null without ext-sockets.
     *
     * @return list<string>|null
     */
    protected function lookup(string $host): ?array
    {
        if (! function_exists('socket_addrinfo_lookup')) {
            return null;
        }
        // No ai_family in the hints is AF_UNSPEC, which ext-sockets has no constant for.
        $found = @socket_addrinfo_lookup($host, null, ['ai_socktype' => SOCK_STREAM]) ?: [];

        return array_map(function (object $info): string {
            $address = socket_addrinfo_explain($info)['ai_addr'];

            return $address['sin_addr'] ?? $address['sin6_addr'];
        }, $found);
    }

    /** Why $host is refused, in words; null when it may be used. */
    public function refusal(string $host): ?string
    {
        return $this->refusalOf($this->addresses($host));
    }

    /**
     * The address to connect to for $host. One lookup gives both the check and
     * the answer, so a DNS change in between can't slip a refused address in.
     * Of several addresses, the first that accepts a connection on $port; when
     * none does, the first, so that the send fails with the real error. Every
     * address is checked for a refusal, also those that are not tried.
     */
    public function pinned(string $host, int $port): string
    {
        $addresses = $this->addresses($host);
        if ($addresses === []) {
            throw new RuntimeException(__('zimam.notify.smtp.unresolved', ['host' => $host]));
        }
        if (($refusal = $this->refusalOf($addresses)) !== null) {
            throw new RuntimeException($refusal);
        }
        if (count($addresses) === 1) {
            return $addresses[0];
        }

        return $this->firstAnswering(array_slice($addresses, 0, self::MAX_PROBES), $port) ?? $addresses[0];
    }

    /**
     * The first of $addresses, in their order, that accepts a TCP connection on
     * $port. All are tried at once, so a dead one costs no time of its own. An
     * address is taken as soon as every earlier one has failed; at the limit,
     * the first that has connected. Null when none has.
     *
     * @param  list<string>  $addresses
     */
    protected function firstAnswering(array $addresses, int $port): ?string
    {
        $pending = [];
        foreach ($addresses as $i => $address) {
            $host = str_contains($address, ':') ? "[{$address}]" : $address;
            // A refused or unreachable address is an answer here, not a warning.
            $socket = @stream_socket_client("tcp://{$host}:{$port}", flags: STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
            if ($socket !== false) {
                $pending[$i] = $socket;
            }
        }

        $first = null;
        $deadline = microtime(true) + $this->probeSeconds;
        while ($pending !== [] && ($first === null || $first > array_key_first($pending)) && ($left = $deadline - microtime(true)) > 0) {
            foreach ($this->settled($pending, $left) as $i) {
                // A refused connect is writable too: only a connected socket has a peer.
                if (stream_socket_get_name($pending[$i], true) !== false) {
                    $first = min($first ?? $i, $i);
                }
                fclose($pending[$i]);
                unset($pending[$i]);
            }
        }
        array_map(fclose(...), $pending);

        return $first === null ? null : $addresses[$first];
    }

    /**
     * Waits up to $seconds and returns the keys of the connects that have ended,
     * well or not. Windows reports a failed one in the except set only.
     *
     * @param  array<int, resource>  $pending
     * @return list<int>
     */
    protected function settled(array $pending, float $seconds): array
    {
        $read = null;
        $write = $except = $pending;
        // A signal can cut the wait short; the caller then asks again.
        if (@stream_select($read, $write, $except, (int) $seconds, (int) (fmod($seconds, 1) * 1_000_000)) === false) {
            return [];
        }

        return array_keys($write + $except);
    }

    /** Why Security "none" is refused: no login, and only a private host. Null when it may be used. */
    public function noTlsRefusal(string $host, string $username, #[SensitiveParameter] string $password): ?string
    {
        return match (true) {
            $username !== '' || $password !== '' => __('zimam.notify.smtp.no_tls_login'),
            ! $this->isPrivate($host) => __('zimam.notify.smtp.no_tls_public'),
            default => null,
        };
    }

    /** Whether $host resolves, and only to private addresses. */
    public function isPrivate(string $host): bool
    {
        $addresses = $this->addresses($host);

        return $addresses !== [] && array_filter($addresses, fn (string $address): bool => ! IpUtils::checkIp($address, self::PRIVATE)) === [];
    }

    /** @param list<string> $addresses */
    private function refusalOf(array $addresses): ?string
    {
        foreach ($addresses as $address) {
            if (IpUtils::checkIp($address, self::LINK_LOCAL)) {
                return __('zimam.notify.smtp.link_local', ['address' => $address]);
            }
        }

        return null;
    }
}
