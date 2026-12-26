<?php

namespace App\Agent\Commands;

use App\Agent\AgentCommand;
use App\Agent\AgentCommandKind;

/**
 * Writes Zimam's sshd drop-in as a guarded change (R06-D4): five minutes to
 * open a new SSH connection and keep it. Root login is only `no` or
 * `prohibit-password`.
 */
final class SshSettings extends AgentCommand
{
    /** sshd accepts at most four of Zimam's ports (the agent's maxSSHPorts). */
    public const MAX_PORTS = 4;

    /** The only two values the agent takes: root login with a password is never offered (R06-D4). */
    public const ROOT_LOGINS = ['no', 'prohibit-password'];

    /** @param list<int> $ports */
    public function __construct(
        public readonly bool $passwordAuth,
        public readonly string $rootLogin,
        public readonly array $ports,
        public readonly int $maxAuthTries,
        public readonly int $loginGraceSeconds,
    ) {}

    /**
     * "22, 2222" as distinct ports, or null when it isn't 1 to 4 of them.
     *
     * @return list<int>|null
     */
    public static function ports(string $text): ?array
    {
        $parts = array_map('trim', explode(',', $text));
        if (count($parts) > self::MAX_PORTS) {
            return null;
        }
        $ports = [];
        foreach ($parts as $part) {
            if (! preg_match('/^[1-9][0-9]{0,4}\z/', $part) || (int) $part > 65535 || in_array((int) $part, $ports, true)) {
                return null;
            }
            $ports[] = (int) $part;
        }

        return $ports;
    }

    public function name(): string
    {
        return 'ssh.settings';
    }

    public function kind(): AgentCommandKind
    {
        return AgentCommandKind::Job;
    }

    public function params(): array
    {
        return [
            'password_auth' => $this->passwordAuth,
            'root_login' => $this->rootLogin,
            'ports' => $this->ports,
            'max_auth_tries' => $this->maxAuthTries,
            'login_grace_seconds' => $this->loginGraceSeconds,
        ];
    }

    public function runtimeMaxSeconds(): ?int
    {
        return 120;
    }
}
