<?php

namespace App\Filament\Pages;

use App\Agent\ServerStatus;
use App\Filament\NavigationGroup;
use App\Support\PanelLog;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;
use UnitEnum;

/** The server's log sources (§7.3, §11.1), one at a time, and the panel's own log. */
class Logs extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Sites;

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.logs';

    #[Url]
    public string $source = 'journal.system';

    public static function getNavigationLabel(): string
    {
        return __('zimam.logs.title');
    }

    public function getTitle(): string
    {
        return __('zimam.logs.title');
    }

    /** The server's sources that are there on every server. The PHP ones come with what is installed. */
    public const FIXED_SOURCES = [
        'journal.system', 'journal.kernel', 'journal.ssh', 'journal.nginx',
        'journal.zimam-agent', 'journal.zimam-panel', 'file.nginx-error', 'file.certbot', 'file.apt-history', 'file.unattended-upgrades', 'file.zimam-audit', PanelLog::SOURCE,
    ];

    /** @return array<string, string> the server's sources, by id, labelled */
    public static function serverSources(): array
    {
        $php = array_map(fn (array $php): string => 'journal.php-'.$php['version'], ServerStatus::current()?->data['php']['installed'] ?? []);
        $ids = self::FIXED_SOURCES;
        // After Nginx's, before Zimam's own.
        array_splice($ids, 4, 0, $php);

        return array_combine($ids, array_map(fn (string $id): string => self::label($id), $ids));
    }

    public static function label(string $id): string
    {
        if (preg_match('/^journal\.php-(\d+\.\d+)\z/', $id, $m)) {
            return __('zimam.logs.sources.journal.php', ['version' => $m[1]]);
        }

        return __('zimam.logs.sources.'.$id);
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $sources = self::serverSources();
        if (! array_key_exists($this->source, $sources)) {
            $this->source = 'journal.system';
        }

        return ['sources' => $sources];
    }
}
