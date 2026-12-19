<?php

namespace App\Support;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\User;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use JsonSerializable;

/**
 * The rows of the asset list. The list is searched, filtered and exported in the browser, so it holds every
 * asset the user may see. Plain query rows instead of models, and each row is completed only while it is being
 * sent: with 8,000 assets the models took about 5 seconds and more memory than PHP allows by default.
 * shortcut: about 12,000 assets fit in PHP's default 128 MB, load the list page by page from the server beyond that.
 */
final class AssetListRows
{
    /** What the page uses. Staying at 32 or fewer also halves the memory PHP reserves per row. */
    private const COLUMNS = [
        'id', 'name', 'asset_tag', 'sticker_code', 't_number', 'category', 'classification', 'department', 'branch', 'area',
        'user_id', 'assigned_personnel', 'accountability_type', 'purchase_date', 'supplier_id', 'supplier_name',
        'warranty_expiration', 'deviation', 'condition', 'unit_value', 'qty', 'total_value', 'asset_status', 'image_path',
        'model_no', 'serial_no', 'color', 'remarks', 'created_at', 'updated_at',
    ];

    /** @return list<JsonSerializable> */
    public static function for(User $viewer): array
    {
        $visible = fn () => Asset::active()->visibleTo($viewer);
        $users = User::query()->toBase()->get(['id', 'name', 'status'])->keyBy('id');
        $accountable = DB::table('asset_user')
            ->whereIn('asset_id', $visible()->select('assets.id'))
            ->orderByDesc('is_team_leader')->orderBy('id')
            ->get(['asset_id', 'user_id', 'is_team_leader'])
            ->groupBy('asset_id');
        $open = AssetAssignment::open()
            ->whereIn('asset_id', $visible()->select('assets.id'))
            ->toBase()
            ->get(['id', 'asset_id', 'user_id', 'user_name', 'source', 'released_at', 'acknowledged_at', 'is_team_leader'])
            ->groupBy('asset_id');

        $complete = fn (object $row) => self::complete($row, $users, $accountable->get($row->id) ?? collect(), $open->get($row->id) ?? collect());

        return $visible()->latest()->toBase()->get(self::COLUMNS)
            ->map(fn (object $row) => new class($row, $complete) implements JsonSerializable
            {
                public function __construct(private object $row, private Closure $complete) {}

                public function jsonSerialize(): array
                {
                    return ($this->complete)($this->row);
                }
            })
            ->all();
    }

    /** @return array<string, mixed> */
    private static function complete(object $row, Collection $users, Collection $accountable, Collection $holders): array
    {
        static $assignment = new AssetAssignment; // one object for the pending rule, refilled per holder
        $pending = $holders->filter(fn ($holder) => $assignment->setRawAttributes((array) $holder)->isPendingAcknowledgment());
        $isDisabled = fn ($holder) => $users->get($holder->user_id)?->status === 'Disabled';
        $user = $users->get($row->user_id);

        return [
            ...(array) $row,
            'created_at' => self::utc($row->created_at),
            'updated_at' => self::utc($row->updated_at),
            'user' => $user ? ['id' => $user->id, 'name' => $user->name] : null,
            'accountable_users' => $accountable
                ->filter(fn ($holder) => $users->has($holder->user_id))
                ->map(fn ($holder) => [
                    'id' => $holder->user_id,
                    'name' => $users->get($holder->user_id)->name,
                    'pivot' => ['is_team_leader' => $holder->is_team_leader],
                ])->values()->all(),
            // Acknowledgment badge: null (no holder), acknowledged, pending, or mixed (shared, some pending).
            'acknowledgment_status' => match (true) {
                $holders->isEmpty() => null,
                $pending->isEmpty() => 'acknowledged',
                $pending->count() === $holders->count() => 'pending',
                default => 'mixed',
            },
            'pending_assignment_ids' => $pending->pluck('id')->values()->all(),
            // Clearance view: holders whose account is disabled, and shared assets left without an active leader.
            'disabled_holders' => $holders->filter($isDisabled)->pluck('user_name')->values()->all(),
            'needs_new_leader' => $row->accountability_type === 'shared' && $holders->isNotEmpty()
                && ! $holders->contains(fn ($holder) => $holder->is_team_leader && ! $isDisabled($holder)),
        ];
    }

    /** Same text a model gives. Edit and Transfer send updated_at back, and the server compares it. */
    private static function utc(?string $time): ?string
    {
        static $utc = new DateTimeZone('UTC');

        return $time === null ? null : (new DateTimeImmutable($time))->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z');
    }
}
