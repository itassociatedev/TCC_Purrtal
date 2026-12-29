<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetApprovalHandoff;
use App\Models\AssetDropdownOption;
use App\Models\AssetPhotoSubmission;
use App\Support\AssetAudit;
use App\Models\User;
use App\Notifications\AssetReviewFeedback;
use App\Services\AssetAccountabilityService;
use App\Services\AssetChangeApprovalService;
use App\Services\AssetPhotoFiles;
use App\Services\ImageOptimizer;
use App\Support\AccountabilityContext;
use App\Services\OneDriveAssetPhotoService;
use App\Support\AssetAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class AssetPhotoController extends Controller
{
    public function capture(Request $request)
    {
        abort_unless(AssetAccess::allows($request->user(), AssetAccess::SUBMIT_PHOTOS), 403);

        return redirect()->route('admin.assets.entry', $request->only('asset_id'));
    }

    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless(AssetAccess::canViewAssetApprovals($user), 403);

        return redirect()->route('admin.assets.approvals.index', ['tab' => 'photos']);
    }

    public function submit(Request $request)
    {
        $user = $request->user();
        abort_unless(AssetAccess::allows($user, AssetAccess::SUBMIT_PHOTOS), 403);
        $data = $request->validate([
            'asset_id' => ['required', 'exists:assets,id'],
            'photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ]);
        abort_unless(AssetAccess::canSeeAsset($user, Asset::findOrFail($data['asset_id'])), 403, 'This asset is outside your branch.');

        $photo = $request->file('photo');
        if (AssetPhotoSubmission::where('asset_id', $data['asset_id'])->where('status', 'pending')->exists()) {
            throw ValidationException::withMessages(['photo' => 'This asset already has a photo waiting for IT review.']);
        }
        $contents = $this->compressedJpeg($photo);
        $path = $this->storePendingPhoto($photo, $contents);
        $submission = AssetPhotoSubmission::create(['asset_id' => $data['asset_id'], 'submission_type' => 'photo_update', 'submitted_by' => $request->user()->id, 'temporary_path' => $path]);
        $message = 'Photo submitted for IT review.';
        if (AssetAccess::savesOwnPhotos($user)) {
            $error = $this->approveOwn($submission, $user);
            $message = $error ? self::OWN_PHOTO_WAITS.$error : 'Photo saved.';
        } else {
            AssetChangeApprovalService::notifyApprovers($user, 'sent an asset photo for review.', (string) Asset::find($data['asset_id'])?->name, 'photos');
        }

        // A photo round (resources/js/Utils/photoQueue.mjs) sends its photos one by one behind the page.
        return $request->wantsJson()
            ? response()->json(['message' => $message])
            : back()->with('success', $message);
    }

    /** Before the reason, when a photo that needs no review could not be saved at once. */
    public const OWN_PHOTO_WAITS = 'The photo was kept in Photo Submissions but is not on the asset yet. ';

    /** For someone whose own photos need no review (AssetAccess::savesOwnPhotos). Returns why it stays pending, or null when it is saved. */
    public function approveOwn(AssetPhotoSubmission $submission, User $user): ?string
    {
        // Each photo gets its own time: up to 50 assets can be added at once, each with a photo.
        if ((int) ini_get('max_execution_time') > 0) {
            set_time_limit(120);
        }
        $error = $this->applyDecision($submission, 'approved', null, $user->id, AssetAccess::decidingOnBehalfOf($user, $submission));
        if (! $error) {
            $this->closeHandoffs($submission, 'approved');
        }

        return $error;
    }

    private const ONEDRIVE_UNREACHABLE = 'OneDrive cannot be reached. The photo is safe here and stays pending. Approve it again when the internet is back.';

    public function decide(Request $request, AssetPhotoSubmission $submission)
    {
        $user = $request->user();
        abort_unless(AssetAccess::canDecide($user, $submission), 403, 'Only the IT Supervisor, the EVP, or someone this photo was handed to can review it.');

        $data = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'reason' => ['required_if:decision,rejected', 'nullable', 'string', 'max:1000'],
        ]);
        // A second click, or someone else was first: a normal message, not an error page.
        throw_if($submission->status !== 'pending', ValidationException::withMessages(['photo' => "This photo was already {$submission->status}."]));
        $onBehalfOf = AssetAccess::decidingOnBehalfOf($user, $submission);
        $error = $this->applyDecision($submission, $data['decision'], $data['reason'] ?? null, $user->id, $onBehalfOf);
        if ($error) {
            return back()->withErrors(['photo' => $error]);
        }
        $this->closeHandoffs($submission, $data['decision']);

        return back()->with('success', $data['decision'] === 'approved'
            ? (config('services.onedrive.enabled') ? 'Photo approved and uploaded to OneDrive.' : 'Photo approved and saved locally.')
            : 'Photo rejected.');
    }

    public function bulkDecide(Request $request)
    {
        $user = $request->user();
        abort_unless(AssetAccess::canReviewSomething($user), 403);

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'exists:asset_photo_submissions,id'],
            'decision' => ['required', 'in:approved,rejected'],
            'reason' => ['required_if:decision,rejected', 'nullable', 'string', 'max:1000'],
        ]);

        $processed = 0;
        $failed = [];
        $unreachable = false;
        $submissions = AssetPhotoSubmission::whereIn('id', $data['ids'])->where('status', 'pending')->get();
        foreach ($submissions as $submission) {
            $label = $submission->asset?->asset_tag ?? $submission->asset_data['asset_tag'] ?? 'Submission '.$submission->id;
            if (!AssetAccess::canDecide($user, $submission)) {
                $failed[] = $label.': not handed to you';
                continue;
            }
            $error = $this->applyDecision($submission, $data['decision'], $data['reason'] ?? null, $user->id, AssetAccess::decidingOnBehalfOf($user, $submission));
            if ($error) {
                $failed[] = $label.': '.$error;
                if ($unreachable = $error === self::ONEDRIVE_UNREACHABLE) {
                    break; // The rest would each wait for the same timeout.
                }
            } else {
                $this->closeHandoffs($submission, $data['decision']);
                $processed++;
            }
        }

        // Photo submissions sends its ticked photos a few at a time, to show how far it is.
        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['processed' => $processed, 'failed' => $failed, 'unreachable' => $unreachable]);
        }

        if ($failed) {
            return back()->withErrors(['photo' => "{$processed} photo(s) processed. The remaining photo(s) stayed pending: ".implode(' | ', $failed)]);
        }

        return back()->with('success', "{$processed} photo(s) {$data['decision']} successfully.");
    }

    private function photoAccountabilityContext(AssetPhotoSubmission $submission): AccountabilityContext
    {
        $source = $submission->submission_type === 'new_asset' ? 'create' : 'edit';

        return AccountabilityContext::fromRequest(request(), $source)
            ->withRequester(User::find($submission->submitted_by));
    }

    private function applyDecision(AssetPhotoSubmission $submission, string $decision, ?string $reason, int $reviewerId, ?int $reviewedOnBehalfOfId = null): ?string
    {
        if ($decision === 'rejected') {
            // Rejected originals are not needed for history; retain metadata and reviewer feedback.
            if (filled($submission->temporary_path) && Storage::disk('local')->exists($submission->temporary_path)) {
                if (! Storage::disk('local')->delete($submission->temporary_path)) {
                    return 'The rejected photo could not be deleted from temporary storage. It remains pending; please retry.';
                }
            }

            $submission->update([
                'status' => 'rejected',
                'rejection_reason' => $reason,
                'reviewed_by' => $reviewerId,
                'reviewed_on_behalf_of_id' => $reviewedOnBehalfOfId,
                'reviewed_at' => now(),
                'temporary_path' => '',
            ]);
            $submission->loadMissing(['asset', 'submitter']);
            $assetTag = $submission->asset?->asset_tag ?? data_get($submission->asset_data, 'asset_tag');
            $submission->submitter?->notify(new AssetReviewFeedback(
                'Your asset photo submission was rejected.',
                ($assetTag ? $assetTag.': ' : '').$reason,
                route('admin.assets.entry')
            ));

            return null;
        }

        if (! config('services.onedrive.enabled')) {
            return 'OneDrive is not enabled. The photo and asset remain pending until the OneDrive setup is complete.';
        }

        $uploaded = null;
        $oldSubmission = null;
        $oldImagePath = null;
        try {
            $extension = pathinfo($submission->temporary_path, PATHINFO_EXTENSION) ?: 'jpg';
            $contents = Storage::disk('local')->get($submission->temporary_path);
            $imageInfo = @getimagesizefromstring($contents);
            $mimeType = $imageInfo['mime'] ?? 'image/jpeg';
            $oldSubmission = $submission->asset_id
                ? AssetPhotoSubmission::current()->where('asset_id', $submission->asset_id)->whereNotNull('onedrive_item_id')->first()
                : null;

            // Upload before the transaction: a slow upload must not keep the asset locked for everyone else.
            $uploaded = app(OneDriveAssetPhotoService::class)->upload($this->assetForUpload($submission), $contents, $mimeType, $extension, $submission->id);

            DB::transaction(function () use ($submission, $uploaded, $reviewerId, $reviewedOnBehalfOfId, &$oldImagePath) {
                $locked = AssetPhotoSubmission::whereKey($submission->id)->lockForUpdate()->first();
                if (! $locked || $locked->status !== 'pending') {
                    throw ValidationException::withMessages(['photo' => 'This photo submission has already been reviewed.']);
                }

                if ($locked->submission_type === 'new_asset') {
                    $this->refuseTakenTag($locked);
                    $asset = new Asset;
                    $assetData = $locked->asset_data ?? [];
                    $accountability = $assetData['_accountability'] ?? null;
                    $accountabilityType = $accountability['type'] ?? $assetData['accountability_type'] ?? 'individual';
                    $accountableIds = array_values(array_unique(array_map(
                        'intval',
                        $accountability['user_ids'] ?? array_filter([$assetData['user_id'] ?? null])
                    )));
                    if ($accountabilityType === 'individual') {
                        $accountableIds = array_slice($accountableIds, 0, 1);
                    }
                    $teamLeaderId = $accountabilityType === 'shared'
                        ? (isset($accountability['team_leader_id']) ? (int) $accountability['team_leader_id'] : null)
                        : ($accountableIds[0] ?? null);

                    // Holder columns are written by AssetAccountabilityService once the asset exists.
                    // The main item may have been archived while the photo waited; the asset is then added on its own.
                    $setMainId = $assetData['_set_main_id'] ?? null;
                    $setMain = $setMainId ? Asset::active()->find($setMainId) : null;
                    unset($assetData['_accountability'], $assetData['_set_main_id'], $assetData['user_id'], $assetData['accountability_type']);
                    if ($accountableIds || $setMainId) {
                        unset($assetData['assigned_personnel']);
                    }
                    $asset->fill($assetData);
                    $this->applyDerivedAssetFields($asset);
                    $asset->save();

                    if ($setMain) {
                        app(AssetAccountabilityService::class)->addToSet($setMain, [$asset->id], $this->photoAccountabilityContext($locked));
                    } elseif ($accountabilityType === 'shared') {
                        // The team as it is now; people may have moved while the photo waited.
                        app(AssetAccountabilityService::class)->assignTeam($asset, $teamLeaderId, $this->photoAccountabilityContext($locked), $accountability['excluded_user_ids'] ?? null);
                    } elseif ($accountableIds) {
                        app(AssetAccountabilityService::class)->assign(
                            $asset,
                            $accountabilityType,
                            $accountableIds,
                            $teamLeaderId,
                            $this->photoAccountabilityContext($locked)
                        );
                    }
                } else {
                    $asset = Asset::lockForUpdate()->find($locked->asset_id);
                    if (! $asset) {
                        throw ValidationException::withMessages(['photo' => self::ASSET_GONE]);
                    }
                    $oldImagePath = $asset->image_path;
                    if ($locked->submission_type === 'asset_update') {
                        $assetData = $locked->asset_data ?? [];
                        // Submissions made before 2026-12-19 hold a copy of the whole asset (it has an id), not only what
                        // changed. If the asset was handed over since, that copy must not bring the old holder back.
                        if (isset($assetData['id']) && AssetAssignment::where('asset_id', $asset->id)
                            ->where(fn ($query) => $query->where('assigned_at', '>=', $locked->created_at)->orWhere('released_at', '>=', $locked->created_at))
                            ->exists()) {
                            unset($assetData['user_id'], $assetData['assigned_personnel'], $assetData['asset_status'],
                                $assetData['branch'], $assetData['department'], $assetData['area']);
                        }
                        // Set when the Accountability Type was changed on the edit form.
                        $accountability = $assetData['_accountability'] ?? null;
                        // Set when its set was changed there. A main item archived while the photo waited changes nothing.
                        $toSet = $assetData['_set'] ?? null;
                        $setMain = ($toSet['main_id'] ?? null) ? Asset::active()->find($toSet['main_id']) : null;
                        if ($toSet && ($setMain || ! $toSet['main_id'])) {
                            app(AssetAccountabilityService::class)->removeFromSet([$asset->id]);
                        }
                        unset($assetData['_set'], $assetData['_accountability'], $assetData['image_path'], $assetData['photo_path'], $assetData['id'], $assetData['created_at'], $assetData['updated_at']);
                        // Same rule as AssetController::update(): only a different user_id changes the holder,
                        // and that is refused on shared assets. Imported free-text names stay as they are.
                        $changesHolder = false;
                        $newHolderId = null;
                        if ($accountability) {
                            $newHolderId = $accountability['user_ids'][0] ?? null;
                            $changesHolder = true;
                        } elseif (array_key_exists('user_id', $assetData)) {
                            $newHolderId = $assetData['user_id'] ? (int) $assetData['user_id'] : null;
                            $changesHolder = $newHolderId !== ($asset->user_id ? (int) $asset->user_id : null);
                        }
                        if (! $accountability && $changesHolder && $asset->accountability_type === 'shared') {
                            throw ValidationException::withMessages(['photo' => 'This asset now has shared accountability. Change its holders in the Accountability editor, then reject this photo.']);
                        }
                        unset($assetData['user_id'], $assetData['accountability_type']);
                        if ($asset->user_id || $changesHolder) {
                            unset($assetData['assigned_personnel']);
                        }
                        $asset->fill($assetData);
                        $this->applyDerivedAssetFields($asset);
                        $movesTeam = $asset->accountability_type === 'shared' && $asset->user_id && $asset->isDirty(['branch', 'department']);
                        $asset->save();
                        if ($setMain) {
                            app(AssetAccountabilityService::class)->addToSet($setMain, [$asset->id], $this->photoAccountabilityContext($locked));
                        } elseif (($accountability['type'] ?? null) === 'shared') {
                            // The team as it is now; people may have moved while the photo waited.
                            app(AssetAccountabilityService::class)->assignTeam($asset, $accountability['team_leader_id'], $this->photoAccountabilityContext($locked), $accountability['excluded_user_ids']);
                        } elseif ($movesTeam && ! $changesHolder) {
                            app(AssetAccountabilityService::class)->assignTeam($asset, $asset->user_id, $this->photoAccountabilityContext($locked));
                        } elseif ($changesHolder) {
                            app(AssetAccountabilityService::class)->assign(
                                $asset,
                                'individual',
                                $newHolderId ? [$newHolderId] : [],
                                $newHolderId,
                                $this->photoAccountabilityContext($locked)
                            );
                        }
                    }
                }

                // The number makes browsers load the new picture instead of the one they remember.
                $photoEndpoint = route('assets.photo.show', ['asset' => $asset->id, 'v' => $locked->id], false);
                $asset->update(['image_path' => $photoEndpoint, 'photo_path' => $photoEndpoint]);
                $locked->update([
                    'asset_id' => $asset->id,
                    'status' => 'approved',
                    'reviewed_by' => $reviewerId,
                    'reviewed_on_behalf_of_id' => $reviewedOnBehalfOfId,
                    'reviewed_at' => now(),
                    'onedrive_item_id' => $uploaded['item_id'],
                    'onedrive_url' => $uploaded['url'],
                ]);
            });
        } catch (\Throwable $e) {
            // When two people approve at once, both uploads are the same file, and the one who saved first is using it.
            if (($uploaded['item_id'] ?? null) && ! AssetPhotoSubmission::where('onedrive_item_id', $uploaded['item_id'])->exists()) {
                try {
                    app(OneDriveAssetPhotoService::class)->delete($uploaded['item_id']);
                } catch (\Throwable $cleanupError) {
                    Log::error('OneDrive photo upload could not be rolled back after an approval failure.', ['submission_id' => $submission->id]);
                }
            }
            Log::warning('Asset photo approval failed.', ['submission_id' => $submission->id, 'exception' => $e->getMessage()]);

            if ($e instanceof ValidationException) {
                return $e->getMessage();
            }

            if ($uploaded) {
                return 'The photo could not be saved and remains pending. Please try again.';
            }

            return OneDriveAssetPhotoService::isTemporaryFailure($e)
                ? self::ONEDRIVE_UNREACHABLE
                : 'The photo was not uploaded to OneDrive and remains pending.';
        }

        if ($oldSubmission && $oldSubmission->onedrive_item_id !== ($uploaded['item_id'] ?? null)) {
            app(OneDriveAssetPhotoService::class)->moveToOldImages($oldSubmission->asset, $oldSubmission);
        }
        if ($oldImagePath && str_starts_with($oldImagePath, '/storage/')) {
            Storage::disk('public')->delete(substr($oldImagePath, strlen('/storage/')));
        }
        if (filled($submission->temporary_path)) {
            if (Storage::disk('local')->delete($submission->temporary_path)) {
                $submission->update(['temporary_path' => '']);
            } else {
                Log::warning('Approved asset photo temporary copy could not be deleted.', ['submission_id' => $submission->id]);
            }
        }
        if ((int) $submission->submitted_by !== $reviewerId) {
            $asset = Asset::find($submission->fresh()->asset_id);
            $submission->submitter?->notify(new AssetReviewFeedback(
                'Your asset photo submission was approved.',
                $asset ? "{$asset->asset_tag} — {$asset->name}" : '',
                route('admin.assets.entry')
            ));
        }

        return null;
    }

    private const ASSET_GONE = 'This asset is no longer in the asset list (it may have been archived). Reject this photo.';

    /** The asset as approving will leave it, not saved: its tag and branch decide the file name and folder. */
    private function assetForUpload(AssetPhotoSubmission $submission): Asset
    {
        if ($submission->submission_type === 'new_asset') {
            $this->refuseTakenTag($submission);
        }
        $asset = $submission->submission_type === 'new_asset' ? new Asset : Asset::find($submission->asset_id);
        if (! $asset) {
            throw ValidationException::withMessages(['photo' => self::ASSET_GONE]);
        }

        return $asset->fill(array_intersect_key($submission->asset_data ?? [], ['asset_tag' => 1, 'branch' => 1]));
    }

    private function refuseTakenTag(AssetPhotoSubmission $submission): void
    {
        $tag = (string) ($submission->asset_data['asset_tag'] ?? '');
        if (Asset::where('asset_tag', $tag)->exists()) {
            throw ValidationException::withMessages(['photo' => "Asset tag {$tag} now belongs to another asset. Reject this photo, and add the asset again to get a new tag."]);
        }
    }

    private function attachDraftAssetData($submissions): void
    {
        $submissions->each(function (AssetPhotoSubmission $submission) {
            if (! $submission->asset && $submission->asset_data) {
                $submission->setRelation('asset', new Asset($submission->asset_data));
            }
        });
    }

    private function applyDerivedAssetFields(Asset $asset): void
    {
        if (! empty($asset->purchase_date) && ! empty($asset->warranty_expiration)) {
            $asset->deviation = round((strtotime($asset->warranty_expiration) - strtotime($asset->purchase_date)) / 86400).' Days';
        }
        $asset->total_value = ($asset->unit_value * ($asset->qty ?: 1));
    }

    private function storePendingPhoto($file, string $contents): string
    {
        $image = @getimagesizefromstring($contents);
        $extensions = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
        $extension = $extensions[$image[2] ?? null] ?? strtolower($file->extension() ?: 'jpg');
        $path = 'asset-photos/pending/'.Str::uuid().'.'.$extension;
        if (! Storage::disk('local')->put($path, $contents)) {
            throw new \RuntimeException('The temporary asset photo could not be stored.');
        }

        return $path;
    }

    private function compressedJpeg($file): string
    {
        return ImageOptimizer::compressToJpeg($file);
    }

    /** A decided photo's handoffs are done; log the decision. */
    private function closeHandoffs(AssetPhotoSubmission $submission, string $decision): void
    {
        AssetApprovalHandoff::query()
            ->where('asset_photo_submission_id', $submission->id)
            ->where('status', AssetApprovalHandoff::ACTIVE)
            ->update(['status' => AssetApprovalHandoff::COMPLETED]);

        $tag = $submission->asset?->asset_tag ?? data_get($submission->asset_data, 'asset_tag') ?? 'new asset';
        AssetAudit::log(
            $decision === 'approved' ? 'Approve' : 'Reject',
            ucfirst($decision)." asset photo submission #{$submission->id} ({$tag}) from user #{$submission->submitted_by}.",
            $decision === 'approved' ? 'success' : 'warning'
        );
    }

    public function preview(Request $request, AssetPhotoSubmission $submission)
    {
        $user = $request->user();
        abort_unless(
            AssetAccess::canDecide($user, $submission)
                || AssetAccess::seesEverything($user)
                || (int) $submission->submitted_by === (int) $user->id,
            403
        );
        abort_unless($submission->status === 'pending' && filled($submission->temporary_path), 404);
        abort_unless(Storage::disk('local')->exists($submission->temporary_path), 404);

        return AssetPhotoFiles::fromServer($request, $submission->temporary_path, ['Cache-Control' => 'private, max-age=300']);
    }

    public function showApproved(Request $request, Asset $asset)
    {
        $user = $request->user();
        $isAccountable = (int) $asset->user_id === (int) $user->id
            || $asset->accountableUsers()->where('users.id', $user->id)->exists();
        abort_unless($isAccountable || AssetAccess::canSeeAsset($user, $asset), 403);
        $submission = $asset->photoSubmissions()->current()->first();
        abort_unless($submission, 404);

        // The address holds the number of the photo, so a new photo has a new address and this one can stay on the device.
        $days = (int) $request->query('v') === (int) $submission->id ? 7 : 0;

        return $this->approvedImageResponse($request, $submission, 'private, max-age='.($days * 86400 ?: 300));
    }

    public function showPublicAssetByQrCode(Request $request, string $code)
    {
        // "Sign in to upload a photo": the login brings them back to this asset.
        if ($request->has('upload') && ! $request->user()) {
            return redirect()->guest(route('login'));
        }

        $asset = Asset::query()
            ->where('qr_code', \App\Support\AssetQrCode::normalize($code))
            ->firstOrFail();

        return $this->showPublicAsset($asset);
    }

    /** Only the picture, for the photo links in the Excel masterlist. */
    public function showPublicPhotoByQrCode(string $code)
    {
        return $this->showPublicImageFile(Asset::query()->where('qr_code', \App\Support\AssetQrCode::normalize($code))->firstOrFail());
    }

    public function showPublicAsset(Asset $asset)
    {
        $hasPhoto = filled($asset->image_path);
        $photo = parse_url(\App\Support\AssetQrCode::url($asset, 'assets.qr.photo'), PHP_URL_PATH);

        return Inertia::render('PublicAssetImage', [
            'asset' => [
                'name' => $asset->name,
                'assetTag' => $asset->asset_tag,
                'branch' => $asset->branch,
                'location' => $asset->area,
                'assignedPersonnel' => $asset->assigned_personnel,
                // By sticker code, so the page never tells an outsider the asset's number. The full photo is only asked for when someone opens it.
                'imageUrl' => $hasPhoto ? $photo.'?size=medium' : null,
                'fullImageUrl' => $hasPhoto ? $photo : null,
            ],
            'upload' => $this->qrUpload($asset),
        ]);
    }

    /** What this visitor can do about the photo on the QR page. Someone without a login only learns where to sign in. */
    private function qrUpload(Asset $asset): array
    {
        $user = request()->user();
        $on = AssetDropdownOption::qrUploadOn();
        if (! $user) {
            return ['signInUrl' => $on ? route('assets.qr', ['code' => $asset->qr_code, 'upload' => 1], false) : null];
        }

        return [
            'assetId' => $on && AssetAccess::allows($user, AssetAccess::SUBMIT_PHOTOS) && AssetAccess::canSeeAsset($user, $asset) ? $asset->id : null,
            'waiting' => $asset->photoSubmissions()->where('status', 'pending')->exists(),
            'on' => $on,
        ];
    }

    public function showPublicImage(Asset $asset)
    {
        return redirect()->to(URL::signedRoute('assets.public-view', ['asset' => $asset->id]));
    }

    /** Kept only by the visitor's own browser: the answer also carries their session cookie, which a shared cache could hand to others. */
    public function showPublicImageFile(Asset $asset)
    {
        $submission = $asset->photoSubmissions()->current()->first();

        if ($submission) {
            $response = $this->approvedImageResponse(request(), $submission, 'private, max-age=300', true);

            // Anyone with the sticker can open this, so not with the place and time a phone wrote into the photo.
            return $response->isNotModified(request()) ? $response : $response->setContent(ImageOptimizer::withoutPhotoDetails((string) $response->getContent()));
        }

        $path = (string) $asset->image_path;
        abort_if($path === '' || preg_match('/^https?:\/\//i', $path), 404);
        if (str_starts_with($path, '/storage/')) {
            $path = substr($path, strlen('/storage/'));
        } else {
            abort_if(str_starts_with($path, '/'), 404);
        }
        abort_if($path === '' || str_contains($path, '..'), 404);
        abort_unless(Storage::disk('public')->exists($path), 404);

        $contents = Storage::disk('public')->get($path);
        $image = @getimagesizefromstring($contents);
        $contentType = $image['mime'] ?? '';
        abort_unless(in_array($contentType, ['image/jpeg', 'image/png', 'image/webp'], true), 404);

        return response(ImageOptimizer::withoutPhotoDetails($contents), 200, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'private, max-age=300',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function approvedImageResponse(Request $request, AssetPhotoSubmission $submission, string $cacheControl, bool $public = false)
    {
        $headers = ['Cache-Control' => $cacheControl] + ($public ? ['X-Robots-Tag' => 'noindex, nofollow'] : []);

        return filled($submission->onedrive_item_id)
            ? AssetPhotoFiles::fromOneDrive($request, $submission->onedrive_item_id, 'OneDrive returned an unsupported asset image.', $headers)
            // Not in OneDrive yet.
            : AssetPhotoFiles::fromServer($request, (string) $submission->temporary_path, $headers);
    }
}
