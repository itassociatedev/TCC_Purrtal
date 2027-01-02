<?php

namespace App\Support;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetStaffRequest;
use App\Models\User;
use App\Services\AccountabilityForms;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What one employee is accountable for, read from the accountability ledger (open asset_assignments rows).
 * Used by Profile (My Assets section), the My Assets Excel export and the employee's accountability PDF, so they always agree.
 */
final class MyAccountability
{
    /** @var Collection<int, Asset> assets the user holds, each with a `my_accountability` attribute */
    public Collection $assets;

    /** @var Collection<int, AssetAssignment> the user's open rows, keyed by asset id */
    public Collection $openRows;

    private function __construct(public readonly User $user)
    {
    }

    public static function for(User $user): self
    {
        $self = new self($user);
        $self->load();

        return $self;
    }

    private function load(): void
    {
        $userId = (int) $this->user->id;
        $this->openRows = AssetAssignment::open()->where('user_id', $userId)->get()->keyBy('asset_id');
        $assetIds = $this->openRows->keys()->all();

        $assets = $assetIds === []
            ? collect()
            : Asset::with(['supplier', 'user:id,name'])->whereIn('id', $assetIds)->orderBy('asset_tag')->get();

        // Other holders of the shared assets: names, leader flag and whether they acknowledged. Nothing else about them.
        $sharedIds = $this->openRows->where('accountability_type', 'shared')->keys()->all();
        $coHolders = $sharedIds === []
            ? collect()
            : AssetAssignment::open()->whereIn('asset_id', $sharedIds)->orderByDesc('is_team_leader')->orderBy('user_name')
                ->get(['id', 'asset_id', 'user_id', 'user_name', 'is_team_leader', 'acknowledged_at', 'source'])
                ->groupBy('asset_id');

        $history = $assetIds === []
            ? collect()
            : AssetAssignment::where('user_id', $userId)->whereIn('asset_id', $assetIds)->orderByDesc('assigned_at')->get()->groupBy('asset_id');

        $requests = $assetIds === []
            ? collect()
            : AssetStaffRequest::with('ticket')->where('user_id', $userId)->whereIn('asset_id', $assetIds)->latest()->get()->groupBy('asset_id');

        $states = AccountabilityForms::states($userId);
        $forms = AccountabilityForms::formsOf($states->keys());

        $this->assets = $assets->each(function (Asset $asset) use ($userId, $coHolders, $history, $requests, $states, $forms) {
            /** @var AssetAssignment $row */
            $row = $this->openRows->get($asset->id);
            $holders = $coHolders->get($asset->id, collect());
            $leader = $holders->firstWhere('is_team_leader', true);
            $assetRequests = $requests->get($asset->id, collect());

            $asset->setAttribute('my_accountability', [
                'assignment_id' => $row->id,
                'type' => $row->accountability_type,
                'is_team_leader' => (bool) $row->is_team_leader,
                'leader_name' => $row->accountability_type === 'shared' ? $leader?->user_name : null,
                'members' => $holders->map(fn (AssetAssignment $holder) => [
                    'name' => $holder->user_name,
                    'is_you' => (int) $holder->user_id === $userId,
                    'is_team_leader' => (bool) $holder->is_team_leader,
                    'acknowledged' => !$holder->isPendingAcknowledgment(),
                ])->values()->all(),
                'assigned_at' => $row->assigned_at?->toIso8601String(),
                'acknowledged_at' => $row->acknowledged_at?->toIso8601String(),
                'acknowledgment_method' => $row->acknowledgment_method,
                'signing' => $states->get($row->id, AccountabilityForms::NOT_SIGNED),
                'form' => $forms->get($row->id),
                'pending' => $row->isPendingAcknowledgment(),
                'can_request_return' => $row->accountability_type !== 'shared' || $row->is_team_leader,
                'requests' => $assetRequests->take(5)->map(fn (AssetStaffRequest $request) => [
                    'id' => $request->id,
                    'kind' => $request->kind,
                    'issue_type' => $request->issue_type,
                    'status' => $request->status,
                    'created_at' => $request->created_at?->toIso8601String(),
                    'resolution_note' => $request->resolution_note,
                    'ticket' => $request->ticket?->only(['id', 'ticket_code']),
                ])->values()->all(),
                'has_open_issue' => $assetRequests->contains(fn ($request) => $request->kind === 'issue' && in_array($request->status, ['open', 'in_progress'], true)),
                'has_open_return' => $assetRequests->contains(fn ($request) => $request->kind === 'return' && in_array($request->status, ['open', 'in_progress'], true)),
                'history' => $history->get($asset->id, collect())->map(fn (AssetAssignment $mine) => [
                    'id' => $mine->id,
                    'type' => $mine->accountability_type,
                    'is_team_leader' => (bool) $mine->is_team_leader,
                    'assigned_at' => $mine->assigned_at?->toIso8601String(),
                    'released_at' => $mine->released_at?->toIso8601String(),
                    'release_reason' => $mine->release_reason,
                    'condition_on_return' => $mine->condition_on_return,
                    'acknowledged_at' => $mine->acknowledged_at?->toIso8601String(),
                    'acknowledgment_method' => $mine->acknowledgment_method,
                ])->values()->all(),
            ]);
        })->values();
    }

    public function individual(): Collection
    {
        return $this->assets->filter(fn (Asset $asset) => $asset->my_accountability['type'] !== 'shared')->values();
    }

    public function shared(): Collection
    {
        return $this->assets->filter(fn (Asset $asset) => $asset->my_accountability['type'] === 'shared')->values();
    }

    /** @return array{individual:int, shared:int, open_requests:int, pending?:int} */
    public function summary(): array
    {
        $summary = [
            'individual' => $this->individual()->count(),
            'shared' => $this->shared()->count(),
        ];

        // Only the retired acknowledgment flow counts assets waiting for acknowledgment.
        if (config('asset-accountability.acknowledgment_enabled')) {
            $summary['pending'] = $this->assets->filter(fn (Asset $asset) => $asset->my_accountability['pending'])->count();
        }

        $summary['open_requests'] = AssetStaffRequest::where('user_id', $this->user->id)->whereIn('status', ['open', 'in_progress'])->count();

        return $summary;
    }

    /** The My Assets section of Profile: the list, plus what its details dialog shows. */
    public function forProfile(): array
    {
        $mains = DB::table('asset_set_items')->whereIn('asset_id', $this->assets->pluck('id'))->pluck('main_asset_id', 'asset_id');
        $row = fn (Asset $asset) => [
            'id' => $asset->id,
            'set_main_id' => $mains->get($asset->id),
            'name' => $asset->name,
            'asset_tag' => $asset->asset_tag,
            'category' => $asset->category,
            'condition' => $asset->condition,
            'asset_status' => $asset->asset_status,
            'image_path' => $asset->image_path,
            'assignment_id' => $asset->my_accountability['assignment_id'],
            'type' => $asset->my_accountability['type'],
            'is_team_leader' => $asset->my_accountability['is_team_leader'],
            'leader_name' => $asset->my_accountability['leader_name'],
            'assigned_at' => $asset->my_accountability['assigned_at'],
            'acknowledged_at' => $asset->my_accountability['acknowledged_at'],
            'pending' => $asset->my_accountability['pending'],
            'signing' => $asset->my_accountability['signing'],
            'model_no' => $asset->model_no,
            'serial_no' => $asset->serial_no,
            'sticker_code' => $asset->sticker_code,
            't_number' => $asset->t_number,
            'color' => $asset->color,
            'branch' => $asset->branch,
            'department' => $asset->department,
            'area' => $asset->area,
            'warranty_expiration' => $asset->warranty_expiration,
            'remarks' => $asset->remarks,
            'my_accountability' => $asset->my_accountability,
        ];

        return [
            'statement' => AcknowledgmentText::STATEMENT,
            'summary' => $this->summary(),
            'individual' => $this->individual()->map($row)->values()->all(),
            'shared' => $this->shared()->map($row)->values()->all(),
        ];
    }

    /** Cheap counts for shared props (sidebar): no asset rows are loaded. */
    public static function flags(User $user): array
    {
        $open = AssetAssignment::open()->where('user_id', $user->id);

        return [
            'has_assigned_assets' => (clone $open)->exists(),
            'pending_acknowledgments' => (clone $open)->pendingAcknowledgment()->count(),
        ];
    }
}
