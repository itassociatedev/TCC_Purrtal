<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\RunAssetExport;
use App\Jobs\RunAssetStickers;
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
        abort_unless(AssetAccess::allows($request->user(), AssetAccess::EXPORT), 403);

        return $this->start($request, RunAssetExport::class, 'export', 'Excel file', 'Exported %d asset(s) to the Excel masterlist.');
    }

    public function stickers(Request $request)
    {
        abort_unless(AssetAccess::canPrintAssetStickers($request->user()), 403);

        return $this->start($request, RunAssetStickers::class, 'stickers', 'Stickers', 'Made stickers for %d asset(s).');
    }

    /** @param class-string $job makes a file for the ids it gets */
    private function start(Request $request, string $job, string $type, string $label, string $log)
    {
        $user = $request->user();
        $data = $request->validate([
            'task' => ['required', 'string', 'regex:/^[a-z0-9]{10,40}$/'],
            'ids' => ['required', 'string'],
            'count' => ['nullable', 'integer'],
        ]);
        // One comma-separated field: a field per asset is cut off by PHP's max_input_vars.
        $ids = collect(explode(',', $data['ids']))->map(fn ($id) => (int) $id)->filter()->unique()->values();
        abort_if($ids->isEmpty(), 422, 'No assets were selected.');
        abort_if(isset($data['count']) && (int) $data['count'] !== $ids->count(), 422, 'Not every selected asset reached the server, so nothing was started. Try again.');
        AssetAccess::assertVisibleIds($user, $ids);

        $disk = Storage::disk('local');
        foreach ($disk->files('asset-exports') as $old) {
            if ($disk->lastModified($old) < now()->subDay()->getTimestamp()) $disk->delete($old);
        }

        SystemLog::create(['user_id' => $user->id, 'action' => 'Export', 'module' => 'Asset Management Module', 'description' => sprintf($log, $ids->count()), 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
        AssetTask::put($user->id, $data['task'], ['type' => $type, 'state' => 'queued', 'label' => $label.', '.number_format($ids->count()).' asset(s)']);
        $work = [$user->id, $ids->all(), $data['task'], (string) config('app.url')];
        if (AssetTask::workerRunning()) {
            $job::dispatch(...$work);
        } else {
            // It goes on, and can still be downloaded, when the connection drops meanwhile.
            ignore_user_abort(true);
            set_time_limit(1700);
            $job::dispatchSync(...$work);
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
        $state = AssetTask::get($request->user()->id, $task) ?? [];
        $stickers = ($state['type'] ?? null) === 'stickers';
        abort_unless($stickers ? AssetAccess::canPrintAssetStickers($request->user()) : AssetAccess::allows($request->user(), AssetAccess::EXPORT), 403);
        $file = $state['file'] ?? null;
        abort_unless($file && Storage::disk('local')->exists($file), 404, 'This file is kept for one day and is no longer there. Make it again.');

        return Storage::disk('local')->download($file, ($stickers ? 'asset-stickers-' : 'asset-masterlist-').now()->format('Y-m-d').'.'.pathinfo($file, PATHINFO_EXTENSION));
    }
}
