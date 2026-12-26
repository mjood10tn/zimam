<?php

namespace App\Mcp\Tools;

use App\Agent\AgentClient;
use App\Agent\Commands\LogsList;
use App\Agent\Commands\LogsRead;
use App\Filament\Pages\Logs;
use App\Mcp\LogText;
use App\Models\AiConnection;
use App\Models\Site;
use App\Support\PanelLog;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;

/** One log's newest lines, older ones by `before`, or a search, through LogText like every log (D4). */
final class ReadLog extends ZimamTool
{
    /**
     * The logs that can't hold the panel's setup and deploy tokens, so the
     * agent may search the whole of them. What it says of a search, how many
     * lines and why it stopped, depends on what matched, also on lines that
     * are masked afterwards: in a log that can hold a token that would give it
     * away letter by letter. Anything not named here is such a log.
     */
    private const WITHOUT_TOKENS = ['site.nginx-access', 'journal.kernel', 'journal.ssh', 'file.certbot', 'file.apt-history', 'file.unattended-upgrades'];

    /** contract.MaxLogLimit, and how often a search of the recent lines asks for that many. */
    private const WINDOW_LINES = 1000;

    private const WINDOWS = 2;

    public function schema(JsonSchema $schema): array
    {
        $say = fn (string $input): string => __("zimam.ai.tools.read_log.{$input}");

        return [
            'source' => $schema->string()->required()->description($say('source')),
            'site' => $schema->string()->description($say('site')),
            'archive' => $schema->string()->description($say('archive')),
            'search' => $schema->string()->max(200)->description($say('search')),
            'priority' => $schema->integer()->min(0)->max(7)->description($say('priority')),
            'lines' => $schema->integer()->min(1)->max(LogText::MAX_LINES)->default(LogText::MAX_LINES)->description($say('lines')),
            'before' => $schema->string()->description($say('before')),
        ];
    }

    protected function rules(): array
    {
        return [
            'source' => ['required', 'string'],
            'site' => ['string'],
            'archive' => ['string'],
            'search' => ['string', 'max:200'],
            'priority' => ['integer', 'between:0,7'],
            'lines' => ['integer', 'between:1,'.LogText::MAX_LINES],
            'before' => ['string', 'max:500', 'prohibits:search'],
        ];
    }

    protected function run(array $input, AiConnection $connection): array
    {
        $site = isset($input['site']) ? $this->site($input['site']) : null;
        $source = $input['source'];
        $this->check($source, $site, $input);
        $limit = (int) ($input['lines'] ?? LogText::MAX_LINES);
        $search = $input['search'] ?? '';
        $before = $input['before'] ?? null;

        if ($search !== '') {
            return in_array($source, self::WITHOUT_TOKENS, true)
                ? $this->searchAll($source, $site, $input, $limit)
                : $this->searchRecent($source, $site, $input, $limit);
        }

        $page = $this->page($source, $site, $input, $before, $limit);
        $answer = LogText::tail(array_column($page['lines'], 'text'), $limit);
        // What the answer's limits left out comes with the next call: from the oldest line that is in it.
        $left = count($page['lines']) - count($answer['lines']);

        return $answer + [
            'before' => $left > 0 ? $page['lines'][$left]['at'] : $page['back'],
            'stopped' => null,
        ];
    }

    /** @param array<string, mixed> $input */
    private function check(string $source, ?Site $site, array $input): void
    {
        $refuse = fn (string $field, string $key): never => throw ValidationException::withMessages([$field => __("zimam.ai.{$key}")]);
        $there = $site !== null
            ? in_array($source, $site->logSources(), true)
            // Only a PHP version's journal needs the agent's word on what is installed.
            : in_array($source, Logs::FIXED_SOURCES, true) || (str_starts_with($source, 'journal.php-') && array_key_exists($source, Logs::serverSources()));
        if (! $there) {
            $refuse('source', 'unknown_source');
        }
        $journal = (new LogsRead($source))->isJournal();
        if (isset($input['priority']) && ! $journal) {
            $refuse('priority', 'priority_not_journal');
        }
        // A file's position is a byte offset.
        if (isset($input['before']) && ! $journal && ! ctype_digit($input['before'])) {
            $refuse('before', 'unknown_position');
        }
        if (isset($input['archive'])) {
            $archives = $journal || $source === PanelLog::SOURCE
                ? []
                : array_column(app(AgentClient::class)->call(new LogsList($source, $site?->name))->data['archives'] ?? [], 'name');
            if (! in_array($input['archive'], $archives, true)) {
                $refuse('archive', 'unknown_archive');
            }
        }
    }

    /**
     * The agent searches from the oldest line on and stops at its limits, so a
     * search it did not finish holds old matches, not the newest: the answer
     * then comes from the newest lines instead.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> the answer
     */
    private function searchAll(string $source, ?Site $site, array $input, int $limit): array
    {
        $page = $this->page($source, $site, $input, null, $limit, $input['search']);

        if (! in_array($page['stopped'], ['', 'end'], true)) {
            // Checking an archive's name took one of the agent's three questions.
            return $this->searchRecent($source, $site, $input, $limit, self::WINDOWS - (isset($input['archive']) ? 1 : 0));
        }

        return LogText::tail(array_column($page['lines'], 'text'), $limit, $input['search'])
            + ['before' => null, 'stopped' => null];
    }

    /**
     * Searches the newest lines here, so that the agent never hears the search.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> the answer
     */
    private function searchRecent(string $source, ?Site $site, array $input, int $limit, int $windows = self::WINDOWS): array
    {
        $lines = [];
        $back = null;
        for ($i = 0; $i < $windows; $i++) {
            $page = $this->page($source, $site, $input, $back, self::WINDOW_LINES);
            array_unshift($lines, ...array_column($page['lines'], 'text'));
            $back = $page['lines'] === [] ? null : $page['back'];
            if ($back === null) {
                break;
            }
        }

        return LogText::tail($lines, $limit, $input['search'])
            + ['before' => null, 'stopped' => $back === null ? null : 'recent'];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{lines: list<array{at: string, text: string}>, back: ?string, stopped: string} oldest first, each with where it stands
     */
    private function page(string $source, ?Site $site, array $input, ?string $before, int $limit, ?string $search = null): array
    {
        $journal = (new LogsRead($source))->isJournal();
        $data = $source === PanelLog::SOURCE
            ? app(PanelLog::class)->read('back', $before === null ? null : (int) $before, $limit)
            : app(AgentClient::class)->call(new LogsRead(
                source: $source,
                site: $site?->name,
                archive: $input['archive'] ?? null,
                offset: ! $journal && $before !== null ? (int) $before : null,
                cursor: $journal ? $before : null,
                limit: $limit,
                search: $search,
                priority: isset($input['priority']) ? (int) $input['priority'] : null,
            ))->data;

        $lines = [];
        foreach ($data['lines'] ?? [] as $line) {
            $lines[] = ['at' => (string) $line['offset'], 'text' => $line['text']];
        }
        foreach ($data['entries'] ?? [] as $entry) {
            $lines[] = ['at' => $entry['cursor'], 'text' => trim(self::time($entry['time'] ?? null).' '.($entry['unit'] ?? '')).': '.$entry['message']];
        }
        $back = $journal ? ($data['back_cursor'] ?? null) : ($data['back_offset'] ?? null);

        return ['lines' => $lines, 'back' => $back === null ? null : (string) $back, 'stopped' => (string) ($data['search_stopped'] ?? '')];
    }
}
