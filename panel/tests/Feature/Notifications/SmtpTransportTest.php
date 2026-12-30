<?php

namespace Tests\Feature\Notifications;

use App\Filament\Pages\Notifications;
use App\Models\NotificationChannel;
use App\Models\User;
use App\Notifications\PanelEvent;
use App\Settings\PanelSettings;
use App\Support\SmtpHost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** How the panel connects to the owner's mail server: TLS, the address it uses, and changed settings. */
final class SmtpTransportTest extends TestCase
{
    use RefreshDatabase;

    private ?Process $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop(0);
        parent::tearDown();
    }

    /** @param array<string, mixed> $smtp */
    private function smtp(array $smtp): void
    {
        app(PanelSettings::class)->setSmtp($smtp + ['host' => '10.0.0.5', 'port' => 587, 'username' => '', 'password' => '', 'from' => 'zimam@example.com']);
    }

    private function channel(): NotificationChannel
    {
        return NotificationChannel::create(['type' => NotificationChannel::EMAIL, 'name' => 'Owner', 'settings' => ['to' => 'owner@example.com'], 'events' => NotificationChannel::EVENTS, 'enabled' => true]);
    }

    /** The transport the next mail would use. */
    private function transport(): EsmtpTransport
    {
        (new PanelEvent('test', 'Title', 'Body'))->toMail(new NotificationChannel);

        return app('mail.manager')->mailer('zimam-notify')->getSymfonyTransport();
    }

    /**
     * Names answer from $answers, one list per lookup; the last one stays. Only the $reachable addresses accept a connection.
     *
     * @param  array<string, list<list<string>>>  $answers
     * @param  list<string>  $reachable
     */
    private function dns(array $answers, array $reachable = []): SmtpHost
    {
        $hosts = new class($answers, $reachable) extends SmtpHost
        {
            /** @var list<string> the addresses that were tried */
            public array $probed = [];

            public function __construct(private array $answers, private array $reachable) {}

            protected function firstAnswering(array $addresses, int $port): ?string
            {
                $this->probed = $addresses;

                return array_values(array_intersect($addresses, $this->reachable))[0] ?? null;
            }

            public function addresses(string $host): array
            {
                if (! isset($this->answers[$host])) {
                    return parent::addresses($host);
                }

                return count($this->answers[$host]) > 1 ? array_shift($this->answers[$host]) : $this->answers[$host][0];
            }
        };

        return $this->app->instance(SmtpHost::class, $hosts);
    }

    /** Starts a mail server without STARTTLS and returns its port. */
    private function mailServer(string $mode = ''): int
    {
        $this->server = new Process([PHP_BINARY, dirname(__DIR__, 2).'/Support/smtp-server.php', $mode], timeout: 40);
        $this->server->start();
        $this->server->waitUntil(fn (string $type, string $output): bool => str_contains($output, "\n"));

        return (int) $this->server->getOutput();
    }

    public function testStarttlsRequiresTls(): void
    {
        $this->smtp(['security' => 'starttls']);
        $this->assertTrue($this->transport()->isTlsRequired());

        // Older settings may lack the key.
        $this->smtp([]);
        $this->assertTrue($this->transport()->isTlsRequired());
    }

    public function testStarttlsSendFailsInClear(): void
    {
        $this->smtp(['host' => '127.0.0.1', 'port' => $this->mailServer(), 'security' => 'starttls', 'username' => 'zimam', 'password' => 'smtpSECRET']);

        $this->actingAs(User::factory()->create());
        Livewire::test(Notifications::class)
            ->callTableAction('test', $channel = $this->channel())
            ->assertNotified(__('zimam.notify.test.failed'));

        $this->server->wait();
        $this->assertStringContainsString('EHLO', $this->server->getOutput());
        $this->assertDoesNotMatchRegularExpression('/^(AUTH|MAIL)/m', $this->server->getOutput());
        $this->assertSame(__('zimam.notify.smtp.no_starttls'), $channel->refresh()->last_error);
    }

    public function testRefusedEhloShowsTheServersAnswer(): void
    {
        $this->smtp(['host' => '127.0.0.1', 'port' => $this->mailServer('refuse-ehlo'), 'security' => 'starttls']);

        try {
            $this->transport()->start();
            $this->fail('Started without EHLO');
        } catch (TransportException $e) {
            $reason = PanelEvent::reason($e);
        }

        $this->assertStringContainsString('502', $reason);
        $this->assertNotSame(__('zimam.notify.smtp.no_starttls'), $reason);
    }

    public function testTlsUsesSmtps(): void
    {
        $this->smtp(['security' => 'tls', 'port' => 2465]);

        $this->assertTrue($this->transport()->getStream()->isTLS());
    }

    public function testNoneIsPrivateOnly(): void
    {
        $this->dns(['smtp.example.com' => [['203.0.113.9']], 'relay.example.com' => [['10.0.0.5']]]);
        $this->actingAs(User::factory()->create());
        $none = ['port' => 25, 'security' => 'none', 'from' => 'zimam@example.com'];

        foreach ([['host' => 'smtp.example.com'], ['host' => '10.0.0.5', 'username' => 'zimam'], ['host' => '10.0.0.5', 'password' => 'x']] as $refused) {
            Livewire::test(Notifications::class)->callAction('smtp', $refused + $none)->assertHasActionErrors(['security']);
        }
        $this->assertSame([], app(PanelSettings::class)->smtp());

        // The form can't show or empty a saved password, so a switch to "none" drops it.
        $this->smtp(['security' => 'starttls', 'username' => 'zimam', 'password' => 'smtpSECRET']);
        Livewire::test(Notifications::class)->callAction('smtp', ['host' => 'relay.example.com', 'username' => ''] + $none)->assertHasNoActionErrors();
        $this->assertSame('', app(PanelSettings::class)->smtp()['password']);
        $this->assertFalse($this->transport()->isAutoTls());
        $this->assertFalse($this->transport()->getStream()->isTLS());

        // Saved as private, public now; or saved with a login.
        $this->dns(['relay.example.com' => [['203.0.113.9']]]);
        foreach ([['host' => 'relay.example.com'], ['username' => 'zimam'], ['password' => 'x']] as $saved) {
            $this->smtp($saved + ['security' => 'none']);
            try {
                $this->transport();
                $this->fail('Would send without TLS: '.json_encode($saved));
            } catch (RuntimeException) {
            }
        }
    }

    public function testConnectsToTheCheckedAddress(): void
    {
        $this->dns(['smtp.example.com' => [['203.0.113.9'], ['169.254.169.254']]]);
        $this->smtp(['host' => 'smtp.example.com', 'security' => 'starttls']);

        $stream = $this->transport()->getStream();

        $this->assertSame('203.0.113.9', $stream->getHost());
        $this->assertSame(['peer_name' => 'smtp.example.com', 'SNI_enabled' => true], $stream->getStreamOptions()['ssl']);
    }

    /** The certificate is checked against what the owner typed; an IPv6 address needs brackets in the URL only. */
    #[TestWith(['203.0.113.9', '203.0.113.9', '203.0.113.9', false])]
    #[TestWith(['2001:db8::9', '[2001:db8::9]', '2001:db8::9', false])]
    #[TestWith(['[2001:db8::9]', '[2001:db8::9]', '2001:db8::9', false])]
    #[TestWith(['smtp.example.com.', '203.0.113.9', 'smtp.example.com', true])]
    public function testCertificateNameOfTheHost(string $host, string $connects, string $name, bool $sni): void
    {
        $this->dns(['smtp.example.com.' => [['203.0.113.9']]]);
        $this->smtp(['host' => $host, 'security' => 'tls']);

        $stream = $this->transport()->getStream();

        $this->assertSame($connects, $stream->getHost());
        $this->assertSame(['peer_name' => $name, 'SNI_enabled' => $sni], $stream->getStreamOptions()['ssl']);
    }

    public function testPinnedAndPrivateAddresses(): void
    {
        $this->dns([
            'gone.example.com' => [[]],
            'mixed.example.com' => [['10.0.0.5', '203.0.113.9']],
            'rebound.example.com' => [['203.0.113.9', '::ffff:169.254.169.254']],
        ]);
        $hosts = app(SmtpHost::class);

        foreach (['127.0.0.1', '::1', '10.0.0.5', '172.31.0.1', '192.168.1.1', '[fd00::5]', '::ffff:10.0.0.5'] as $private) {
            $this->assertTrue($hosts->isPrivate($private), $private);
        }
        foreach (['203.0.113.9', '172.32.0.1', '2001:db8::9', '::ffff:203.0.113.9', 'mixed.example.com', 'gone.example.com'] as $public) {
            $this->assertFalse($hosts->isPrivate($public), $public);
        }

        $this->assertSame('10.0.0.5', $hosts->pinned('mixed.example.com', 25));
        $this->assertNotNull($hosts->refusal('::ffff:169.254.169.254'));
        foreach (['gone.example.com', 'rebound.example.com'] as $refused) {
            try {
                $hosts->pinned($refused, 25);
                $this->fail("{$refused} was pinned");
            } catch (RuntimeException) {
            }
        }
    }

    public function testSkipsAnAddressThatDoesNotAnswer(): void
    {
        $this->dns(['smtp.example.com' => [['203.0.113.9', '2001:db8::9']]], ['2001:db8::9']);
        $this->smtp(['host' => 'smtp.example.com', 'security' => 'starttls']);

        $stream = $this->transport()->getStream();

        $this->assertSame('[2001:db8::9]', $stream->getHost());
        $this->assertSame('smtp.example.com', $stream->getStreamOptions()['ssl']['peer_name']);
    }

    public function testOneAddressIsNotProbed(): void
    {
        $hosts = $this->dns(['smtp.example.com' => [['203.0.113.9']]]);

        $this->assertSame('203.0.113.9', $hosts->pinned('smtp.example.com', 587));
        $this->assertSame([], $hosts->probed);
    }

    public function testAtMostTwentyAddressesAreTried(): void
    {
        $addresses = array_map(fn (int $i): string => "203.0.113.{$i}", range(1, 25));
        $hosts = $this->dns(['smtp.example.com' => [$addresses]]);

        $this->assertSame('203.0.113.1', $hosts->pinned('smtp.example.com', 587));
        $this->assertSame(array_slice($addresses, 0, 20), $hosts->probed);
    }

    /** A refused address stops everything, wherever it stands in the list. */
    #[TestWith([['169.254.169.254', '203.0.113.2']])]
    #[TestWith([['203.0.113.1', '203.0.113.2', '203.0.113.3', '169.254.169.254']])]
    #[TestWith([['203.0.113.1', '203.0.113.2', '::ffff:169.254.169.254']])]
    #[TestWith([['1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11', '12', '13', '14', '15', '16', '17', '18', '19', '20', '21', '169.254.169.254']])]
    public function testRefusedAddressIsNeverProbed(array $addresses): void
    {
        $hosts = $this->dns(['smtp.example.com' => [$addresses]], ['203.0.113.1', '203.0.113.2']);

        try {
            $hosts->pinned('smtp.example.com', 587);
            $this->fail('Pinned a host with a link-local address');
        } catch (RuntimeException $e) {
            $this->assertSame(__('zimam.notify.smtp.link_local', ['address' => end($addresses) === '203.0.113.2' ? $addresses[0] : end($addresses)]), $e->getMessage());
        }
        $this->assertSame([], $hosts->probed);
    }

    /** An SmtpHost whose names are the given lists, with real connections and a shorter limit. */
    private function hosts(?array $addresses, float $seconds = 3.0): SmtpHost
    {
        return new class($addresses, $seconds) extends SmtpHost
        {
            /** How many of the first selects don't report the first address. */
            public int $slowFirst = 0;

            public function __construct(private ?array $found, float $seconds)
            {
                $this->probeSeconds = $seconds;
            }

            protected function lookup(string $host): ?array
            {
                return $this->found;
            }

            protected function settled(array $pending, float $seconds): array
            {
                $settled = parent::settled($pending, $seconds);
                if ($this->slowFirst > 0 && in_array(0, $settled, true)) {
                    $this->slowFirst--;

                    return array_values(array_diff($settled, [0]));
                }

                return $settled;
            }
        };
    }

    /** @return array{resource, int} a socket that listens on $address, and its port */
    private function listener(string $address = '127.0.0.1', int $port = 0): array
    {
        $server = stream_socket_server("tcp://{$address}:{$port}");

        return [$server, (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1)];
    }

    public function testUsesTheFourthAddressWhenTheFirstThreeAreDead(): void
    {
        [$server, $port] = $this->listener();

        $this->assertSame('127.0.0.1', $this->hosts(['127.0.0.2', '127.0.0.3', '127.0.0.4', '127.0.0.1'])->pinned('smtp.example.com', $port));
    }

    public function testReachesAnIpv6Address(): void
    {
        [$server, $port] = $this->listener('[::1]');

        $this->assertSame('::1', $this->hosts(['127.0.0.1', '::1'])->pinned('smtp.example.com', $port));
    }

    public function testKeepsTheOrderWhenALaterAddressAnswersSooner(): void
    {
        [$first, $port] = $this->listener();
        [$second] = $this->listener('127.0.0.2', $port);
        $hosts = $this->hosts(['127.0.0.1', '127.0.0.2']);
        $hosts->slowFirst = 1;

        $this->assertSame('127.0.0.1', $hosts->pinned('smtp.example.com', $port));
        $this->assertSame(0, $hosts->slowFirst);
    }

    public function testTakesTheFirstThatConnectedAtTheDeadline(): void
    {
        [$first, $port] = $this->listener();
        [$second] = $this->listener('127.0.0.2', $port);
        $hosts = $this->hosts(['127.0.0.1', '127.0.0.2'], 0.5);
        $hosts->slowFirst = PHP_INT_MAX;

        $this->assertSame('127.0.0.2', $hosts->pinned('smtp.example.com', $port));
    }

    /** Documentation addresses (RFC 5737) answer nobody. One after the other, these would take 4 s. */
    public function testGivesUpAfterTheLimitForAllTogether(): void
    {
        $addresses = array_map(fn (int $i): string => "203.0.113.{$i}", range(1, 4));
        // PHP on Windows waits 0.5 s on closing each socket that never connected.
        $closing = PHP_OS_FAMILY === 'Windows' ? 0.5 * count($addresses) : 0;
        $started = microtime(true);

        $this->assertSame('203.0.113.1', $this->hosts($addresses, 1.0)->pinned('smtp.example.com', 587));
        $this->assertLessThan(2.0 + $closing, microtime(true) - $started);
    }

    /** A name that stands only in /etc/hosts answers getaddrinfo, not the DNS. */
    public function testAddressesFromGetaddrinfoIpv4FirstEachOnce(): void
    {
        $this->assertSame(['2001:db8::9'], $this->hosts(['2001:db8::9'])->addresses('v6.hosts.invalid'));
        $this->assertSame(['10.0.0.5', '2001:db8::9'], $this->hosts(['2001:db8::9', '10.0.0.5', '2001:db8::9'])->addresses('both.hosts.invalid'));
    }

    /** With no DNS each lookup takes 10 s: three in a row would use up the job's 30 s. */
    public function testAFailedGetaddrinfoAsksNothingElse(): void
    {
        $this->assertSame([], $this->hosts([])->addresses('localhost'));
    }

    public function testWithoutGetaddrinfoTheOtherLookupsAnswer(): void
    {
        $this->assertContains('127.0.0.1', $this->hosts(null)->addresses('localhost'));
    }

    public function testGetaddrinfoFindsLocalhost(): void
    {
        $this->assertContains('127.0.0.1', (new SmtpHost)->addresses('localhost'));
    }

    public function testWhenNoAddressAnswersTheChannelShowsTheRealError(): void
    {
        [$server, $port] = $this->listener();
        fclose($server);
        $this->app->instance(SmtpHost::class, $this->hosts(['127.0.0.1', '::1']));
        $this->smtp(['host' => 'smtp.example.com', 'port' => $port, 'security' => 'none']);
        $channel = $this->channel();

        try {
            $channel->notify(new PanelEvent('monitoring', 'Disk full', 'x'));
            $this->fail('Sent to a closed port');
        } catch (TransportException) {
        }
        $this->assertStringContainsString("Connection could not be established with host \"127.0.0.1:{$port}\"", $channel->refresh()->last_error);
    }

    /** Opening the form shows what was saved, so changing one field and saving keeps the rest. */
    public function testFormKeepsSavedSecurityAndPort(): void
    {
        $this->actingAs(User::factory()->create());

        foreach ([['security' => 'none', 'port' => 25, 'host' => '10.0.0.5'], ['security' => 'tls', 'port' => 465, 'username' => 'zimam', 'password' => 'smtpSECRET']] as $saved) {
            $this->smtp($saved);

            $page = Livewire::test(Notifications::class)->mountAction('smtp');
            $form = $page->get('mountedActions.0.data');
            $this->assertSame($saved['security'], $form['security']);
            $this->assertSame($saved['port'], (int) $form['port']);
            $this->assertEmpty($form['password'] ?? null);
            $page->setActionData(['from' => 'new@example.com'])->callMountedAction()->assertHasNoActionErrors();

            $now = app(PanelSettings::class)->smtp();
            $this->assertSame($saved['security'], $now['security']);
            $this->assertSame($saved['port'], $now['port']);
            $this->assertSame('new@example.com', $now['from']);
            $this->assertSame($saved['password'] ?? '', $now['password']);
        }
    }

    /** The saved password goes to the server it was typed for only: another host or port needs it typed again. */
    #[TestWith([['host' => '10.0.0.6']])]
    #[TestWith([['port' => 465]])]
    public function testSavedPasswordStaysWithItsServer(array $moved): void
    {
        $this->actingAs(User::factory()->create());
        $this->smtp(['security' => 'tls', 'username' => 'zimam', 'password' => 'smtpSECRET']);
        $before = app(PanelSettings::class)->smtp();

        Livewire::test(Notifications::class)->callAction('smtp', $moved)
            ->assertHasActionErrors(['password' => __('zimam.notify.smtp.password_moved')]);
        $this->assertSame($before, app(PanelSettings::class)->smtp());

        Livewire::test(Notifications::class)->callAction('smtp', $moved + ['password' => 'typed again'])->assertHasNoActionErrors();
        $this->assertSame('typed again', app(PanelSettings::class)->smtp()['password']);
        $this->assertSame('typed again', $this->transport()->getPassword());

        // Without a username there is no login, so nothing to type; the saved password goes.
        $this->smtp(['security' => 'tls', 'username' => 'zimam', 'password' => 'smtpSECRET']);
        Livewire::test(Notifications::class)->callAction('smtp', $moved + ['username' => ''])->assertHasNoActionErrors();
        $this->assertSame('', app(PanelSettings::class)->smtp()['password']);
    }

    public function testChangedSettingsReachARunningWorker(): void
    {
        $this->smtp(['host' => '10.0.0.5', 'security' => 'starttls']);
        $this->assertSame('10.0.0.5', $this->transport()->getStream()->getHost());

        $this->smtp(['host' => '10.0.0.6', 'security' => 'starttls']);
        $this->assertSame('10.0.0.6', $this->transport()->getStream()->getHost());
    }

    public function testEmailClearsItsLastError(): void
    {
        $channel = $this->channel();
        $channel->update(['last_error' => 'an old error']);

        // Queued, on the sync queue. The server has no STARTTLS.
        $this->smtp(['host' => '127.0.0.1', 'port' => $this->mailServer(), 'security' => 'starttls']);
        try {
            $channel->notify(new PanelEvent('monitoring', 'Disk full', 'x'));
            $this->fail('Sent in clear');
        } catch (RuntimeException) {
        }
        $this->assertSame(__('zimam.notify.smtp.no_starttls'), $channel->refresh()->last_error);
        $this->assertNull($channel->last_sent_at);

        $this->smtp(['host' => '127.0.0.1', 'port' => $this->mailServer(), 'security' => 'none']);
        $channel->notify(new PanelEvent('monitoring', 'Disk full', 'x'));
        $this->assertNull($channel->refresh()->last_error);
        $this->assertNotNull($channel->last_sent_at);
    }
}
