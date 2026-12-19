<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Supplier;
use App\Models\SystemLog;
use App\Models\User;
use App\Services\AssetStickerPdfService;
use App\Support\AssetAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

/** Excel, CSV and PDF exports, and the QR stickers. */
class AssetExportController extends Controller
{
    /** Excel masterlist (Asset Roll layout) for the assets the user is looking at; ids come from the overview table. */
    public function exportExcel(Request $request)
    {
        $user = $request->user();
        abort_unless(AssetAccess::allows($user, AssetAccess::EXPORT), 403);
        $ids = collect($request->input('ids', []))->map(fn ($id) => (int) $id)->filter()->unique()->values();
        abort_if($ids->isEmpty(), 422, 'No assets were selected for the export.');
        // Only rows from the list the user can see.
        AssetAccess::assertVisibleIds($user, $ids);

        $assets = Asset::with(['user', 'supplier', 'accountableUsers', 'photoSubmissions'])
            ->whereIn('id', $ids)
            ->get()
            ->sort(fn ($a, $b) => strnatcasecmp((string) $a->asset_tag, (string) $b->asset_tag))
            ->values();

        try {
            SystemLog::create(['user_id' => Auth::id(), 'action' => 'Export', 'module' => 'Asset Management Module', 'description' => 'Exported '.$assets->count().' asset(s) to the Excel masterlist.', 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
        } catch (\Throwable $e) {
            Log::info('Asset Excel export by user '.Auth::id());
        }

        return app(\App\Services\AssetMasterlistWorkbook::class)->download($assets, 'asset-masterlist-'.now()->format('Y-m-d').'.xlsx');
    }

    public function stickers()
    {
        abort_unless(\App\Support\AssetAccess::canPrintAssetStickers(Auth::user()), 403);

        return Inertia::render('Admin/AssetStickers', [
            'assets' => Asset::select(['id', 'name', 'asset_tag', 'branch', 'department'])
                ->visibleTo(Auth::user())
                ->orderBy('asset_tag')
                ->get(),
        ]);
    }

    public function stickerPdf(Request $request, AssetStickerPdfService $stickerPdf)
    {
        abort_unless(\App\Support\AssetAccess::canPrintAssetStickers(Auth::user()), 403);

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'distinct', 'exists:assets,id'],
        ]);
        AssetAccess::assertVisibleIds(Auth::user(), $validated['ids']);

        $assets = Asset::select(['id', 'name', 'asset_tag', 'image_path', 'qr_code'])
            ->whereIn('id', $validated['ids'])
            ->orderBy('asset_tag')
            ->get();

        $assets->each(function (Asset $asset) {
            $asset->public_image_url = filled($asset->image_path)
                ? $this->stickerQrUrl($asset)
                : null;
        });

        return response($stickerPdf->render($assets), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="asset-stickers.pdf"',
        ]);
    }

    public function sticker(Request $request, Asset $asset, AssetStickerPdfService $pdfService)
    {
        abort_unless(AssetAccess::canPrintAssetStickers($request->user()), 403);
        abort_unless(AssetAccess::canSeeAsset($request->user(), $asset), 403);
        abort_if(blank($asset->image_path), 404, 'This asset does not have an image linked yet.');

        $asset->public_image_url = $this->stickerQrUrl($asset);
        $pdf = $pdfService->render([$asset]);
        $safeTag = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $asset->asset_tag) ?: 'asset-'.$asset->id;

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="asset-sticker-'.$safeTag.'.pdf"',
        ]);
    }

    /**
     * Link printed in a sticker QR code: <APP_URL>/a/<permanent code>. It survives edits, transfers,
     * archive + restore and APP_KEY changes; only a change of APP_URL (the domain) needs a reprint.
     * Built from APP_URL, not from the address the printing browser used: a sticker printed while browsing
     * http://localhost would send phones to their own "localhost". APP_URL must be an address phones can
     * reach (this PC's Wi-Fi IP while testing, the real domain once deployed).
     */
    private function stickerQrUrl(Asset $asset): string
    {
        if (blank($asset->qr_code)) {
            // Safety net for rows created without model events (e.g. raw inserts).
            $asset->qr_code = \App\Support\AssetQrCode::generate();
            Asset::whereKey($asset->id)->whereNull('qr_code')->update(['qr_code' => $asset->qr_code]);
            $asset->qr_code = Asset::whereKey($asset->id)->value('qr_code') ?? $asset->qr_code;
        }

        $appUrl = rtrim((string) config('app.url'), '/');
        if ($appUrl === '') {
            return route('assets.qr', ['code' => $asset->qr_code]);
        }

        // Scheme, host and port all come from APP_URL (an https domain stays https even if printed over http).
        return $appUrl.route('assets.qr', ['code' => $asset->qr_code], false);
    }

    // 🟢 FIXED: Export function rewritten to avoid closure scope issues, match React headers, and fix Excel '#' dates
    public function export(Request $request)
    {
        $user = $request->user();
        abort_unless(AssetAccess::allows($user, AssetAccess::EXPORT), 403);

        try {
            SystemLog::create([
                'user_id' => Auth::id(),
                'action' => 'Export',
                'module' => 'Asset Management Module',
                'description' => "Exported Asset records to CSV.",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent()
            ]);
        } catch (\Exception $e) {
            Log::info("Asset records exported by User " . Auth::id());
        }

        $assets = Asset::visibleTo($user)->with(['user', 'supplier', 'photoSubmissions'])->latest()->get();
        $fileName = "assets_records_export_" . date('Y-m-d') . ".csv";

        $headers = [
            "Content-type"        => "text/csv",
            "Content-Disposition" => "attachment; filename=$fileName",
            "Pragma"              => "no-cache",
            "Cache-Control"       => "must-revalidate, post-check=0, pre-check=0",
            "Expires"             => "0"
        ];

        return response()->streamDownload(function() use ($assets) {
            $file = fopen('php://output', 'w');
            // Write UTF-8 BOM so Excel opens it properly
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));

            // Headers exactly matching Assets.jsx
            fputcsv($file, [
                'Asset Name', 'Asset Tag', 'Serial No.', 'Model No.', 'Color', 
                'Category', 'Status', 'Condition', 'Assigned Personnel', 
                'Department', 'Branch', 'Area', 'Supplier', 'Purchased Date', 
                'Warranty Exp.', 'Depreciation (Months)', 'Qty', 'Unit Value', 'Total Value',
                'Acc. Depreciation', 'Current Book Value', 'Photo Link'
            ]);

            foreach ($assets as $asset) {
                $personnelName = $asset->user ? $asset->user->name : ($asset->assigned_personnel ?: '-');
                
                $branchName = '-';
                if ($asset->branch) {
                    if (is_string($asset->branch) && str_starts_with($asset->branch, '{')) {
                        $decoded = json_decode($asset->branch);
                        $branchName = $decoded->name ?? $asset->branch;
                    } else {
                        $branchName = is_object($asset->branch) ? ($asset->branch->name ?? '') : $asset->branch;
                    }
                }

                // Format Dates (fixes Excel '#')
                $pDateStr = $asset->purchase_date ? date('M d, Y', strtotime($asset->purchase_date)) : '-';
                $wDateStr = $asset->warranty_expiration ? date('M d, Y', strtotime($asset->warranty_expiration)) : '-';

                // Calculate Depreciation Months
                $monthsStr = '-';
                if ($asset->purchase_date) {
                    $pTime = strtotime($asset->purchase_date);
                    if ($pTime) {
                        $diffDays = floor((time() - $pTime) / 86400);
                        $months = round($diffDays / 30.44);
                        $monthsStr = max(0, $months) . ' Months';
                    }
                }

                // Calculate Financials
                $qty = $asset->qty ?? 1;
                $unitValue = $asset->unit_value ?? 0;
                $originalValue = $asset->total_value ?? ($unitValue * $qty);
                $accumulated = 0;
                $current = $originalValue;

                if ($asset->purchase_date && $originalValue > 0) {
                    $pTime = strtotime($asset->purchase_date);
                    if ($pTime) {
                        $pYear = (int)date('Y', $pTime);
                        $pMonth = (int)date('n', $pTime);
                        $pDay = (int)date('j', $pTime);
                        
                        $tYear = (int)date('Y');
                        $tMonth = (int)date('n');
                        $tDay = (int)date('j');

                        $monthsAlive = (($tYear - $pYear) * 12) + ($tMonth - $pMonth);
                        if ($tDay < $pDay) {
                            $monthsAlive--;
                        }
                        $monthsAlive = max(0, $monthsAlive);

                        $depreciationRatio = min($monthsAlive / 60, 1); // 60 months (5 years)
                        $accumulated = $originalValue * $depreciationRatio;
                        $current = $originalValue - $accumulated;
                    }
                }

                fputcsv($file, [
                    $asset->name ?? '-',
                    $asset->asset_tag ?? '-',
                    $asset->serial_no ?: '-',
                    $asset->model_no ?: '-',
                    $asset->color ?: '-',
                    $asset->category ?: '-',
                    $asset->asset_status ?: 'New',
                    $asset->condition ?: 'Good',
                    $personnelName,
                    $asset->department ?: '-',
                    $branchName,
                    $asset->area ?: '-',
                    $asset->supplier_name ?: '-',
                    $pDateStr,
                    $wDateStr,
                    $monthsStr, 
                    $qty,
                    $unitValue,
                    $originalValue,
                    number_format($accumulated, 2, '.', ''),
                    number_format($current, 2, '.', ''),
                    $this->assetPhotoLink($asset)
                ]);
            }
            fclose($file);
        }, $fileName, $headers);
    }

    private function assetPhotoLink(Asset $asset): string
    {
        $approved = $asset->photoSubmissions
            ->where('status', 'approved')
            ->whereNotNull('onedrive_item_id')
            ->sortByDesc('reviewed_at')
            ->first();
        if ($approved) return route('assets.photo.show', $asset->id);
        if (empty($asset->image_path)) return '-';
        if (str_starts_with($asset->image_path, '/')) return url($asset->image_path);
        if (preg_match('/^https?:\/\//i', $asset->image_path)) return $asset->image_path;

        return Storage::disk('public')->url($asset->image_path);
    }

    public function pdf(Request $request)
    {
        $user = $request->user();
        $ids = collect($request->input('ids', []))->map(fn ($id) => (int) $id)->filter()->unique()->values();
        abort_if($ids->isEmpty(), 422, 'No assets were selected for the PDF.');
        // Assets in the user's list scope, or assets the user is accountable for (My Assets).
        $ownIds = Asset::whereIn('id', $ids)
            ->where(fn ($query) => $query->where('user_id', $user->id)
                ->orWhereHas('accountableUsers', fn ($people) => $people->where('users.id', $user->id)))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $allowedIds = array_unique(array_merge($ownIds, AssetAccess::visibleIds($user, $ids)));
        abort_if(count($allowedIds) !== $ids->count(), 403, 'One or more selected assets are outside your branch or team.');

        $assets = Asset::with(['user.department', 'user.branch', 'user.branches', 'accountableUsers.department', 'accountableUsers.branch', 'accountableUsers.branches'])
            ->whereIn('id', $ids)
            ->get()
            ->sort(fn ($a, $b) => strnatcasecmp((string) $a->asset_tag, (string) $b->asset_tag))
            ->values();

        // Group by accountable employee: asset_user pivot rows, plus assets.user_id when it has no pivot row.
        $employees = [];
        $unassigned = collect();
        foreach ($assets as $asset) {
            $people = $asset->accountableUsers->keyBy('id');
            if ($asset->user && ! $people->has($asset->user->id)) {
                $people->put($asset->user->id, $asset->user);
            }
            if ($people->isEmpty()) {
                $unassigned->push($asset);

                continue;
            }
            foreach ($people as $person) {
                $type = $person->pivot?->accountability_type ?? $asset->accountability_type ?? 'individual';
                $employees[$person->id] ??= ['user' => $person, 'personal' => collect(), 'shared' => collect(), 'lead' => []];
                $employees[$person->id][$type === 'shared' ? 'shared' : 'personal']->push($asset);
                if ($person->pivot?->is_team_leader) {
                    $employees[$person->id]['lead'][$asset->id] = true;
                }
            }
        }

        // Open history rows per employee, for "date issued" and each asset's acknowledgment line.
        $openRows = AssetAssignment::open()
            ->whereIn('asset_id', $assets->pluck('id'))
            ->get()
            ->groupBy('user_id');

        $forms = collect($employees)
            ->map(function ($form) use ($openRows) {
                // Shared assets this employee leads come first; tag order is otherwise kept.
                $form['shared'] = $form['shared']->sortBy(fn ($asset) => isset($form['lead'][$asset->id]) ? 0 : 1)->values();
                $form['assignments'] = ($openRows[$form['user']->id] ?? collect())->keyBy('asset_id');

                return $form;
            })
            ->sortBy(fn ($form) => mb_strtolower((string) $form['user']->name))
            ->values();

        $pdf = app(\App\Services\AssetAccountabilityFormPdfService::class)->render($forms, $unassigned);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="asset-accountability-forms-'.now()->format('Ymd').'.pdf"',
        ]);
    }

    // 🟢 FIXED: Required functions to catch the 500 error from the React interface background logs
    public function logExport(Request $request)
    {
        try {
            SystemLog::create([
                'user_id' => Auth::id(),
                'action' => 'Export',
                'module' => 'Asset Management Module',
                'description' => "Exported Asset records to CSV (Frontend Trigger).",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent()
            ]);
            return back();
        } catch (\Exception $e) {
            Log::error("Failed to log asset export: " . $e->getMessage());
            return back();
        }
    }
}
