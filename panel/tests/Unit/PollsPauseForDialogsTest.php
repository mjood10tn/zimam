<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * A Livewire poll sends all that is typed in its component so far, and a
 * page's dialogs ask for the password. So a page with dialogs polls only
 * while none is open.
 */
final class PollsPauseForDialogsTest extends TestCase
{
    /** Widgets and the restoring page have no dialogs, and the new password's own poll is a method that needs none open. */
    private const NO_DIALOGS = ['widgets/', 'panel-restoring.blade.php', 'sites/rotation.blade.php'];

    public function testViewsWithDialogsPollOnlyWhileNoneIsOpen(): void
    {
        $polls = 0;
        foreach (File::allFiles(resource_path('views/filament')) as $file) {
            $path = str_replace('\\', '/', $file->getRelativePathname());
            if (array_filter(self::NO_DIALOGS, fn (string $p): bool => str_starts_with($path, $p)) !== []) {
                continue;
            }
            preg_match_all('/wire:poll[.\w]*(="[^"]*")?/', $file->getContents(), $found, PREG_SET_ORDER);
            foreach ($found as $poll) {
                $polls++;
                $this->assertSame('="mountedActions.length || $refresh()"', $poll[1] ?? '', "{$path} polls while a dialog is open");
            }
        }
        $this->assertGreaterThan(0, $polls);
    }

    /** A table's own poll() has no such condition, so only the jobs list, which has no dialogs, uses it. */
    public function testOnlyTheJobsTableUsesTheTablesOwnPoll(): void
    {
        $files = [];
        foreach (File::allFiles(app_path('Filament')) as $file) {
            if (str_contains($file->getContents(), "->poll('")) {
                $files[] = $file->getFilename();
            }
        }
        $this->assertSame(['AgentJobResource.php'], $files);
    }
}
