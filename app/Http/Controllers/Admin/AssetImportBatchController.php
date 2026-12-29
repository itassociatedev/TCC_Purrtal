<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetImportBatch;
use App\Services\AssetAccountabilityService;
use App\Services\AssetArchiver;
use App\Services\OneDriveAssetPhotoService;
use App\Support\AccountabilityContext;
use App\Support\AssetAccess;
use App\Support\AssetAudit;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AssetImportBatchController extends Controller
{
    public function index()
    {
        $this->authorizeBatchAccess();
        return response()->json(AssetImportBatch::with('uploader:id,name')->latest()->paginate(10));
    }

    public function download(AssetImportBatch $batch)
    {
        $this->authorizeBatchAccess();
        $disk = $this->workbookDisk($batch);
        abort_unless($disk, 404, 'The saved masterlist workbook is missing from available storage.');
        return Storage::disk($disk)->download($batch->stored_path, $batch->original_filename);
    }

    /** "Archive import": only executives and the IT Supervisor. Nothing is deleted. */
    public function reverse(Request $request, AssetImportBatch $batch)
    {
        abort_unless(
            $request->attributes->get('asset_change_approval_bypass')
                || AssetAccess::canDirectly($request->user(), AssetAccess::REVERSE_IMPORT),
            403,
            'Only executives and the IT Supervisor can archive an import.'
        );
        abort_if($batch->status === 'reversed', 422, 'This import batch has already been reversed.');

        $archiveItemId = null;
        $edited = [];
        try {
            $disk = $this->workbookDisk($batch);
            if (!$disk) {
                return back()->withErrors(['batch' => 'The saved masterlist workbook is missing. No asset changes were reversed.']);
            }

            $workbook = Storage::disk($disk)->get($batch->stored_path);
            if (!hash_equals($batch->file_hash, hash('sha256', $workbook))) {
                return back()->withErrors(['batch' => 'The saved workbook has changed and cannot be archived safely. No asset changes were reversed.']);
            }
            $mimeType = $this->mimeTypeForWorkbook((string) $batch->original_filename);
            $archiveFilename = $this->archiveFilename($batch);

            $accountability = app(AssetAccountabilityService::class);
            $ctx = AccountabilityContext::fromRequest($request, 'import_reversal');
            // Assets that someone changed or archived after the import stay as they are, so no later work is lost.
            $untouchedItems = function () use ($batch, &$edited) {
                $edited = [];
                $items = $batch->items()->with('asset')->lockForUpdate()->get()->filter(function ($item) use (&$edited) {
                    if ($item->asset && hash('sha256', json_encode($item->asset->getAttributes(), JSON_UNESCAPED_UNICODE)) === $item->after_hash) {
                        return true;
                    }
                    $edited[] = $item->asset?->asset_tag ?? 'an asset that is already archived';

                    return false;
                });
                abort_if($items->isEmpty() && $edited, 422, 'Every asset of this import was changed or archived after it, so there is nothing left to archive. Nothing was changed.');

                return $items;
            };

            // Upload before the transaction: a slow upload must not keep the imported assets locked for everyone else.
            $untouchedItems();
            $archiveItemId = app(OneDriveAssetPhotoService::class)->archiveMasterlist($workbook, $archiveFilename, $mimeType)['item_id'];

            DB::transaction(function () use ($batch, $untouchedItems, $accountability, $ctx) {
                abort_if(AssetImportBatch::whereKey($batch->id)->lockForUpdate()->value('status') === 'reversed', 422, 'This import batch has already been reversed.');
                $items = $untouchedItems();
                $archiver = app(AssetArchiver::class);
                foreach ($items as $item) {
                    $asset = $item->asset;
                    if ($item->created_by_batch) {
                        // Archive, never delete: the tag stays reserved and the asset can be restored.
                        $archiver->archive($asset, auth()->id(), null, AssetArchiver::REASON_IMPORT_REVERSAL);
                    } elseif ($item->before_values) {
                        $before = $item->before_values;
                        $beforeUserId = !empty($before['user_id']) ? (int) $before['user_id'] : null;
                        // Imports before 2026-12-19 did not save the group, only the linked user.
                        $holders = $before['__holders'] ?? ($beforeUserId !== ($asset->user_id ? (int) $asset->user_id : null)
                            ? ['type' => 'individual', 'ids' => array_filter([$beforeUserId]), 'leader' => $beforeUserId]
                            : null);
                        if ($holders && $holders['ids']) {
                            if ($accountability->giveBack($asset, $holders, $ctx) < count($holders['ids'])) {
                                // Someone's account is gone: keep the names and status of the people who are left.
                                unset($before['assigned_personnel'], $before['asset_status']);
                            }
                        } elseif ($holders) {
                            $accountability->release($asset, 'import_reversed', $ctx);
                        }
                        unset($before['user_id'], $before['accountability_type'], $before['__holders']);
                        $asset->fill($before);
                        $asset->saveQuietly();
                    }
                }

                $batch->update(['status' => 'reversed', 'reversed_at' => now()]);
            });
        } catch (HttpExceptionInterface $exception) {
            $this->removeOrphanedArchive($archiveItemId, $batch->id);

            return back()->withErrors(['batch' => $exception->getMessage()]);
        } catch (ConnectionException $exception) {
            Log::warning('OneDrive could not be reached to archive a saved masterlist.', [
                'batch_id' => $batch->id,
                'exception' => $exception->getMessage(),
            ]);

            return back()->withErrors([
                'batch' => 'OneDrive cannot be reached. Nothing was changed and the workbook is still in Saved Imports. Try again when the internet is back.',
            ]);
        } catch (RequestException $exception) {
            $this->removeOrphanedArchive($archiveItemId, $batch->id);
            Log::warning('OneDrive could not archive a saved masterlist.', [
                'batch_id' => $batch->id,
                'status' => $exception->response->status(),
            ]);

            return back()->withErrors([
                'batch' => 'OneDrive could not archive the workbook (HTTP '.$exception->response->status().'). No asset changes were reversed.',
            ]);
        } catch (QueryException $exception) {
            $this->removeOrphanedArchive($archiveItemId, $batch->id);
            Log::error('The asset import reversal database transaction failed.', ['batch_id' => $batch->id]);

            return back()->withErrors([
                'batch' => 'The asset changes could not be reversed. The workbook remains in Saved Imports; check OneDrive for a possible archived copy before retrying.',
            ]);
        } catch (RuntimeException $exception) {
            $this->removeOrphanedArchive($archiveItemId, $batch->id);
            Log::warning('The saved masterlist could not be archived to OneDrive.', [
                'batch_id' => $batch->id,
                'reason' => $exception->getMessage(),
            ]);

            return back()->withErrors([
                'batch' => 'The workbook could not be archived to OneDrive: '.$exception->getMessage().' No asset changes were reversed.',
            ]);
        }

        AssetAudit::log('Archive import', "Archived import batch #{$batch->id} ({$batch->original_filename}): its new assets were archived and changed assets restored.".($edited ? ' Left as they are, because they were changed after the import: '.implode(', ', $edited).'.' : ''), 'warning');

        return back()->with('success', 'Import archived. Assets it created are now in Archived Assets, changed assets are back to their earlier values, and the workbook was archived to OneDrive.'
            .($edited ? ' '.count($edited).' asset(s) were changed after the import, so they were left as they are: '.implode(', ', array_slice($edited, 0, 20)).(count($edited) > 20 ? ' and '.(count($edited) - 20).' more' : '').'.' : ''));
    }

    private function archiveFilename(AssetImportBatch $batch): string
    {
        $filename = basename(str_replace('\\', '/', $batch->original_filename));
        $filename = preg_replace('/[<>:"\/\\\\|?*\x00-\x1F]/', '-', $filename) ?? '';
        $filename = trim($filename, " .\t\n\r\0\x0B");

        return 'batch-'.$batch->id.'-'.($filename !== '' ? $filename : 'masterlist.xlsx');
    }

    private function mimeTypeForWorkbook(string $filename): string
    {
        return match (strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
            'csv' => 'text/csv',
            'txt' => 'text/plain',
            'xls' => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            default => 'application/octet-stream',
        };
    }

    private function workbookDisk(AssetImportBatch $batch): ?string
    {
        $disks = array_unique(['local', config('filesystems.default'), 'public']);
        foreach ($disks as $disk) {
            if (is_string($disk) && Storage::disk($disk)->exists($batch->stored_path)) {
                return $disk;
            }
        }

        return null;
    }

    private function removeOrphanedArchive(?string $itemId, int $batchId): void
    {
        // Archived twice at once: both uploads are the same file, and the one that finished is using it.
        if (blank($itemId) || AssetImportBatch::whereKey($batchId)->value('status') === 'reversed') {
            return;
        }

        try {
            app(OneDriveAssetPhotoService::class)->delete($itemId);
        } catch (RequestException $exception) {
            Log::error('A OneDrive masterlist archive could not be removed after the database rollback.', [
                'batch_id' => $batchId,
                'status' => $exception->response->status(),
            ]);
        } catch (RuntimeException $exception) {
            Log::error('A OneDrive masterlist archive could not be removed after the database rollback.', [
                'batch_id' => $batchId,
                'reason' => $exception->getMessage(),
            ]);
        }
    }

    private function authorizeBatchAccess(): void
    {
        $user = auth()->user();
        abort_unless(
            AssetAccess::allows($user, AssetAccess::IMPORT) || AssetAccess::allows($user, AssetAccess::REVERSE_IMPORT),
            403
        );
    }
}
