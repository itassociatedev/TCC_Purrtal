<?php

namespace App\Exports;

use App\Models\ArchivedAsset;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class ArchivedAssetsExport implements FromCollection, WithEvents, WithHeadings, WithMapping
{
    public function collection()
    {
        return ArchivedAsset::with(['user', 'supplier'])
            ->latest('archived_at')
            ->get();
    }

    public function headings(): array
    {
        return (new AssetTemplateExport)->headings();
    }

    public function registerEvents(): array
    {
        return (new AssetTemplateExport)->registerEvents();
    }

    public function map($asset): array
    {
        $branch = $asset->branch ?: '-';
        if (is_string($branch) && str_starts_with($branch, '{')) {
            $branch = json_decode($branch)->name ?? $branch;
        } elseif (is_object($branch)) {
            $branch = $branch->name ?? '-';
        }

        return [
            $asset->name ?: '-',
            $asset->asset_tag ?: '-',
            $asset->serial_no ?: '-',
            $asset->model_no ?: '-',
            $asset->color ?: '-',
            $asset->category ?: '-',
            $asset->asset_status ?: 'New',
            $asset->condition ?: 'Good',
            $asset->assigned_personnel ?: ($asset->user?->name ?: '-'),
            $asset->department ?: '-',
            $branch,
            $asset->area ?: '-',
            $asset->supplier_name ?: ($asset->supplier?->name ?: '-'),
            $asset->purchase_date ?: '-',
            $asset->warranty_expiration ?: '-',
            $asset->qty ?? 1,
            $asset->unit_value ?? 0,
            $asset->deviation ?: '-',
        ];
    }
}
