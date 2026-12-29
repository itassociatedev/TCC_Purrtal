<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\AuthorizesAssetChanges;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Services\AssetAccountabilityService;
use App\Support\AccountabilityContext;
use App\Support\AssetAccess;
use App\Support\AssetRules;
use Illuminate\Http\Request;

/** Puts assets under a main item (a PC tower with its monitor and mouse), and takes them out again. */
class AssetSetController extends Controller
{
    use AuthorizesAssetChanges;

    public const RULES = ['ids' => 'required|array|min:1|max:50', 'ids.*' => 'integer|distinct'];

    public function store(Request $request, AssetAccountabilityService $service)
    {
        $data = $request->validate(self::RULES + ['main_id' => 'required|integer']);
        $this->authorizeIds($request, [...$data['ids'], $data['main_id']]);
        $main = Asset::findOrFail($data['main_id']);
        $service->addToSet($main, $data['ids'], AccountabilityContext::fromRequest($request, 'set'));

        return back()->with('success', "Finished. Set saved under {$main->name} ({$main->asset_tag}).");
    }

    public function remove(Request $request, AssetAccountabilityService $service)
    {
        $data = $request->validate(self::RULES);
        $this->authorizeIds($request, $data['ids']);
        $service->removeFromSet($data['ids']);

        return back()->with('success', 'Finished. Removed from the set. The holder stays the same.');
    }

    private function authorizeIds(Request $request, array $ids): void
    {
        $this->authorizeAsset($request, AssetAccess::canDirectly($request->user(), AssetAccess::ASSIGN));
        AssetRules::refuseArchived($ids);
        if (!$this->isApprovalReplay($request)) {
            AssetAccess::assertVisibleIds($request->user(), $ids);
        }
    }
}
