<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetStaffRequest;
use App\Models\SystemLog;
use App\Services\AssetAccountabilityService;
use App\Services\AssetTickets;
use App\Services\ImageOptimizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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
            // Lock the holder's row so two quick submissions can't both pass the duplicate check.
            AssetAssignment::whereKey($assignment->id)->lockForUpdate()->first();

            $duplicate = AssetStaffRequest::where('asset_id', $asset->id)
                ->where('user_id', $request->user()->id)
                ->where('kind', $kind)
                ->whereIn('status', ['open', 'in_progress'])
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages([
                    'request' => $kind === 'return'
                        ? 'You already have an open return request for this asset.'
                        : 'You already have an open issue report for this asset. IT will follow up on it.',
                ]);
            }

            $staffRequest = AssetStaffRequest::create($fields + [
                'asset_id' => $asset->id,
                'assignment_id' => $assignment->id,
                'user_id' => $request->user()->id,
                'kind' => $kind,
                'photo_path' => $request->hasFile('photo') ? ImageOptimizer::store($request->file('photo'), 'asset-staff-requests') : null,
                'status' => 'open',
            ]);

            app(AssetTickets::class)->open($staffRequest, $asset, $request->user());
            $this->log($request, $asset, $staffRequest);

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

    private function log(Request $request, Asset $asset, AssetStaffRequest $staffRequest): void
    {
        try {
            $what = $staffRequest->kind === 'return'
                ? 'requested a return'
                : 'reported an issue ('.str_replace('_', ' ', $staffRequest->issue_type).')';
            SystemLog::create([
                'user_id' => $request->user()->id,
                'action' => $staffRequest->kind === 'return' ? 'Request Asset Return' : 'Report Asset Issue',
                'module' => AssetAccountabilityService::LOG_MODULE,
                'description' => "{$asset->asset_tag}: {$request->user()->name} {$what}. Request #{$staffRequest->id}.",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        } catch (\Throwable) {
            // Logging must not undo the request.
        }
    }
}
