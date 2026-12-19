<?php

namespace App\Services;

use App\Http\Controllers\Admin\AssetArchiveController;
use App\Http\Controllers\Admin\AssetImportController;
use App\Http\Controllers\Admin\AssetController;
use App\Http\Controllers\Admin\AssetImportBatchController;
use App\Http\Controllers\Admin\AssetMissingDetailsController;
use App\Http\Controllers\Admin\AssetSettingsController;
use App\Models\Asset;
use App\Models\AssetBranchLocation;
use App\Models\AssetChangeRequest;
use App\Models\AssetDropdownOption;
use App\Models\AssetImportBatch;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use RuntimeException;
use UnexpectedValueException;

class AssetChangeApprovalService
{
    private const ACTION_LABELS = [
        'admin.assets.store' => 'Create asset',
        'admin.assets.update' => 'Edit asset',
        'admin.assets.archive' => 'Archive asset',
        'admin.assets.bulk-transfer' => 'Bulk transfer assets',
        'admin.assets.bulk-archive' => 'Bulk archive assets',
        'admin.assets.unassign' => 'Unassign assets',
        'admin.assets.accountability' => 'Update asset accountability',
        'admin.assets.import' => 'Import asset CSV',
        'admin.assets.import-workbook' => 'Import asset workbook',
        'admin.assets.import-batches.reverse' => 'Reverse saved import',
        'admin.assets.archived.restore' => 'Restore archived asset',
        'admin.assets.confirm-return' => 'Confirm asset return',
        AssetMissingDetailsController::FILL_ACTION => 'Fill missing details',
        'admin.assets.settings.options.store' => 'Add dropdown option',
        'admin.assets.settings.options.update' => 'Rename dropdown option',
        'admin.assets.settings.options.destroy' => 'Remove dropdown option',
        'admin.assets.settings.locations.store' => 'Add sub-location',
        'admin.assets.settings.locations.update' => 'Edit sub-location',
        'admin.assets.settings.locations.destroy' => 'Remove sub-location',
        'admin.assets.settings.branch-prefixes.update' => 'Change tag prefix',
    ];

    /** $summary: what the approver reads, when the caller already knows it. */
    public function submit(Request $request, string $action, ?int $targetId = null, ?string $summary = null): AssetChangeRequest
    {
        if (!isset(self::ACTION_LABELS[$action])) {
            throw new UnexpectedValueException('This asset action cannot be submitted for approval.');
        }

        $payload = $request->input();
        unset($payload['_token'], $payload['_method']);

        $change = AssetChangeRequest::create([
            'requested_by' => $request->user()->id,
            'action' => $action,
            'target_id' => $targetId,
            'summary' => $summary ?? $this->summary($action, $targetId, $payload, $request),
            'payload' => $payload,
            'status' => 'pending',
        ]);

        try {
            $change->update(['files' => $this->storeFiles($request->allFiles(), $change->id)]);
        } catch (\Throwable $exception) {
            try {
                Storage::disk('local')->deleteDirectory('asset-change-requests/'.$change->id);
            } catch (\Throwable $cleanupException) {
                Log::error('Partial asset approval files could not be removed.', [
                    'asset_change_request_id' => $change->id,
                    'exception' => $cleanupException->getMessage(),
                ]);
            }
            try {
                $change->delete();
            } catch (\Throwable $cleanupException) {
                Log::error('An incomplete asset approval request could not be removed.', [
                    'asset_change_request_id' => $change->id,
                    'exception' => $cleanupException->getMessage(),
                ]);
            }

            throw $exception;
        }

        return $change;
    }

    /** Assets this request would overwrite, where the request holds values from before it is approved. */
    public static function assetIds(AssetChangeRequest $change): array
    {
        return match ($change->action) {
            'admin.assets.update', 'admin.assets.accountability', 'admin.assets.archive' => array_filter([(int) $change->target_id]),
            'admin.assets.bulk-transfer', 'admin.assets.bulk-archive', 'admin.assets.unassign' => array_map('intval', (array) ($change->payload['ids'] ?? [])),
            default => [],
        };
    }

    /** Assets saved by someone else after this request's form was opened (or, without that time, after it was sent). */
    public static function newerAssets(AssetChangeRequest $change, Collection $assets): Collection
    {
        $since = $change->created_at;
        $opened = rescue(fn () => Carbon::parse($change->payload['updated_at'] ?? $since), $since, false);
        if ($opened->lt($since)) {
            $since = $opened;
        }

        return $assets->filter(fn (Asset $asset) => $asset->updated_at?->gt($since))->values();
    }

    public function apply(AssetChangeRequest $change, User $reviewer): void
    {
        $payload = $change->payload ?? [];
        $files = $this->restoreFiles($change->files ?? []);
        $request = Request::create('/asset-change-approval/apply', 'POST', $payload, [], $files);
        $session = app('session')->driver();
        $session->forget('errors');
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $reviewer);
        $request->attributes->set('asset_change_approval_bypass', true);
        // Lets the replayed action credit the requester (created_by, archive_requested_by).
        $request->attributes->set('asset_change_requested_by', $change->requested_by);
        // Lets AccountabilityContext::fromRequest() record the requester and request id.
        $request->attributes->set('asset_change_request', $change);

        $application = app();
        $originalRequest = $application->make('request');
        $guard = Auth::guard();
        $currentUser = $guard->user();

        try {
            $application->instance('request', $request);
            $guard->setUser($reviewer);
            $response = $this->dispatch($change, $request);
            $this->ensureNoRedirectErrors($response);
        } finally {
            $guard->setUser($currentUser);
            $application->instance('request', $originalRequest);
        }
    }

    public function discardFiles(AssetChangeRequest $change): void
    {
        $paths = array_values(array_filter(array_map(
            static fn (array $file) => $file['path'] ?? null,
            $change->files ?? []
        )));

        if ($paths && !Storage::disk('local')->delete($paths)) {
            throw new RuntimeException('The approval request files could not be removed from temporary storage.');
        }
    }

    public function cleanupAfterDecision(AssetChangeRequest $change): void
    {
        try {
            $this->discardFiles($change);
        } catch (RuntimeException $exception) {
            Log::warning('Temporary asset approval files could not be cleaned up.', [
                'asset_change_request_id' => $change->id,
            ]);
        }
    }

    private function summary(string $action, ?int $targetId, array $payload, Request $request): string
    {
        $label = self::ACTION_LABELS[$action];
        if ($action === AssetMissingDetailsController::FILL_ACTION) {
            $entries = collect($payload['entries']);
            $count = $entries->flatMap(fn ($entry) => $entry['ids'])->unique()->count();

            return $label.': '.$count.' '.Str::plural('asset', $count).' ('.$entries->pluck('field')->unique()->map(fn ($field) => AssetMissingDetailsController::FIELDS[$field] ?? 'Keep individual')->implode(', ').')';
        }
        if ($action === 'admin.assets.confirm-return') {
            $staffRequest = $targetId ? \App\Models\AssetStaffRequest::with('user:id,name')->find($targetId) : null;
            $returned = $staffRequest ? Asset::find($staffRequest->asset_id) : null;

            return $label.': '.($returned ? $returned->asset_tag.' — '.$returned->name : 'asset')
                .' from '.($staffRequest?->user?->name ?? 'employee')
                .' · condition '.($payload['condition_on_return'] ?? 'not given');
        }
        $asset = $targetId && str_starts_with($action, 'admin.assets.') && !str_contains($action, 'import-batches') && !str_contains($action, 'archived')
            ? Asset::find($targetId)
            : null;

        if ($asset) {
            return $label.': '.$asset->asset_tag.' — '.$asset->name;
        }
        if ($action === 'admin.assets.store') {
            return $label.': '.($payload['name'] ?? 'Unnamed asset').' · '.($payload['branch'] ?? 'No branch');
        }
        if ($action === 'admin.assets.archived.restore') {
            $archived = $targetId ? \App\Models\ArchivedAsset::find($targetId) : null;

            return $label.': '.($archived ? $archived->asset_tag.' — '.$archived->name : 'Unknown asset');
        }
        if ($action === 'admin.assets.import-batches.reverse') {
            $batch = $targetId ? AssetImportBatch::find($targetId) : null;
            return $label.': '.($batch?->original_filename ?? 'Unknown workbook');
        }
        if (isset($payload['ids']) && is_array($payload['ids'])) {
            return $label.': '.count($payload['ids']).' asset(s)';
        }
        if (in_array($action, ['admin.assets.import', 'admin.assets.import-workbook'], true)) {
            return $label.': '.($request->file('file')?->getClientOriginalName() ?? 'Uploaded file');
        }

        return $label;
    }

    private function storeFiles(array $files, int $requestId, string $prefix = ''): array
    {
        $stored = [];
        foreach ($files as $key => $file) {
            $field = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($file)) {
                $stored += $this->storeFiles($file, $requestId, $field);
                continue;
            }
            if (!$file instanceof UploadedFile) {
                continue;
            }

            $path = $file->store('asset-change-requests/'.$requestId, 'local');
            if (!$path) {
                throw new RuntimeException('An uploaded file could not be stored for approval.');
            }
            $stored[$field] = [
                'path' => $path,
                'name' => $file->getClientOriginalName(),
                'mime' => $file->getClientMimeType(),
            ];
        }

        return $stored;
    }

    private function restoreFiles(array $storedFiles): array
    {
        $files = [];
        foreach ($storedFiles as $field => $metadata) {
            $path = $metadata['path'] ?? '';
            if ($path === '' || !Storage::disk('local')->exists($path)) {
                throw new RuntimeException('An approval request file is no longer available.');
            }
            Arr::set($files, $field, new UploadedFile(
                Storage::disk('local')->path($path),
                $metadata['name'] ?? basename($path),
                $metadata['mime'] ?? null,
                null,
                true
            ));
        }

        return $files;
    }

    private function dispatch(AssetChangeRequest $change, Request $request): mixed
    {
        $assets = app(AssetController::class);
        $settings = app(AssetSettingsController::class);
        $assetTargetActions = [
            'admin.assets.update',
            'admin.assets.archive',
            'admin.assets.accountability',
        ];
        $targetAsset = $change->target_id && in_array($change->action, $assetTargetActions, true)
            ? Asset::findOrFail($change->target_id)
            : null;

        $response = match ($change->action) {
            'admin.assets.store' => $assets->store($request),
            'admin.assets.update' => $assets->update($request, $targetAsset),
            'admin.assets.archive' => app(AssetArchiveController::class)->archive($request, $targetAsset),
            'admin.assets.bulk-transfer' => $assets->bulkTransfer($request),
            'admin.assets.bulk-archive' => app(AssetArchiveController::class)->bulkArchive($request),
            'admin.assets.unassign' => $assets->unassign($request),
            AssetMissingDetailsController::FILL_ACTION => app(AssetMissingDetailsController::class)->fill($request),
            'admin.assets.accountability' => $assets->syncAccountability($request, $targetAsset),
            'admin.assets.import' => app(AssetImportController::class)->import($request),
            'admin.assets.import-workbook' => app(AssetImportController::class)->importSpreadsheet($request),
            'admin.assets.confirm-return' => app(\App\Http\Controllers\Admin\AssetStaffRequestController::class)->confirmReturn(
                $request,
                \App\Models\AssetStaffRequest::findOrFail($change->target_id)
            ),
            'admin.assets.import-batches.reverse' => app(AssetImportBatchController::class)->reverse(
                $request,
                AssetImportBatch::findOrFail($change->target_id)
            ),
            'admin.assets.archived.restore' => app(AssetArchiveController::class)->restore($request, \App\Models\ArchivedAsset::findOrFail($change->target_id)),
            'admin.assets.settings.options.store' => $settings->storeOption($request),
            'admin.assets.settings.options.update' => $settings->updateOption($request, AssetDropdownOption::findOrFail($change->target_id)),
            'admin.assets.settings.options.destroy' => $settings->destroyOption(AssetDropdownOption::findOrFail($change->target_id)),
            'admin.assets.settings.locations.store' => $settings->storeLocation($request),
            'admin.assets.settings.locations.update' => $settings->updateLocation($request, AssetBranchLocation::findOrFail($change->target_id)),
            'admin.assets.settings.locations.destroy' => $settings->destroyLocation(AssetBranchLocation::findOrFail($change->target_id)),
            'admin.assets.settings.branch-prefixes.update' => $settings->updateBranchPrefix($request, Branch::findOrFail($change->target_id)),
            default => throw new UnexpectedValueException('The approval request contains an unsupported asset action.'),
        };

        return $response;
    }

    private function ensureNoRedirectErrors(mixed $response): void
    {
        if (!$response instanceof RedirectResponse) {
            return;
        }

        $errors = $response->getSession()->get('errors');
        if ($errors instanceof ViewErrorBag && $errors->any()) {
            throw new RuntimeException(implode(' ', $errors->all()));
        }
    }
}
