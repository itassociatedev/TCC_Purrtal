<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\RunAssetExport;
use App\Models\SystemLog;
use App\Support\AssetAccess;
use App\Support\AssetTask;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** Background imports and downloads shown in the progress box. A task is only visible to the user who started it. */
class AssetTaskController extends Controller
{
    public function export(Request $request)
    {
        $user = $request->user();
        abort_unless(AssetAccess::allows($user, AssetAccess::EXPORT), 403);
        $data = $request->validate(['task' => ['required', 'string', 'regex:/^[a-z0-9]{10,40}$/'], 'ids' => ['required', 'string']]);
        // One comma-separated field: a field per asset is cut off by PHP's max_input_vars.
        $ids = collect(explode(',', $data['ids']))->map(fn ($id) => (int) $id)->filter()->unique()->values();
        abort_if($ids->isEmpty(), 422, 'No assets were selected for the export.');
        AssetAccess::assertVisibleIds($user, $ids);

        $disk = Storage::disk('local');
        foreach ($disk->files('asset-exports') as $old) {
            if ($disk->lastModified($old) < now()->subDay()->getTimestamp()) $disk->delete($old);
        }

        SystemLog::create(['user_id' => $user->id, 'action' => 'Export', 'module' => 'Asset Management Module', 'description' => 'Exported '.$ids->count().' asset(s) to the Excel masterlist.', 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
        AssetTask::put($user->id, $data['task'], ['type' => 'export', 'state' => 'queued', 'label' => 'Excel file, '.$ids->count().' asset(s)']);
        if (AssetTask::workerRunning()) {
            RunAssetExport::dispatch($user->id, $ids->all(), $data['task'], (string) config('app.url'));
        } else {
            set_time_limit(600);
            RunAssetExport::dispatchSync($user->id, $ids->all(), $data['task'], (string) config('app.url'));
        }

        return response()->json(['task' => $data['task']]);
    }

    public function show(Request $request, string $task)
    {
        $state = AssetTask::get($request->user()->id, $task);
        abort_unless($state, 404);

        return response()->json(array_diff_key($state, ['file' => true]));
    }

    public function download(Request $request, string $task)
    {
        abort_unless(AssetAccess::allows($request->user(), AssetAccess::EXPORT), 403);
        $file = AssetTask::get($request->user()->id, $task)['file'] ?? null;
        abort_unless($file && Storage::disk('local')->exists($file), 404);

        return Storage::disk('local')->download($file, 'asset-masterlist-'.now()->format('Y-m-d').'.xlsx');
    }
}
