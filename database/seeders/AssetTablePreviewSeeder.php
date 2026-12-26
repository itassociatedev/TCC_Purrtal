<?php

namespace Database\Seeders;

use App\Models\Asset;
use App\Models\AssetApprovalDelegation;
use App\Models\AssetApprovalHandoff;
use App\Models\AssetChange;
use App\Models\AssetChangeRequest;
use App\Models\AssetImportBatch;
use App\Models\AssetImportItem;
use App\Models\AssetPhotoSubmission;
use App\Models\AssetStaffRequest;
use App\Models\ArchivedAsset;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Position;
use App\Models\Role;
use App\Models\SystemLog;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Adds representative rows to asset-management support tables for local UI previews. */
class AssetTablePreviewSeeder extends Seeder
{
    private const MARKER = '[DEMO ASSET DATA]';

    public function run(): void
    {
        $staff = User::where('email', 'demo.assets.staff@local.test')->firstOrFail();
        $teammate = User::where('email', 'demo.assets.teammate@local.test')->firstOrFail();
        $assets = Asset::whereIn('asset_tag', [
            'DEMO-EXAMPLE-001', 'DEMO-EXAMPLE-002', 'DEMO-EXAMPLE-003',
            'DEMO-EXAMPLE-004', 'DEMO-EXAMPLE-006', 'DEMO-EXAMPLE-008',
            'DEMO-EXAMPLE-009', 'DEMO-EXAMPLE-010',
        ])->get()->keyBy('asset_tag');
        $archived = ArchivedAsset::where('asset_tag', 'DEMO-EXAMPLE-013')->firstOrFail();
        $pendingChange = AssetChangeRequest::where('status', 'pending')
            ->where('summary', 'like', '%DEMO%')
            ->firstOrFail();
        $issueRequest = AssetStaffRequest::where('kind', 'issue')
            ->where('description', 'like', 'DEMO:%')
            ->firstOrFail();

        $observer = $this->observer($staff);

        $this->changes($assets, $staff);
        $this->historyMetadata($staff);
        $this->detailMarks($assets['DEMO-EXAMPLE-009'], $staff);
        $photos = $this->photos($assets, $staff, $teammate);
        $this->requests($assets, $archived, $staff, $teammate);
        $this->imports($assets, $staff);
        $this->delegations($staff, $teammate);
        $this->handoffs($pendingChange, $photos, $issueRequest, $staff, $teammate);
        $this->excludeFromSharedAsset($assets['DEMO-EXAMPLE-002'], $observer);
        $this->heldArchiveProofPlaceholder($archived);
        $this->systemLogs($assets, $archived, $staff, $teammate);

        $this->command?->info('Asset table preview rows are ready; all added records are marked DEMO.');
    }

    private function observer(User $staff): User
    {
        $existing = User::where('email', 'demo.assets.observer@local.test')->first();
        if ($existing) {
            if ($existing->name !== 'DEMO Asset Observer') {
                throw new RuntimeException('The demo observer email already belongs to another account.');
            }

            return $existing;
        }

        $branch = Branch::where('name', 'Makati')->firstOrFail();
        $department = Department::where('name', 'DEMO Asset Team')->firstOrFail();
        $role = Role::whereRaw('LOWER(name) = ?', ['employee'])->firstOrFail();
        $position = Position::firstOrCreate(['name' => 'DEMO Asset Observer', 'department_id' => $department->id]);

        return User::create([
            'name' => 'DEMO Asset Observer',
            'email' => 'demo.assets.observer@local.test',
            'password' => 'DemoAsset2026!',
            'email_verified_at' => now(),
            'role_id' => $role->id,
            'branch_id' => $branch->id,
            'department_id' => $department->id,
            'position_id' => $position->id,
            'status' => 'Active',
            'is_rotating' => false,
            'device_limit' => 20,
            'authorized_device_ids' => [],
            'failed_login_attempts' => 0,
        ]);
    }

    /** @param array<string, Asset> $assets */
    private function changes($assets, User $staff): void
    {
        $examples = [
            ['DEMO-EXAMPLE-001', [['label' => 'Serial no.', 'from' => 'DEMO-OLD-SERIAL-001', 'to' => 'DEMO-SN-LAP-001']]],
            ['DEMO-EXAMPLE-008', [['label' => 'Condition', 'from' => 'Good', 'to' => 'For Repair']]],
            ['DEMO-EXAMPLE-010', [['label' => 'Warranty', 'from' => '', 'to' => $assets['DEMO-EXAMPLE-010']->warranty_expiration]]],
        ];

        foreach ($examples as [$tag, $details]) {
            $asset = $assets[$tag];
            if (DB::table('asset_changes')->where('asset_id', $asset->id)->where('details', 'like', '%DEMO ASSET DATA%')->exists()) {
                continue;
            }

            AssetChange::create([
                'asset_id' => $asset->id,
                'asset_tag' => $asset->asset_tag,
                'asset_name' => $asset->name,
                'details' => array_map(fn (array $row) => ['label' => self::MARKER.' '.$row['label'], 'from' => (string) $row['from'], 'to' => (string) $row['to']], $details),
                'user_id' => $staff->id,
                'requested_by' => null,
                'ticket_id' => null,
                'created_at' => now()->subDays(3),
            ]);
        }
    }

    private function detailMarks(Asset $asset, User $staff): void
    {
        foreach (['model_no', 'purchase_date'] as $field) {
            DB::table('asset_detail_marks')->updateOrInsert(
                ['asset_id' => $asset->id, 'field' => $field],
                ['holder_id' => $staff->id, 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]
            );
        }
    }

    private function historyMetadata(User $staff): void
    {
        DB::table('assets')
            ->where('asset_tag', 'like', 'DEMO-EXAMPLE-%')
            ->update(['created_by' => $staff->id]);

        DB::table('archived_assets')
            ->where('asset_tag', 'DEMO-EXAMPLE-013')
            ->update([
                'created_by' => $staff->id,
                'archived_by' => $staff->id,
                'archive_requested_by' => $staff->id,
                'archive_reason' => 'archived',
            ]);
    }

    /** @param array<string, Asset> $assets
     *  @return array<string, AssetPhotoSubmission>
     */
    private function photos($assets, User $staff, User $teammate): array
    {
        $rows = [
            'pending' => $this->photo(
                $assets['DEMO-EXAMPLE-003'], 'photo_update', 'pending', $staff, null,
                'DEMO: pending replacement workstation photo.'
            ),
            'approved' => $this->photo(
                $assets['DEMO-EXAMPLE-008'], 'broken_photo', 'approved', $staff, $teammate,
                'DEMO: approved repair-condition photo placeholder.'
            ),
            'rejected' => $this->photo(
                $assets['DEMO-EXAMPLE-010'], 'new_asset', 'rejected', $staff, $teammate,
                'DEMO: rejected photo submission placeholder.'
            ),
        ];

        return $rows;
    }

    private function photo(Asset $asset, string $type, string $status, User $submitter, ?User $reviewer, string $note): AssetPhotoSubmission
    {
        $submission = AssetPhotoSubmission::where('asset_id', $asset->id)
            ->where('submission_type', $type)
            ->where('status', $status)
            ->where('submitted_by', $submitter->id)
            ->first();
        if ($submission) {
            return $submission;
        }

        return AssetPhotoSubmission::create([
            'asset_id' => $asset->id,
            'submission_type' => $type,
            'asset_data' => [
                'name' => $asset->name,
                'asset_tag' => $asset->asset_tag,
                'branch' => $asset->branch,
                'department' => $asset->department,
                'category' => $asset->category,
                'remarks' => self::MARKER.' '.$note,
            ],
            'submitted_by' => $submitter->id,
            'reviewed_by' => $reviewer?->id,
            'temporary_path' => '',
            'status' => $status,
            'rejection_reason' => $status === 'rejected' ? 'DEMO: sample rejection reason; no image was uploaded.' : null,
            'reviewed_at' => $reviewer ? now()->subHours(8) : null,
        ]);
    }

    /** @param array<string, Asset> $assets */
    private function requests($assets, ArchivedAsset $archived, User $staff, User $reviewer): void
    {
        $rows = [
            [$assets['DEMO-EXAMPLE-004']->id, 'admin.assets.update', 'approved', 'DEMO: sample approved edit request.', 'Serial number added.'],
            [$assets['DEMO-EXAMPLE-006']->id, 'admin.assets.update', 'rejected', 'DEMO: sample rejected update request.', 'DEMO: example rejection note.'],
            [$assets['DEMO-EXAMPLE-008']->id, 'admin.assets.archive', 'rejected', 'DEMO: sample archive request rejected.', 'DEMO: keep the device in inventory for now.'],
            [$archived->id, 'admin.assets.archived.restore', 'pending', 'DEMO: sample restore request awaiting review.', null],
        ];

        foreach ($rows as [$targetId, $action, $status, $summary, $note]) {
            $target = $action === 'admin.assets.archived.restore'
                ? $archived
                : Asset::findOrFail($targetId);

            AssetChangeRequest::firstOrCreate(
                ['requested_by' => $staff->id, 'summary' => $summary],
                [
                    'action' => $action,
                    'target_id' => $targetId,
                    'payload' => ['asset_tag' => $target->asset_tag, 'remarks' => self::MARKER.' '.$summary],
                    'comparison' => [[
                        'id' => $target->id,
                        'asset_tag' => $target->asset_tag,
                        'name' => $target->name,
                        'changes' => [['label' => 'Remarks', 'now' => 'Before demo edit', 'then' => 'After demo edit']],
                    ]],
                    'files' => [],
                    'status' => $status,
                    'reviewed_by' => $status === 'pending' ? null : $reviewer->id,
                    'approved_for_id' => $status === 'pending' ? null : $staff->id,
                    'reviewed_at' => $status === 'pending' ? null : ($status === 'approved' ? now()->subDays(2) : now()->subDay()),
                    'review_note' => $note,
                ]
            );
        }
    }

    /** @param array<string, Asset> $assets */
    private function imports($assets, User $staff): void
    {
        $hash = hash('sha256', self::MARKER.' asset import preview workbook');
        $batch = AssetImportBatch::firstOrCreate(
            ['file_hash' => $hash],
            [
                'uploaded_by' => $staff->id,
                'original_filename' => 'DEMO-Asset-Masterlist.xlsx',
                'stored_path' => 'demo/imports/DEMO-Asset-Masterlist.xlsx',
                'created_count' => 2,
                'updated_count' => 1,
                'status' => 'completed',
            ]
        );

        foreach (['DEMO-EXAMPLE-001', 'DEMO-EXAMPLE-003', 'DEMO-EXAMPLE-004'] as $index => $tag) {
            $asset = $assets[$tag];
            AssetImportItem::firstOrCreate(
                ['asset_import_batch_id' => $batch->id, 'asset_id' => $asset->id],
                [
                    'created_by_batch' => $index < 2,
                    'before_values' => $index === 2 ? ['condition' => 'Fair', 'model_no' => null] : null,
                    'after_hash' => hash('sha256', json_encode($asset->only(['name', 'asset_tag', 'category', 'condition', 'model_no', 'serial_no'])) ?: ''),
                ]
            );
        }
    }

    private function delegations(User $supervisor, User $associate): void
    {
        $rows = [
            ['2026-12-20 08:00:00', '2026-12-31 18:00:00', null],
            ['2026-11-20 08:00:00', '2026-11-30 18:00:00', null],
            ['2026-12-28 08:00:00', '2027-01-10 18:00:00', null],
            ['2026-12-01 08:00:00', '2026-12-25 18:00:00', '2026-12-15 09:00:00'],
        ];

        foreach ($rows as [$startsAt, $endsAt, $revokedAt]) {
            AssetApprovalDelegation::firstOrCreate(
                ['supervisor_id' => $supervisor->id, 'associate_id' => $associate->id, 'starts_at' => Carbon::parse($startsAt)],
                ['ends_at' => Carbon::parse($endsAt), 'revoked_at' => $revokedAt ? Carbon::parse($revokedAt) : null]
            );
        }
    }

    /** @param array<string, AssetPhotoSubmission> $photos */
    private function handoffs(AssetChangeRequest $change, $photos, AssetStaffRequest $staffRequest, User $from, User $to): void
    {
        $rows = [
            ['asset_change_request_id' => $change->id, 'status' => 'active', 'taken_back_at' => null],
            ['asset_photo_submission_id' => $photos['pending']->id, 'status' => 'active', 'taken_back_at' => null],
            ['asset_staff_request_id' => $staffRequest->id, 'status' => 'completed', 'taken_back_at' => null],
            ['asset_photo_submission_id' => $photos['rejected']->id, 'status' => 'taken_back', 'taken_back_at' => now()->subDays(2)],
        ];

        foreach ($rows as $row) {
            AssetApprovalHandoff::firstOrCreate(
                [
                    'asset_change_request_id' => $row['asset_change_request_id'] ?? null,
                    'asset_photo_submission_id' => $row['asset_photo_submission_id'] ?? null,
                    'asset_staff_request_id' => $row['asset_staff_request_id'] ?? null,
                    'status' => $row['status'],
                ],
                [
                    'from_user_id' => $from->id,
                    'to_user_id' => $to->id,
                    'taken_back_at' => $row['taken_back_at'],
                ]
            );
        }
    }

    private function excludeFromSharedAsset(Asset $asset, User $observer): void
    {
        DB::table('asset_team_exclusions')->insertOrIgnore([
            'asset_id' => $asset->id,
            'user_id' => $observer->id,
        ]);
    }

    private function heldArchiveProofPlaceholder(ArchivedAsset $asset): void
    {
        $path = 'demo-placeholders/DEMO-EXAMPLE-013-no-photo.jpg';
        DB::table('held_archive_proofs')->insertOrIgnore([
            'proof_path' => $path,
            'source_asset_id' => $asset->source_asset_id ?: $asset->id,
            'asset_tag' => $asset->asset_tag,
            'branch' => $asset->branch,
            'created_at' => now(),
        ]);
    }

    /** @param array<string, Asset> $assets */
    private function systemLogs($assets, ArchivedAsset $archived, User $staff, User $reviewer): void
    {
        $prefix = self::MARKER.' ';
        if (DB::table('system_logs')->where('module', 'Asset Management Module')->where('description', 'like', $prefix.'%')->exists()) {
            return;
        }

        $rows = [
            [$staff, 'Create', "Added {$assets['DEMO-EXAMPLE-001']->asset_tag} to the demo inventory.", 'success', 7],
            [$staff, 'Request', 'Requested a demo asset update for review.', 'warning', 6],
            [$reviewer, 'Approve', 'Approved a demo asset change request.', 'success', 5],
            [$reviewer, 'Reject', 'Rejected a demo archive request.', 'danger', 4],
            [$staff, 'Archive', "Archived {$archived->asset_tag} as a demo record.", 'warning', 3],
            [$reviewer, 'Restore request', "Received a demo restore request for {$archived->asset_tag}.", 'warning', 2],
            [$staff, 'Import', 'Imported the DEMO-Asset-Masterlist.xlsx preview batch.', 'success', 1],
            [$reviewer, 'Photo review', 'Reviewed a demo photo submission placeholder.', 'success', 0],
        ];

        foreach ($rows as [$user, $action, $description, $status, $daysAgo]) {
            SystemLog::create([
                'user_id' => $user->id,
                'module' => 'Asset Management Module',
                'action' => $action,
                'description' => $prefix.$description,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'Local demo data',
                'status' => $status,
                'created_at' => now()->subDays($daysAgo),
                'updated_at' => now()->subDays($daysAgo),
            ]);
        }
    }
}
