<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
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
