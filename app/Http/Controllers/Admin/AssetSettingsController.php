<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Models\AssetBranchLocation;
use App\Models\AssetDropdownOption;
use App\Models\AssetPhotoSubmission;
use App\Models\Branch;
use App\Services\AssetBranchLocationService;
use App\Services\AssetChangeApprovalService;
use App\Support\AssetAccess;
use App\Support\AssetAudit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class AssetSettingsController extends Controller
{
    private const OPTION_TYPES = ['category', 'status', 'condition', 'area'];

    /** Values the code looks for by name: holders set the statuses, broken assets need a photo, and tickets fill in a condition. */
    private const BUILT_IN = [
        'status' => ['new', 'assigned', 'in storage', 'maintenance', 'inactive', 'disposed'],
        'condition' => ['excellent', 'good', 'fair', 'broken', 'for repair', 'defective', 'missing'],
    ];

    public function index()
    {
        $this->authorizeSettings();

        return Inertia::render('Admin/AssetSettings', [
            'branches' => app(AssetBranchLocationService::class)->all(),
            'branchPrefixes' => Branch::orderBy('name')->get(['id', 'name', 'code']),
            'parentBranches' => Branch::orderBy('name')->get(['id', 'name']),
            'locations' => AssetBranchLocation::with('parent:id,name')->orderBy('name')->get(),
            'qrUploadOn' => AssetDropdownOption::qrUploadOn(),
            'options' => AssetDropdownOption::whereIn('type', self::OPTION_TYPES)->with('branch:id,name')
                ->orderBy('type')
                ->orderBy('value')
                ->get()
                ->each(fn (AssetDropdownOption $option) => $option->setAttribute('built_in', self::isBuiltIn($option))),
        ]);
    }

    /** Takes effect at once, without an approval, for the two who may use it. */
    public function switchQrUpload(Request $request)
    {
        abort_unless(AssetAccess::canSwitchQrUpload($request->user()), 403, 'Only the IT Supervisor and the IT Admin can switch this.');
        $on = $request->validate(['on' => ['required', 'boolean']])['on'];
        $on ? AssetDropdownOption::where(AssetDropdownOption::QR_UPLOAD_OFF)->delete() : AssetDropdownOption::firstOrCreate(AssetDropdownOption::QR_UPLOAD_OFF);
        $what = 'Photo upload on the QR page is '.($on ? 'on' : 'off').'.';
        AssetAudit::log('Asset Settings', $what);

        return back()->with('success', $what);
    }

    public function storeOption(Request $request)
    {
        $this->authorizeSettings();
        $data = $request->validate([
            'type' => ['required', Rule::in(self::OPTION_TYPES)],
            'value' => ['required', 'string', 'max:255'],
            'branch' => ['nullable', 'required_if:type,area', 'string', 'max:255'],
        ]);

        $value = trim($data['value']);
        $location = $data['type'] === 'area'
            ? app(AssetBranchLocationService::class)->findByName($data['branch'])
            : null;
        if ($data['type'] === 'area' && ! $location) {
            throw ValidationException::withMessages(['branch' => 'Choose a valid asset location.']);
        }
        $branchId = $location['branch_id'] ?? null;
        $branchName = $location['branch_name'] ?? null;
        $this->ensureOptionIsUnique($data['type'], $value, $branchId, $branchName);

        return $this->change('options.store', null, "Add {$data['type']}: {$value}".($branchName ? " ({$branchName})" : ''), 'Dropdown option added.',
            fn () => AssetDropdownOption::create([
                'type' => $data['type'],
                'value' => $value,
                'branch_id' => $branchId,
                'branch_name' => $branchName,
            ]));
    }

    public function updateOption(Request $request, AssetDropdownOption $option)
    {
        $this->authorizeSettings();
        $data = $request->validate([
            'value' => ['required', 'string', 'max:255'],
        ]);

        $value = trim($data['value']);
        if ($value !== $option->value && self::isBuiltIn($option)) {
            throw ValidationException::withMessages(['value' => "Purrtal has rules for {$option->value}, so it cannot be renamed. Add a new {$option->type} instead."]);
        }
        $this->ensureOptionIsUnique($option->type, $value, $option->branch_id, $option->branch_name, $option->id);

        return $this->change('options.update', $option->id, "Rename {$option->type}: {$option->value} to {$value}", 'Dropdown option updated.', function () use ($option, $value) {
            if ($value !== $option->value) {
                $this->renameAssetValue($option, $value);
                $option->update(['value' => $value]);
            }
        });
    }

    public function destroyOption(AssetDropdownOption $option)
    {
        $this->authorizeSettings();
        if (self::isBuiltIn($option)) {
            throw ValidationException::withMessages(['option' => "Purrtal has rules for {$option->value}, so it cannot be removed."]);
        }

        return $this->change('options.destroy', $option->id, "Remove {$option->type}: {$option->value}".($option->branch_name ? " ({$option->branch_name})" : ''),
            'Dropdown option removed. Existing asset records are unchanged.', fn () => $option->delete());
    }

    public function storeLocation(Request $request)
    {
        $this->authorizeSettings();
        $data = $this->validateLocation($request);
        $data['name'] = trim($data['name']);
        $data['code'] = mb_strtoupper($data['code']);
        $this->ensureLocationIsUnique($data['name'], $data['code']);

        return $this->change('locations.store', null, "Add sub-location: {$data['name']} ({$data['code']}) under ".Branch::whereKey($data['branch_id'])->value('name'),
            'Asset sub-location added.', fn () => AssetBranchLocation::create($data));
    }

    public function updateLocation(Request $request, AssetBranchLocation $location)
    {
        $this->authorizeSettings();
        $data = $this->validateLocation($request);
        $data['name'] = trim($data['name']);
        $data['code'] = mb_strtoupper($data['code']);
        $this->ensureLocationIsUnique($data['name'], $data['code'], $location->id);

        if ($data['code'] !== $location->code
            && ($this->locationIsInUse($location->name) || $this->tagPrefixIsInUse($location->code))) {
            throw ValidationException::withMessages([
                'code' => 'The tag prefix cannot be changed after it has been used by assets.',
            ]);
        }

        $what = "Edit sub-location: {$location->name} ({$location->code}) to {$data['name']} ({$data['code']}) under ".Branch::whereKey($data['branch_id'])->value('name');

        return $this->change('locations.update', $location->id, $what, 'Asset sub-location updated.', function () use ($location, $data) {
            if ($data['name'] !== $location->name) {
                $this->renameLocationReferences($location, $data['name']);
            }

            $location->update($data);
        });
    }

    public function destroyLocation(AssetBranchLocation $location)
    {
        $this->authorizeSettings();
        if ($this->locationIsInUse($location->name)) {
            throw ValidationException::withMessages([
                'location' => 'This location still has asset records or submissions and cannot be removed.',
            ]);
        }

        return $this->change('locations.destroy', $location->id, "Remove sub-location: {$location->name} ({$location->code})", 'Asset sub-location removed.', function () use ($location) {
            AssetDropdownOption::where('type', 'area')
                ->where('branch_name', $location->name)
                ->delete();
            $location->delete();
        });
    }

    public function updateBranchPrefix(Request $request, Branch $branch)
    {
        $this->authorizeSettings();
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^[A-Za-z]{2,6}$/'],
        ], [
            'code.regex' => 'Use a tag prefix of 2 to 6 letters.',
        ]);

        $code = mb_strtoupper(trim($data['code']));
        $this->ensureBranchPrefixIsUnique($branch, $code);

        return $this->change('branch-prefixes.update', $branch->id, "Change tag prefix: {$branch->name} from ".($branch->code ?: 'none')." to {$code}",
            "The {$branch->name} tag prefix is now {$code}. New asset tags will use this prefix; existing tags stay unchanged.",
            fn () => $branch->update(['code' => $code]));
    }

    /**
     * Run a checked change, or send it to Asset Approvals when the user is not the IT Supervisor. The approval
     * calls the same action again, so every check is repeated on the day it is approved. Both ways are logged.
     */
    private function change(string $action, ?int $targetId, string $what, string $done, \Closure $apply): RedirectResponse
    {
        if (! $this->isApprovedRequest() && ! AssetAccess::canApprove(Auth::user())) {
            $request = app(AssetChangeApprovalService::class)->submit(request(), 'admin.assets.settings.'.$action, $targetId, $what);
            AssetAudit::log('Request', "Submitted asset settings request #{$request->id} for approval: {$what}.");

            return back()->with('success', 'Your request was sent to the IT Supervisor / EVP for approval. Nothing changes until it is approved.');
        }

        DB::transaction($apply);
        AssetAudit::log('Asset Settings', $what.'.');

        return back()->with('success', $done);
    }

    /** An approved request being applied. Set only by AssetChangeApprovalService. */
    private function isApprovedRequest(): bool
    {
        return (bool) request()->attributes->get('asset_change_approval_bypass');
    }

    private static function isBuiltIn(AssetDropdownOption $option): bool
    {
        return in_array(mb_strtolower(trim($option->value)), self::BUILT_IN[$option->type] ?? [], true);
    }

    private function authorizeSettings(): void
    {
        abort_unless($this->isApprovedRequest() || AssetAccess::canManageAssetSettings(Auth::user()), 403);
    }

    private function validateLocation(Request $request): array
    {
        return $request->validate([
            'branch_id' => ['required', 'integer', Rule::exists('branches', 'id')],
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'regex:/^[A-Za-z]{2,6}$/'],
        ], [
            'code.regex' => 'Use a tag prefix of 2 to 6 letters.',
        ]);
    }

    private function ensureLocationIsUnique(string $name, string $code, ?int $exceptId = null): void
    {
        $normalizedName = mb_strtolower(trim($name));
        $normalizedCode = mb_strtolower(trim($code));

        if (Branch::whereRaw('LOWER(name) = ?', [$normalizedName])->exists()
            || AssetBranchLocation::whereRaw('LOWER(name) = ?', [$normalizedName])
                ->when($exceptId, fn ($query) => $query->where('id', '!=', $exceptId))
                ->exists()) {
            throw ValidationException::withMessages(['name' => 'That location name is already in use.']);
        }

        if (Branch::whereRaw('LOWER(code) = ?', [$normalizedCode])->exists()
            || AssetBranchLocation::whereRaw('LOWER(code) = ?', [$normalizedCode])
                ->when($exceptId, fn ($query) => $query->where('id', '!=', $exceptId))
                ->exists()) {
            throw ValidationException::withMessages(['code' => 'That tag prefix is already in use.']);
        }
    }

    private function ensureBranchPrefixIsUnique(Branch $branch, string $code): void
    {
        $normalizedCode = mb_strtolower($code);
        if (Branch::whereRaw('LOWER(code) = ?', [$normalizedCode])
            ->where('id', '!=', $branch->id)
            ->exists()
            || AssetBranchLocation::whereRaw('LOWER(code) = ?', [$normalizedCode])->exists()) {
            throw ValidationException::withMessages([
                'code' => 'That tag prefix is already assigned to another branch or location.',
            ]);
        }
    }

    private function locationIsInUse(string $name): bool
    {
        foreach ([Asset::class, ArchivedAsset::class] as $modelClass) {
            $used = $modelClass::query()
                ->whereNotNull('branch')
                ->get(['branch'])
                ->contains(fn ($asset) => mb_strtolower($this->branchNameFromValue($asset->branch) ?? '') === mb_strtolower($name));
            if ($used) {
                return true;
            }
        }

        return AssetPhotoSubmission::query()
            ->whereNotNull('asset_data')
            ->get(['asset_data'])
            ->contains(fn ($submission) => mb_strtolower(
                $this->branchNameFromValue($submission->asset_data['branch'] ?? null) ?? ''
            ) === mb_strtolower($name));
    }

    private function tagPrefixIsInUse(string $code): bool
    {
        foreach ([Asset::class, ArchivedAsset::class] as $modelClass) {
            if ($modelClass::where('asset_tag', 'like', $code.'-%')->exists()) {
                return true;
            }
        }

        return AssetPhotoSubmission::query()
            ->whereNotNull('asset_data')
            ->get(['asset_data'])
            ->contains(fn ($submission) => str_starts_with(
                mb_strtoupper((string) ($submission->asset_data['asset_tag'] ?? '')),
                mb_strtoupper($code).'-'
            ));
    }

    private function renameLocationReferences(AssetBranchLocation $location, string $newName): void
    {
        foreach ([Asset::class, ArchivedAsset::class] as $modelClass) {
            $modelClass::query()
                ->whereNotNull('branch')
                ->get(['id', 'branch'])
                ->each(function ($asset) use ($location, $newName, $modelClass) {
                    if (mb_strtolower($this->branchNameFromValue($asset->branch) ?? '') !== mb_strtolower($location->name)) {
                        return;
                    }

                    $branch = $asset->branch;
                    if (str_starts_with($branch, '{')) {
                        $decoded = json_decode($branch, true);
                        if (is_array($decoded)) {
                            $decoded['name'] = $newName;
                            $decoded['code'] = $location->code;
                            $branch = json_encode($decoded, JSON_UNESCAPED_UNICODE);
                        } else {
                            $branch = $newName;
                        }
                    } else {
                        $branch = $newName;
                    }

                    $modelClass::whereKey($asset->id)->update(['branch' => $branch]);
                });
        }

        AssetDropdownOption::where('type', 'area')
            ->where('branch_name', $location->name)
            ->update(['branch_name' => $newName]);

        AssetPhotoSubmission::query()
            ->whereNotNull('asset_data')
            ->get()
            ->each(function (AssetPhotoSubmission $submission) use ($location, $newName) {
                $assetData = $submission->asset_data ?? [];
                if (mb_strtolower($this->branchNameFromValue($assetData['branch'] ?? null) ?? '') !== mb_strtolower($location->name)) {
                    return;
                }

                $assetData['branch'] = $newName;
                $submission->update(['asset_data' => $assetData]);
            });
    }

    private function ensureOptionIsUnique(
        string $type,
        string $value,
        ?int $branchId,
        ?string $branchName = null,
        ?int $exceptId = null
    ): void {
        $query = AssetDropdownOption::where('type', $type)
            ->whereRaw('LOWER(value) = ?', [mb_strtolower($value)]);

        if ($type === 'area' && $branchName !== null) {
            $query->where('branch_name', $branchName);
        } elseif ($type === 'area') {
            $query->whereNull('branch_name')->where('branch_id', $branchId);
        } else {
            $query->whereNull('branch_id');
        }
        if ($exceptId !== null) {
            $query->where('id', '!=', $exceptId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages(['value' => 'That option already exists.']);
        }
    }

    private function renameAssetValue(AssetDropdownOption $option, string $newValue): void
    {
        $field = match ($option->type) {
            'category' => 'category',
            'status' => 'asset_status',
            'condition' => 'condition',
            'area' => 'area',
        };

        foreach ([Asset::class, ArchivedAsset::class] as $modelClass) {
            $query = $modelClass::where($field, $option->value);
            if ($option->type === 'area') {
                $branchName = $option->branch_name ?: $option->branch?->name;
                $query->whereNotNull('branch')->get(['id', 'branch'])->each(function ($asset) use ($modelClass, $branchName, $field, $newValue) {
                    if ($this->branchNameFromValue($asset->branch) === $branchName) {
                        $modelClass::whereKey($asset->id)->update([$field => $newValue]);
                    }
                });

                continue;
            }
            $query->update([$field => $newValue]);
        }
    }

    private function branchNameFromValue(?string $value): ?string
    {
        if (! is_string($value) || ! str_starts_with($value, '{')) {
            return $value;
        }

        $branch = json_decode($value, true);

        return is_array($branch) ? ($branch['name'] ?? null) : null;
    }
}
