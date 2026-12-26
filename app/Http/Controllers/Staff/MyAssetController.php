<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Services\AccountabilityPdfService;
use App\Support\MyAccountability;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** My Assets: what the logged-in employee holds, from the accountability ledger. */
class MyAssetController extends Controller
{
    /** My Assets is a section of Profile. Notifications and old links still come here. */
    public function index(Request $request)
    {
        $assetId = (int) $request->query('asset');

        return redirect()->route('profile.edit', $assetId > 0 ? ['asset' => $assetId] : ['assets' => 1]);
    }

    /** Everyone can export the assets they are accountable for (individual and shared), whatever the branch. */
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
        $user = Auth::user()->load(['department', 'branch', 'branches']);
        $mine = MyAccountability::for($user);
        $pdf = app(AccountabilityPdfService::class)->render(
            $user,
            $mine->individual(),
            $mine->shared(),
            $mine->openRows,
        );

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="asset-accountability-'.str()->slug($user->name).'.pdf"',
        ]);
    }
}
