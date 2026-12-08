<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Services\AccountabilityPdfService;
use App\Support\MyAccountability;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/** My Assets: what the logged-in employee holds, from the accountability ledger. */
class MyAssetController extends Controller
{
    public function index()
    {
        $mine = MyAccountability::for(Auth::user());

        return Inertia::render('Admin/MyAsset', [
            'myAssets' => $mine->assets,
            'personalAssets' => $mine->personal(),
            'sharedAssets' => $mine->shared(),
            'accountabilitySummary' => $mine->summary(),
            'issueTypes' => config('asset-accountability.issue_types'),
        ]);
    }

    /** Everyone can export the assets they are accountable for (personal and shared), whatever the branch. */
    public function exportExcel()
    {
        // Same list as the My Assets page (the accountability ledger).
        $ids = MyAccountability::for(Auth::user())->assets->pluck('id')->all();
        $assets = Asset::with(['supplier', 'user', 'accountableUsers', 'photoSubmissions'])
            ->whereIn('id', $ids)
            ->get()
            ->sort(fn ($a, $b) => strnatcasecmp((string) $a->asset_tag, (string) $b->asset_tag))
            ->values();

        return app(\App\Services\AssetMasterlistWorkbook::class)
            ->download($assets, 'my-assets-'.now()->format('Y-m-d').'.xlsx');
    }

    public function accountabilityPdf()
    {
        $user = Auth::user()->load(['department', 'branches']);
        $mine = MyAccountability::for($user);
        $pdf = app(AccountabilityPdfService::class)->render(
            $user,
            $mine->personal(),
            $mine->shared(),
            $mine->openRows,
        );

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="asset-accountability-'.str()->slug($user->name).'.pdf"',
        ]);
    }
}
