<?php

namespace App\Services;

use App\Models\AssetDropdownOption;

class AssetDropdownOptionService
{
    public function forForms(): array
    {
        $options = AssetDropdownOption::with('branch:id,name')
            ->orderBy('value')
            ->get();

        return [
            'categories' => $options->where('type', 'category')->pluck('value')->values(),
            'statuses' => $options->where('type', 'status')->pluck('value')->values(),
            'conditions' => $options->where('type', 'condition')->pluck('value')->values(),
            'areasByBranch' => $options
                ->where('type', 'area')
                ->filter(fn ($option) => $option->branch_name || $option->branch)
                ->groupBy(fn ($option) => $option->branch_name ?: $option->branch->name)
                ->map(fn ($areas) => $areas->pluck('value')->values())
                ->all(),
        ];
    }
}
