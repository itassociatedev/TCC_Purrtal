<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\SystemLog;
use App\Services\AssetStickerPdfService;
use App\Support\AssetAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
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
        $ids = $request->input('ids', []);
        $ids = collect(is_string($ids) ? explode(',', $ids) : $ids)->map(fn ($id) => (int) $id)->filter()->unique()->values();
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
            ...\App\Support\AssetPageRows::props('stickers', Auth::user()),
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
                ? \App\Support\AssetQrCode::url($asset)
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

        $asset->public_image_url = \App\Support\AssetQrCode::url($asset);
        $pdf = $pdfService->render([$asset]);
        $safeTag = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $asset->asset_tag) ?: 'asset-'.$asset->id;

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="asset-sticker-'.$safeTag.'.pdf"',
        ]);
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
