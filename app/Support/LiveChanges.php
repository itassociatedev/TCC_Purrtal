<?php

namespace App\Support;

use App\Models\Asset;
use App\Models\User;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/**
 * Lets open pages follow what others save (resources/js/Utils/live.mjs). Every write to a watched table gives its topic a
 * new mark. The notification check each page already makes carries the marks in one header, and a page asks for data only
 * when a mark it cares about moved. Watching the tables covers every way of saving, also jobs and other modules.
 */
final class LiveChanges
{
    public const HEADER = 'X-Live';

    private const TOPICS = [
        'assets' => ['assets', 'asset_user', 'asset_assignments', 'asset_set_items', 'asset_photo_submissions', 'asset_detail_marks', 'archived_assets'],
        'approvals' => ['asset_change_requests', 'asset_photo_submissions', 'asset_staff_requests', 'asset_approval_delegations', 'asset_approval_handoffs', 'accountability_forms'],
        'settings' => ['asset_dropdown_options', 'asset_branch_locations', 'branches'],
        'tickets' => ['tickets', 'ticket_activities', 'ticket_assignment_handovers'],
    ];

    /** Marks remembered per topic. A page that missed more than these loads its list again. */
    private const REMEMBERED = 200;

    /** More changed assets than this at once: the page loads its list again, in parts. */
    private const AT_ONCE = 500;

    /** @var array<string, string> topic => time of its first write that is not announced yet */
    private static array $waiting = [];

    public static function watch(Application $app): void
    {
        self::$waiting = [];
        Event::listen(QueryExecuted::class, fn (QueryExecuted $query) => self::seen($query->sql));
        // Announced only once others can read it.
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) {
            if ($event->connection->transactionLevel() === 0) self::announce();
        });
        Event::listen([JobAttempted::class, CommandFinished::class], fn () => self::announce());
        $app->terminating(fn () => self::announce());
    }

    private static function seen(string $sql): void
    {
        if (!preg_match('/^\s*(insert (?:ignore )?into|update|delete from|replace into)\s+[`"]?(\w+)/i', $sql, $write)) {
            return;
        }
        $topics = array_keys(array_filter(self::TOPICS, fn (array $tables) => in_array(strtolower($write[2]), $tables, true)));
        // Of a person only the name and whether the account is disabled show in the asset lists.
        if (strtolower($write[2]) === 'users' && preg_match('/[`"](name|status)[`"]\s*=/i', $sql)) {
            $topics = ['assets'];
        }
        foreach ($topics as $topic) {
            // A little earlier: a row can carry a time taken just before it was written.
            self::$waiting[$topic] ??= now()->subSeconds(5)->toDateTimeString();
        }
    }

    public static function announce(): void
    {
        if (!self::$waiting) {
            return;
        }
        [$waiting, self::$waiting] = [self::$waiting, []];

        // Following along is an extra: the save itself must never fail because of it.
        rescue(fn () => Cache::lock('live-changes', 5)->block(3, function () use ($waiting) {
            foreach ($waiting as $topic => $from) {
                $log = Cache::get("live:{$topic}") ?? self::newLog();
                $log['from'][++$log['last']] = $from;
                $log['from'] = array_slice($log['from'], -self::REMEMBERED, null, true);
                Cache::forever("live:{$topic}", $log);
            }
        }));
    }

    /** @return array<string, string> topic => mark. Read it before the data it stands for. */
    public static function marks(): array
    {
        return rescue(fn () => collect(Cache::many(array_map(fn ($topic) => "live:{$topic}", array_keys(self::TOPICS))))
            ->mapWithKeys(function ($log, $key) {
                // Started here after a cache clear, so the pages opened from now on can name what they have.
                $log ??= Cache::add($key, $new = self::newLog(), now()->addYears(5)) ? $new : Cache::get($key);

                return [substr($key, 5) => "{$log['name']}.{$log['last']}"];
            })->all(), []);
    }

    /** @return array{name: string, last: int, from: array<int, string>} */
    private static function newLog(): array
    {
        return ['name' => Str::random(6), 'last' => 0, 'from' => []];
    }

    public static function header(): string
    {
        return http_build_query(self::marks());
    }

    /** When the first change after this mark was made, or null when that is no longer known. */
    private static function firstAfter(string $topic, string $mark): ?string
    {
        $log = Cache::get("live:{$topic}");
        [$name, $number] = explode('.', $mark) + [1 => ''];
        if (!$log || $name !== $log['name'] || !ctype_digit($number)) {
            return null;
        }
        $later = array_filter($log['from'], fn ($key) => $key > (int) $number, ARRAY_FILTER_USE_KEY);

        return count($later) === $log['last'] - (int) $number && $later ? min($later) : null;
    }

    /**
     * The rows of an asset page that changed after the mark the page has.
     *
     * @return array{mark: string, full: bool, rows?: array, gone?: list<int>, total?: int}
     */
    public static function rows(string $page, User $user, string $mark): array
    {
        $now = self::marks()['assets'] ?? '0';
        $answer = fn (array $data) => ['mark' => $now, 'full' => false, ...$data];
        if ($mark === $now) {
            return $answer(['rows' => [], 'gone' => [], 'total' => AssetPageRows::count($page, $user)]);
        }
        $from = self::firstAfter('assets', $mark);
        $ids = $from === null ? null : self::assetsChangedSince($from);
        if ($ids === null || count($ids) > self::AT_ONCE) {
            return $answer(['full' => true]);
        }

        $rows = $ids ? json_decode(json_encode(AssetPageRows::rows($page, $user, $ids)), true) : [];

        return $answer([
            'rows' => $rows,
            // Archived, or moved out of what this person may see. The page only had ids it was allowed to have.
            'gone' => array_values(array_diff($ids, array_column($rows, 'id'))),
            'total' => AssetPageRows::count($page, $user),
        ]);
    }

    /** @return list<int> */
    private static function assetsChangedSince(string $from): array
    {
        $limit = self::AT_ONCE + 1;
        $since = fn (string $table, string $column = 'asset_id') => DB::table($table)->where("{$table}.updated_at", '>=', $from)->limit($limit)->pluck($column);

        return Asset::query()->toBase()->where('updated_at', '>=', $from)->limit($limit)->pluck('id')
            ->merge($since('asset_assignments'))
            ->merge($since('asset_photo_submissions'))
            ->merge($since('asset_detail_marks'))
            ->merge($since('archived_assets', 'source_asset_id'))
            ->merge(DB::table('asset_assignments')->join('users', 'users.id', '=', 'asset_assignments.user_id')
                ->whereNull('asset_assignments.released_at')->where('users.updated_at', '>=', $from)
                ->limit($limit)->pluck('asset_assignments.asset_id'))
            ->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }
}
