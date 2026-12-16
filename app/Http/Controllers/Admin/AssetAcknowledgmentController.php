<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AssetAssignment;
use App\Models\SystemLog;
use App\Services\AssetAccountabilityService;
use App\Support\AssetAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * IT records that an employee signed the paper accountability form. Records a fact without
 * changing holders, so it is not queued for approval. Allowed for users who may assign assets
 * directly (AssetAccess::canDirectly(ASSIGN)).
 */
class AssetAcknowledgmentController extends Controller
{
    public function paper(Request $request, AssetAssignment $assignment)
    {
        $data = $this->validated($request);

        $marked = $this->markPaper($request, collect([$assignment->id]), $data['acknowledged_at']);
        if ($marked === 0) {
            return back()->withErrors(['assignment' => 'This assignment is already acknowledged or no longer open.']);
        }

        return back()->with('success', "Marked as acknowledged on paper for {$assignment->user_name}.");
    }

    public function paperBulk(Request $request)
    {
        $data = $this->validated($request, [
            'assignment_ids' => ['required', 'array', 'min:1', 'max:2000'],
            'assignment_ids.*' => ['integer', 'exists:asset_assignments,id'],
        ]);

        $marked = $this->markPaper($request, collect($data['assignment_ids']), $data['acknowledged_at']);

        return back()->with('success', $marked === 0
            ? 'Nothing to mark: the selected assignments are already acknowledged.'
            : "Marked {$marked} assignment(s) as acknowledged on paper.");
    }

    private function validated(Request $request, array $extra = []): array
    {
        abort_unless(config('asset-accountability.acknowledgment_enabled', false), 404);
        abort_unless(AssetAccess::canDirectly($request->user(), AssetAccess::ASSIGN), 403, 'Only IT supervisors and asset managers can record paper acknowledgments.');

        $data = $request->validate($extra + [
            'acknowledged_at' => ['nullable', 'date', 'before_or_equal:today'],
        ]);
        $data['acknowledged_at'] = isset($data['acknowledged_at'])
            ? Carbon::parse($data['acknowledged_at'])->startOfDay()
            : now();

        return $data;
    }

    /** Only open, unacknowledged rows are marked; acknowledged ones keep their original record. */
    private function markPaper(Request $request, $ids, Carbon $date): int
    {
        $rows = AssetAssignment::whereIn('id', $ids->unique()->all())
            ->whereNull('released_at')
            ->whereNull('acknowledged_at')
            ->get();
        if ($rows->isEmpty()) {
            return 0;
        }

        DB::transaction(function () use ($rows, $request, $date) {
            AssetAssignment::whereIn('id', $rows->pluck('id'))->update([
                'acknowledged_at' => $date,
                'acknowledgment_method' => 'paper',
                'acknowledged_by' => $request->user()->id,
                'updated_at' => now(),
            ]);

            try {
                SystemLog::create([
                    'user_id' => $request->user()->id,
                    'action' => 'Paper Acknowledgment',
                    'module' => AssetAccountabilityService::LOG_MODULE,
                    'description' => 'Marked acknowledged on paper ('.$date->format('M j, Y').'): '
                        .$rows->map(fn ($row) => "{$row->asset_tag} – {$row->user_name}")->implode('; ').'.',
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);
            } catch (\Throwable) {
                // Logging must not undo the acknowledgment.
            }
        });

        return $rows->count();
    }
}
