<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** An import file that was checked stays on the server for a day, so importing it does not send it again. */
class CheckedImportFile
{
    private const FOLDER = 'asset-import-checks';

    /** Returns the name to import the file by. Only the person who sent it can use it. */
    public static function keep(User $user, UploadedFile $file): string
    {
        $disk = Storage::disk('local');
        foreach ($disk->files(self::FOLDER) as $old) {
            if ($disk->lastModified($old) < now()->subDay()->getTimestamp()) {
                $disk->delete($old);
            }
        }
        $id = hash_file('sha256', $file->getRealPath());
        $path = $file->storeAs(self::FOLDER, "{$user->id}-{$id}.".strtolower($file->getClientOriginalExtension()), 'local');
        Cache::put(self::key($user, $id), ['path' => $path, 'name' => $file->getClientOriginalName()], now()->addDay());

        return $id;
    }

    /** Puts the checked file in the request as if it had been sent with it. Runs before the approval queue looks for files. */
    public function handle(Request $request, \Closure $next): mixed
    {
        $id = $request->input('checked');
        // Not hasFile(): asking the request for its files makes it remember that there are none.
        if (is_string($id) && ! $request->files->has('file')) {
            $kept = preg_match('/^[a-f0-9]{64}$/', $id) ? Cache::get(self::key($request->user(), $id)) : null;
            if (! $kept || ! Storage::disk('local')->exists($kept['path'])) {
                throw ValidationException::withMessages(['file' => 'The checked file is no longer on the server. Add the file again.']);
            }
            $request->files->set('file', new UploadedFile(Storage::disk('local')->path($kept['path']), $kept['name'], null, null, true));
            $request->request->remove('checked');
            $request->offsetUnset('checked');
        }

        return $next($request);
    }

    private static function key(User $user, string $id): string
    {
        return "asset-import-check-{$user->id}-{$id}";
    }
}
