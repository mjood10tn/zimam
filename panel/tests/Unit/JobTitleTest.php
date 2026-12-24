<?php

namespace Tests\Unit;

use App\Agent\AgentCommand;
use App\Agent\AgentCommandKind;
use App\Models\AgentJob;
use ReflectionClass;
use Tests\TestCase;

/** A job in words: what it does and what it works on. */
final class JobTitleTest extends TestCase
{
    public function testTitles(): void
    {
        foreach ([
            ['site.deploy', 'site:shop', 'Deploy · shop'],
            ['php.install', 'php:8.4', 'Install PHP · 8.4'],
            ['security.check', 'server', 'Security checks'],
            ['zimam.upgrade', 'upgrade', 'Upgrade Zimam'],
            ['panel.restore', 'panel', 'Restore the panel'],
            ['not.known', null, 'not.known'],
        ] as [$command, $subject, $title]) {
            $this->assertSame($title, (new AgentJob(['command' => $command, 'subject' => $subject]))->title());
        }
    }

    /** A new job command needs a name in zimam.jobs.names. */
    public function testEveryJobCommandHasAName(): void
    {
        $names = __('zimam.jobs.names');
        $jobs = [];
        foreach (glob(app_path('Agent/Commands/*.php')) as $file) {
            $class = new ReflectionClass('App\\Agent\\Commands\\'.basename($file, '.php'));
            if (! $class->isSubclassOf(AgentCommand::class) || $class->isAbstract()) {
                continue;
            }
            $command = $class->newInstanceWithoutConstructor();
            if ($command->kind() === AgentCommandKind::Job) {
                $jobs[] = $command->name();
            }
        }

        $this->assertGreaterThan(40, count($jobs));
        $this->assertSame([], array_values(array_diff($jobs, array_keys($names), ['e2e.sleep'])));
    }
}
