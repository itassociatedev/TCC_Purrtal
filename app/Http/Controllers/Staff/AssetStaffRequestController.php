<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetStaffRequest;
use App\Services\AssetTickets;
use App\Services\ImageOptimizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * An employee reports an issue with, or asks to return, an asset they hold. Not queued for approval:
 * it is the employee's own record. It opens an IT ticket linked to the asset (AssetTickets).
 */
class AssetStaffRequestController extends Controller
{
    public function storeIssue(Request $request, Asset $asset)
    {
        $assignment = $this->openAssignment($request, $asset);

        $data = $request->validate([
            'issue_type' => ['required', Rule::in(config('asset-accountability.issue_types'))],
            'description' => ['required', 'string', 'max:1000'],
            'photo' => ['nullable', 'image', 'mimes:jpeg,png,jpg,webp', 'max:5120'],
        ], [
            'description.required' => 'Describe the issue so IT can follow up.',
        ]);

        $staffRequest = $this->create($request, $asset, $assignment, 'issue', [
            'issue_type' => $data['issue_type'],
            'description' => $data['description'],
        ]);

        return $this->respond($request, $staffRequest, 'Your issue report was sent to IT.');
    }

    public function storeReturn(Request $request, Asset $asset)
    {
        $assignment = $this->openAssignment($request, $asset);
        if ($assignment->accountability_type === 'shared' && !$assignment->is_team_leader) {
            abort(403, 'Only the team leader can request a return of a shared asset. Ask your team leader, or report an issue instead.');
        }

        $data = $request->validate([
            'description' => ['nullable', 'string', 'max:1000'],
            'photo' => ['nullable', 'image', 'mimes:jpeg,png,jpg,webp', 'max:5120'],
        ]);

        $staffRequest = $this->create($request, $asset, $assignment, 'return', [
            'description' => $data['description'] ?? '',
        ]);

        return $this->respond($request, $staffRequest, 'Your return request was sent to IT. They will confirm once they receive the asset.');
    }

    private function openAssignment(Request $request, Asset $asset): AssetAssignment
    {
        $assignment = AssetAssignment::open()
            ->where('asset_id', $asset->id)
            ->where('user_id', $request->user()->id)
            ->first();

        abort_unless($assignment, 403, 'This asset is not assigned to you.');

        return $assignment;
    }

    private function create(Request $request, Asset $asset, AssetAssignment $assignment, string $kind, array $fields): AssetStaffRequest
    {
        return DB::transaction(function () use ($request, $asset, $assignment, $kind, $fields) {
            $staffRequest = app(AssetTickets::class)->request($asset, $assignment, $request->user(), $kind, $fields);
            if ($request->hasFile('photo')) {
                $staffRequest->update(['photo_path' => ImageOptimizer::store($request->file('photo'), 'asset-staff-requests')]);
            }

            app(AssetTickets::class)->open($staffRequest, $asset, $request->user());

            return $staffRequest;
        });
    }

    private function respond(Request $request, AssetStaffRequest $staffRequest, string $message)
    {
        if ($code = $staffRequest->ticket?->ticket_code) {
            $message .= " Ticket: {$code}.";
        }

        return $request->expectsJson()
            ? response()->json(['message' => $message, 'request_id' => $staffRequest->id], 201)
            : back()->with('success', $message);
    }
}
