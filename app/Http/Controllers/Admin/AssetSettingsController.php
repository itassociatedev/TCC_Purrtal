<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ArchivedAsset;
use App\Models\Asset;
use App\Models\AssetDropdownOption;
use App\Services\AssetBranchLocationService;
use App\Support\AssetAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class AssetSettingsController extends Controller
{
    private const OPTION_TYPES = ['category', 'status', 'condition', 'area'];

    public function index()
    {
        $this->authorizeSettings();

        return Inertia::render('Admin/AssetSettings', [
            'branches' => app(AssetBranchLocationService::class)->all(),
            'options' => AssetDropdownOption::with('branch:id,name')
                ->orderBy('type')
                ->orderBy('value')
                ->get(),
        ]);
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

        AssetDropdownOption::create([
            'type' => $data['type'],
            'value' => $value,
            'branch_id' => $branchId,
            'branch_name' => $branchName,
        ]);

        return back()->with('success', 'Dropdown option added.');
    }

    public function updateOption(Request $request, AssetDropdownOption $option)
    {
        $this->authorizeSettings();
        $data = $request->validate([
            'value' => ['required', 'string', 'max:255'],
        ]);

        $value = trim($data['value']);
        if ($option->type === 'status' && in_array(mb_strtolower($option->value), ['new', 'assigned', 'in storage'], true) && $value !== $option->value) {
            throw ValidationException::withMessages(['value' => 'This status is used by automatic asset workflows and cannot be renamed.']);
        }
        if ($option->type === 'condition' && mb_strtolower($option->value) === 'good' && $value !== $option->value) {
            throw ValidationException::withMessages(['value' => 'The Good condition is used as the system default and cannot be renamed.']);
        }
        $this->ensureOptionIsUnique($option->type, $value, $option->branch_id, $option->branch_name, $option->id);

        DB::transaction(function () use ($option, $value) {
            if ($value !== $option->value) {
                $this->renameAssetValue($option, $value);
                $option->update(['value' => $value]);
            }
        });

        return back()->with('success', 'Dropdown option updated.');
    }

    public function destroyOption(AssetDropdownOption $option)
    {
        $this->authorizeSettings();
        if ($option->type === 'status' && in_array(mb_strtolower($option->value), ['new', 'assigned', 'in storage'], true)) {
            throw ValidationException::withMessages(['option' => 'This status is required by automatic asset workflows and cannot be removed.']);
        }
        if ($option->type === 'condition' && mb_strtolower($option->value) === 'good') {
            throw ValidationException::withMessages(['option' => 'The Good condition is required as the system default and cannot be removed.']);
        }

        $option->delete();

        return back()->with('success', 'Dropdown option removed. Existing asset records are unchanged.');
    }

    private function authorizeSettings(): void
    {
        abort_unless(AssetAccess::canManageAssetSettings(Auth::user()), 403);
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
