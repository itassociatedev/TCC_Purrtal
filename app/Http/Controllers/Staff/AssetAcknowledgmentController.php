<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\AssetAssignment;
use App\Models\AssetStaffRequest;
use App\Models\SystemLog;
use App\Services\AssetAccountabilityService;
use App\Services\ImageOptimizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * An employee acknowledges an asset assignment of their own. Not queued for approval: it is the
 * employee's own record. Shared assets: each member acknowledges their own row.
 */
class AssetAcknowledgmentController extends Controller
{
    public function store(Request $request, AssetAssignment $assignment)
    {
        abort_unless(config('asset-accountability.acknowledgment_enabled', false), 404);
        abort_unless((int) $assignment->user_id === (int) $request->user()->id, 403, 'This assignment is not yours.');

        $data = $request->validate([
            'condition' => ['required', Rule::in(['good', 'has_issue'])],
            'issue_type' => ['nullable', Rule::in(config('asset-accountability.issue_types'))],
            'note' => ['nullable', 'string', 'max:1000', 'required_if:condition,has_issue'],
            'photo' => ['nullable', 'image', 'mimes:jpeg,png,jpg,webp', 'max:5120'],
        ], [
            'note.required_if' => 'Describe the issue so IT can follow up.',
        ]);

        $issue = null;
        DB::transaction(function () use ($request, $assignment, $data, &$issue) {
            $row = AssetAssignment::whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            if ($row->released_at) {
                throw ValidationException::withMessages(['assignment' => 'This asset is no longer assigned to you.']);
            }
            if ($row->acknowledged_at) {
                throw ValidationException::withMessages(['assignment' => 'You already acknowledged this asset.']);
            }

            $row->update([
                'acknowledged_at' => now(),
                'acknowledgment_method' => 'in_app',
                'acknowledged_by' => $request->user()->id,
                'acknowledged_ip' => $request->ip(),
                'acknowledged_user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
                'acknowledgment_condition' => $data['condition'],
                'acknowledgment_note' => $data['note'] ?? null,
            ]);

            if ($data['condition'] === 'has_issue') {
                $issue = AssetStaffRequest::create([
                    'asset_id' => $row->asset_id,
                    'assignment_id' => $row->id,
                    'user_id' => $row->user_id,
                    'kind' => 'issue',
                    'issue_type' => $data['issue_type'] ?? 'other',
                    'description' => $data['note'],
                    'photo_path' => $request->hasFile('photo') ? ImageOptimizer::store($request->file('photo'), 'asset-staff-requests') : null,
                    'status' => 'open',
                ]);
                if ($asset = $row->asset) {
                    app(\App\Services\AssetTickets::class)->open($issue, $asset, $request->user());
                }
            }
        });

        $this->log($request, $assignment->fresh(), $issue);

        $message = $issue
            ? 'Asset acknowledged. Your issue report was sent to IT.'
            : 'Asset acknowledged. Thank you.';

        return $request->expectsJson()
            ? response()->json(['message' => $message, 'assignment_id' => $assignment->id, 'issue_id' => $issue?->id])
            : back()->with('success', $message);
    }

    private function log(Request $request, AssetAssignment $row, ?AssetStaffRequest $issue): void
    {
        try {
            SystemLog::create([
                'user_id' => $request->user()->id,
                'action' => 'Acknowledge Asset',
                'module' => AssetAccountabilityService::LOG_MODULE,
                'description' => "{$row->asset_tag}: acknowledged in app by {$row->user_name}"
                    .($issue ? " with an issue reported (request #{$issue->id})." : ' in good condition.'),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        } catch (\Throwable) {
            // Logging must not undo the acknowledgment.
        }
    }
}
