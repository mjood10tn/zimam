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

    /** At 3 s each, this many probes and the send still fit in the notification job's 30 s. */
    private const MAX_PROBES = 3;

    /**
     * The addresses $host is or resolves to now; none when it doesn't resolve.
     *
     * @return list<string>
     */
    public function addresses(string $host): array
    {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        $v4 = gethostbynamel($host) ?: [];
        $v6 = array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6');

        return [...$v4, ...$v6];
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
     * none does, the first, so that the send fails with the real error.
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
        if (count($addresses) > 1) {
            foreach (array_slice($addresses, 0, self::MAX_PROBES) as $address) {
                if ($this->answers($address, $port)) {
                    return $address;
                }
            }
        }

        return $addresses[0];
    }

    /** Whether $address accepts a TCP connection on $port within 3 s. */
    protected function answers(string $address, int $port): bool
    {
        $host = str_contains($address, ':') ? "[{$address}]" : $address;
        // A refused or unreachable address is an answer here, not a warning.
        $socket = @stream_socket_client("tcp://{$host}:{$port}", timeout: 3);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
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
