<?php

namespace App\Http\Controllers\Admin;

use App\Exports\ArchivedAssetsExport;
use App\Http\Controllers\Concerns\AuthorizesAssetChanges;
use App\Http\Controllers\Controller;
use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetStaffRequest;
use App\Models\SystemLog;
use App\Models\User;
use App\Services\ArchivedAssetSets;
use App\Services\AssetAccountabilityService;
use App\Services\AssetArchiver;
use App\Services\AssetChangeApprovalService;
use App\Services\AssetPhotoFiles;
use App\Support\AccountabilityContext;
use App\Support\AssetAccess;
use App\Support\AssetAudit;
use App\Support\AssetRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

/** Archives assets with a photo, and lists, exports and restores archived ones. */
class AssetArchiveController extends Controller
{
    use AuthorizesAssetChanges;

    /** What each sortable column sorts by. Only these reach the query. */
    private const ARCHIVED_SORTS = [
        'name' => 'name',
        'asset_tag' => 'asset_tag',
        'category' => 'category',
        'department' => 'department',
        'branch' => 'branch',
        'archived_at' => 'archived_at',
        'archiver' => '(select users.name from users where users.id = archived_assets.archived_by)',
        'archive_reason' => 'archive_reason',
    ];

    private const ARCHIVED_PER_PAGE = 10;

    public function archived(Request $request)
    {
        $user = $request->user();
        abort_unless(AssetAccess::canViewArchived($user), 403, 'Only executives and the IT Supervisor can view every archived asset.');

        $search = trim((string) ($request->validate(['search' => ['nullable', 'string', 'max:120']])['search'] ?? ''));
        $sort = $request->query('sort');
        $sort = is_string($sort) && isset(self::ARCHIVED_SORTS[$sort]) ? $sort : null;
        $direction = $request->query('direction') === 'desc' ? 'desc' : 'asc';

        $query = ArchivedAsset::query()
            ->with(['archiver:id,name', 'archiveRequester:id,name'])
            ->when($search !== '', fn ($query) => $query->whereAny(['name', 'asset_tag', 'category', 'department', 'branch'], 'like', '%'.$search.'%'))
            // Blanks stay at the bottom in both directions.
            ->when($sort, fn ($query) => $query
                ->orderByRaw('case when coalesce('.self::ARCHIVED_SORTS[$sort].", '') = '' then 1 else 0 end")
                ->orderByRaw(self::ARCHIVED_SORTS[$sort].' '.$direction))
            ->latest('archived_at')
            ->orderBy('id');
        // Restoring the last row of the last page opens the page before it, not an empty one.
        $found = $query->count();
        $page = min(max(1, (int) $request->query('page', 1)), max(1, (int) ceil($found / self::ARCHIVED_PER_PAGE)));

        return Inertia::render('Admin/ArchivedAssets', [
            'assets' => $query->paginate(
                self::ARCHIVED_PER_PAGE,
                ['id', 'name', 'asset_tag', 'category', 'department', 'branch', 'archived_at', 'archived_by', 'archive_requested_by', 'archive_reason', 'archive_proof_path'],
                'page',
                $page,
                $found
            )->through(fn (ArchivedAsset $asset) => $asset->setAttribute(
                'proof_url',
                $asset->archive_proof_path ? route('admin.assets.archived.proof', $asset) : null
            )),
            'total' => ArchivedAsset::count(),
            'filters' => ['search' => $search, 'sort' => $sort, 'direction' => $direction],
            'canRestore' => AssetAccess::canDirectly($user, AssetAccess::RESTORE),
        ]);
    }

    public function exportArchivedAssets()
    {
        abort_unless(AssetAccess::canViewArchived(Auth::user()), 403, 'Only executives and the IT Supervisor can export archived assets.');

        return Excel::download(new ArchivedAssetsExport(), 'archived_assets.xlsx');
    }

    /** The photo of the broken asset taken when it was archived. */
    public function archivedProof(Request $request, ArchivedAsset $archivedAsset)
    {
        $user = $request->user();
        abort_unless(
            AssetAccess::canViewArchived($user)
                || (int) $archivedAsset->archived_by === (int) $user->id
                || (int) $archivedAsset->archive_requested_by === (int) $user->id,
            403
        );
        $headers = ['Cache-Control' => 'private, max-age=300'];
        $path = (string) $archivedAsset->archive_proof_path;
        if ($path !== '' && Storage::disk('local')->exists($path)) {
            return AssetPhotoFiles::fromServer($request, $path, $headers);
        }

        abort_unless(filled($archivedAsset->archive_proof_onedrive_item_id), 404);

        return AssetPhotoFiles::fromOneDrive($request, $archivedAsset->archive_proof_onedrive_item_id, 'OneDrive returned an unsupported archive proof image.', $headers);
    }

    private const PROOF_HELD_NOTE = ' OneDrive cannot be reached, so the photo is kept here and will upload by itself later.';

    /** Archive, never delete. A photo of the broken asset is required every time. */
    public function archive(Request $request, Asset $asset)
    {
        $user = $request->user();
        $this->authorizeAsset(
            $request,
            AssetAccess::canDirectly($user, AssetAccess::ARCHIVE) && AssetAccess::canSeeAsset($user, $asset),
            'You cannot archive this asset directly.'
        );
        $request->validate(
            ['proof_photo' => AssetArchiver::PROOF_RULES],
            ['proof_photo.required' => 'Add a photo of the asset before archiving it.']
        );

        $photosHeld = AssetArchiver::waitingPhotosNote([$asset->id]);
        $archiver = app(AssetArchiver::class);
        $proofAssetTag = $asset->asset_tag;
        $proofAssetBranch = $asset->branch;
        $proofPath = $archiver->storeProof($request->file('proof_photo'));
        try {
            // An approval runs inside a transaction: assets:upload-held-proofs uploads the photo afterwards, so no row waits for OneDrive.
            $proofUpload = $this->isApprovalReplay($request) ? ['held' => true] : $archiver->uploadProof($asset, $proofPath);
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($proofPath);
            Log::warning('Asset archive proof could not be saved to OneDrive.', [
                'asset_id' => $asset->id,
                'exception' => $exception->getMessage(),
            ]);

            return back()->withErrors(['proof_photo' => 'The proof photo could not be saved to OneDrive. The asset was not archived.']);
        }

        try {
            DB::transaction(function () use ($asset, $archiver, $proofPath, $proofUpload, $request, $proofAssetTag, $proofAssetBranch) {
                $asset = Asset::query()->lockForUpdate()->findOrFail($asset->id);
                abort_if($asset->archived_at, 404);
                abort_if(
                    $asset->asset_tag !== $proofAssetTag || $asset->branch !== $proofAssetBranch,
                    409,
                    'The asset branch or tag changed while its archive proof was being uploaded. Please retry.'
                );

                $archiver->archive(
                    $asset,
                    Auth::id(),
                    $proofPath,
                    AssetArchiver::REASON_ARCHIVED,
                    $request->attributes->get('asset_change_requested_by'),
                    $proofUpload
                );
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($proofPath);
            $archiver->deleteProofUpload($proofUpload);
            throw $exception;
        }

        return back()->with('success', 'Asset moved to Archived Assets.'.$photosHeld.
            (($proofUpload['held'] ?? false) && !$this->isApprovalReplay($request) ? self::PROOF_HELD_NOTE : ''));
    }

    public function restore(Request $request, ArchivedAsset $archivedAsset)
    {
        $this->authorizeAsset(
            $request,
            AssetAccess::canDirectly($request->user(), AssetAccess::RESTORE),
            'Only the IT Supervisor and the EVP can restore archived assets.'
        );

        $leftOut = 0;
        $setNote = '';
        DB::transaction(function () use ($archivedAsset, &$leftOut, &$setNote) {
            $archivedAsset = ArchivedAsset::query()->lockForUpdate()->findOrFail($archivedAsset->id);
            abort_if(
                Asset::where('asset_tag', $archivedAsset->asset_tag)->exists(),
                409,
                'An active asset already uses this asset tag. Resolve the duplicate before restoring.'
            );

            $attributes = $archivedAsset->getAttributes();
            unset(
                $attributes['id'],
                $attributes['source_asset_id'],
                $attributes['archived_at'],
                $attributes['updated_at'],
                $attributes['accountability_snapshot'],
                $attributes['photo_submissions_snapshot'],
                $attributes['import_item_ids_snapshot'],
                $attributes['set_snapshot'],
                $attributes['archived_by'],
                $attributes['archive_requested_by'],
                $attributes['archive_reason'],
                $attributes['archive_proof_path'],
                $attributes['archive_proof_onedrive_item_id'],
                $attributes['archive_proof_onedrive_url']
            );

            $holders = $this->archivedHolders($archivedAsset);
            if ($holders['ids']) {
                // Written by AssetAccountabilityService below.
                unset($attributes['user_id'], $attributes['assigned_personnel'], $attributes['accountability_type']);
            }

            $asset = new Asset();
            $asset->forceFill($attributes);
            $asset->save();

            $this->restoreArchivedAssetRelationships($archivedAsset, $asset);

            // Restore creates a new asset id. Move this asset's history rows to it (matched on the old
            // id and the tag, in case the old id was reused).
            AssetAssignment::where('asset_id', $archivedAsset->source_asset_id)
                ->where('asset_tag', $archivedAsset->asset_tag)
                ->update(['asset_id' => $asset->id]);

            if ($holders['ids']) {
                $leftOut = count($holders['ids']) - app(AssetAccountabilityService::class)
                    ->giveBack($asset, $holders, AccountabilityContext::fromRequest(request(), 'restore'));
            }
            $setNote = app(ArchivedAssetSets::class)->restore($archivedAsset, $asset->refresh(), AccountabilityContext::fromRequest(request(), 'restore'));
            $this->moveStaffRequests($archivedAsset, $asset);
            AssetChangeApprovalService::assetRestored((int) $archivedAsset->source_asset_id, $asset->id);
            $archivedAsset->delete();
        });

        $requestedBy = $request->attributes->get('asset_change_requested_by');
        AssetAudit::log(
            'Restore',
            "Restored archived asset {$archivedAsset->asset_tag} ({$archivedAsset->name})".($requestedBy ? " requested by user #{$requestedBy}" : '').'.'
        );
        // A photo still waiting for OneDrive stays; assets:upload-held-proofs removes it after the upload.
        if ($archivedAsset->archive_proof_path
            && !DB::table('held_archive_proofs')->where('proof_path', $archivedAsset->archive_proof_path)->exists()) {
            Storage::disk('local')->delete($archivedAsset->archive_proof_path);
        }

        return back()->with('success', 'Asset restored to the overview.'.$setNote.($leftOut
            ? " {$leftOut} earlier holder(s) no longer have an account and were left out. Check who is accountable for it now."
            : ''));
    }

    /** Issue reports and return requests follow the asset to its new id, so My Assets and their tickets still find it. */
    private function moveStaffRequests(ArchivedAsset $archivedAsset, Asset $asset): void
    {
        AssetStaffRequest::where('asset_id', $archivedAsset->source_asset_id)
            ->where('created_at', '<=', $archivedAsset->archived_at)
            ->update(['asset_id' => $asset->id]);

        // Archiving closed the assignment an open request was sent for; restoring opened a new one for the same person.
        $open = AssetAssignment::open()->where('asset_id', $asset->id)->pluck('id', 'user_id');
        AssetStaffRequest::where('asset_id', $asset->id)
            ->where(fn ($query) => $query->whereIn('status', ['open', 'in_progress'])->orWhere('resolution_note', AssetAccountabilityService::LEFT_WHILE_ARCHIVED))
            ->whereHas('assignment', fn ($query) => $query->whereIn('release_reason', ['archived', 'import_reversed'])
                ->where('released_at', '>=', $archivedAsset->archived_at->copy()->subMinute()))
            ->get()
            ->each(fn (AssetStaffRequest $row) => $open->has($row->user_id) && $row->update(['assignment_id' => $open[$row->user_id]]
                + ($row->resolution_note === AssetAccountabilityService::LEFT_WHILE_ARCHIVED ? ['status' => 'open', 'handled_by' => null, 'resolution_note' => null, 'resolved_at' => null] : [])));
    }

    /**
     * Holders to give back on restore: the archived asset_user rows, or for older rows with only a
     * linked user, that user as personal.
     *
     * @return array{type: string, ids: list<int>, leader: ?int, excluded?: list<int>}
     */
    private function archivedHolders(ArchivedAsset $archivedAsset): array
    {
        $rows = collect($archivedAsset->accountability_snapshot ?? []);
        if ($rows->isEmpty()) {
            $userId = $archivedAsset->user_id ? (int) $archivedAsset->user_id : null;

            return ['type' => 'individual', 'ids' => array_filter([$userId]), 'leader' => $userId];
        }

        $type = $rows->contains(fn ($row) => ($row['accountability_type'] ?? null) === 'shared') ? 'shared' : 'individual';
        $ids = $rows->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $leader = $type === 'shared'
            ? (int) ($rows->first(fn ($row) => !empty($row['is_team_leader']))['user_id'] ?? 0) ?: null
            : ($ids[0] ?? null);
        if ($type === 'individual') {
            $ids = array_slice($ids, 0, 1);
        }

        return ['type' => $type, 'ids' => $ids, 'leader' => $leader, 'excluded' => $rows->first()['excluded_user_ids'] ?? []];
    }

    private function restoreArchivedAssetRelationships(ArchivedAsset $archivedAsset, Asset $asset): void
    {
        $photoSubmissions = collect($archivedAsset->photo_submissions_snapshot ?? []);
        $people = ['submitted_by', 'reviewed_by', 'reviewed_on_behalf_of_id'];
        $ids = $photoSubmissions->flatMap(fn ($row) => array_values(array_intersect_key($row, array_flip($people))))->filter()->unique();
        $existing = $ids->isEmpty() ? [] : User::whereIn('id', $ids)->pluck('id')->all();

        foreach ($photoSubmissions as $row) {
            unset($row['id']);
            $row['asset_id'] = $asset->id;
            foreach ($people as $column) {
                if (! in_array((int) ($row[$column] ?? 0), $existing, true)) {
                    $row[$column] = null;
                }
            }
            // A photo must have a sender. When that account is gone, whoever approved or restores it keeps the photo alive.
            $row['submitted_by'] ??= $row['reviewed_by'] ?? Auth::id();
            DB::table('asset_photo_submissions')->insert($row);
        }

        $importItemIds = $archivedAsset->import_item_ids_snapshot ?? [];
        if ($importItemIds !== []) {
            DB::table('asset_import_items')
                ->whereIn('id', $importItemIds)
                ->whereNull('asset_id')
                ->update(['asset_id' => $asset->id]);
        }
    }

    /** Archives several assets; each one needs its own photo (proof_photos[<asset id>]). */
    public function bulkArchive(Request $request)
    {
        $user = $request->user();
        $this->authorizeAsset($request, AssetAccess::canDirectly($user, AssetAccess::ARCHIVE), 'You cannot archive assets directly.');

        $ids = collect((array) $request->input('ids', []))->map(fn ($id) => (int) $id)->all();
        AssetRules::refuseArchived($ids);
        $data = $request->validate(
            [
                'ids' => ['required', 'array', 'min:1'],
                'ids.*' => ['integer', 'distinct'],
                'proof_photos' => ['required', 'array'],
            ] + collect($ids)->mapWithKeys(fn ($id) => ['proof_photos.'.$id => AssetArchiver::PROOF_RULES])->all(),
            ['proof_photos.*.required' => 'Add a photo of every asset before archiving.', 'proof_photos.required' => 'Add a photo of every asset before archiving.']
        );
        if (!$this->isApprovalReplay($request)) {
            AssetAccess::assertVisibleIds($user, $data['ids']);
        }

        $photosHeld = AssetArchiver::waitingPhotosNote($data['ids']);
        $archiver = app(AssetArchiver::class);
        $proofAssets = Asset::active()->whereIn('id', $data['ids'])->get()->keyBy('id');
        abort_unless($proofAssets->count() === count($data['ids']), 404, 'One or more selected assets are no longer active.');
        $proofPaths = [];
        foreach ($data['ids'] as $id) {
            $assetId = (int) $id;
            $asset = $proofAssets->get($assetId);
            $proofPaths[$assetId] = $archiver->storeProof($request->file('proof_photos.'.$assetId));
        }

        $proofUploads = [];
        // An approval runs inside a transaction, so its photos are uploaded afterwards, as in archive().
        $held = $this->isApprovalReplay($request);
        try {
            foreach ($data['ids'] as $id) {
                $assetId = (int) $id;
                // Once OneDrive is out of reach, hold the rest instead of waiting for each one to time out.
                $proofUploads[$assetId] = $held
                    ? ['held' => true]
                    : $archiver->uploadProof($proofAssets->get($assetId), $proofPaths[$assetId]);
                $held = $proofUploads[$assetId]['held'] ?? false;
            }
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete(array_values($proofPaths));
            foreach ($proofUploads as $proofUpload) {
                $archiver->deleteProofUpload($proofUpload);
            }
            Log::warning('Bulk asset archive proofs could not all be saved to OneDrive.', [
                'asset_ids' => array_keys($proofPaths),
                'exception' => $exception->getMessage(),
            ]);

            return back()->withErrors(['proof_photos' => 'The proof photos could not all be saved to OneDrive. No assets were archived.']);
        }

        try {
            $count = DB::transaction(function () use ($data, $archiver, $proofPaths, $proofUploads, $proofAssets, $request) {
                $assets = Asset::active()
                    ->whereIn('id', $data['ids'])
                    ->lockForUpdate()
                    ->get();
                abort_if($assets->count() !== count($data['ids']), 409, 'One or more selected assets are no longer active.');

                foreach ($assets as $asset) {
                    $assetId = (int) $asset->id;
                    $proofAsset = $proofAssets->get($assetId);
                    abort_if(
                        !$proofAsset || $asset->asset_tag !== $proofAsset->asset_tag || $asset->branch !== $proofAsset->branch,
                        409,
                        'An asset branch or tag changed while its archive proof was being uploaded. Please retry.'
                    );
                    $archiver->archive(
                        $asset,
                        Auth::id(),
                        $proofPaths[$assetId] ?? null,
                        AssetArchiver::REASON_ARCHIVED,
                        $request->attributes->get('asset_change_requested_by'),
                        $proofUploads[$assetId] ?? null
                    );
                }

                return $assets->count();
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete(array_values($proofPaths));
            foreach ($proofUploads as $proofUpload) {
                $archiver->deleteProofUpload($proofUpload);
            }
            throw $exception;
        }

        try {
            SystemLog::create([
                'user_id' => Auth::id(),
                'action' => 'Bulk Archive',
                'module' => 'Accountability Management Module',
                'description' => "Archived {$count} assets.",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent()
            ]);
        } catch (\Exception $e) {
            Log::info("Assets bulk archived by User " . Auth::id() . " - Count: " . $count);
        }

        return back()->with('success', "Moved {$count} asset(s) to Archived Assets.".$photosHeld.
            ($held && !$this->isApprovalReplay($request) ? self::PROOF_HELD_NOTE : ''));
    }
}
