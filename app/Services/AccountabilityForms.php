<?php

namespace App\Services;

use App\Models\AccountabilityForm;
use App\Models\AccountabilityFormItem;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\SystemLog;
use App\Models\User;
use App\Notifications\AssetAssignedNotification;
use App\Notifications\AssetReviewFeedback;
use App\Support\AssetAccess;
use App\Support\MyAccountability;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Signed accountability forms. A signature belongs to one period of one person holding one asset (an asset_assignments
 * row), so an asset given later starts as not signed and never cancels what was signed before.
 */
class AccountabilityForms
{
    public const SIGNED = 'signed';
    public const WAITING = 'waiting';
    /** The holder accepted it on the site, so IT can print the form to sign. */
    public const NOT_SIGNED = 'not_signed';
    /** The holder has not accepted on the site that they are accountable for it. */
    public const TO_ACCEPT = 'to_accept';
    /** A shared asset its team leader signs for; nothing is asked of the other members. */
    public const LEADER_SIGNS = 'leader_signs';

    /** SQL that is true for an open row (alias r) whose holder has to sign. */
    public static function mustSignSql(): string
    {
        if (config('asset-accountability.signed_forms.shared_signer') === 'everyone') {
            return '1 = 1';
        }

        return "(r.accountability_type <> 'shared' or r.is_team_leader = 1 or not exists (select 1 from asset_assignments leader"
            .' where leader.asset_id = r.asset_id and leader.released_at is null and leader.is_team_leader = 1))';
    }

    private static function waitingSql(): string
    {
        return "exists (select 1 from accountability_form_items item join accountability_forms form on form.id = item.form_id"
            ." where item.assignment_id = r.id and form.status = '".AccountabilityForm::WAITING."')";
    }

    /** SQL that gives the signing state of an open row (alias r). */
    public static function stateSql(): string
    {
        // A member's own form lists shared assets too, but while the leader signs for them it changes nothing here.
        return 'case when '.self::mustSignSql()." then case when r.signed_form_id is not null then '".self::SIGNED."' when ".self::waitingSql()
            ." then '".self::WAITING."' when r.acknowledged_at is null then '".self::TO_ACCEPT."' else '".self::NOT_SIGNED."' end else '".self::LEADER_SIGNS."' end";
    }

    /** @return Collection<int, string> assignment id => state, for everything this person holds now */
    public static function states(int $userId): Collection
    {
        return DB::table('asset_assignments as r')->where('r.user_id', $userId)->whereNull('r.released_at')
            ->selectRaw('r.id, '.self::stateSql().' as state')->pluck('state', 'id');
    }

    /** After a new form is approved, assets signed earlier keep their old form. */
    public const KEEP = 'keep';
    /** After a new form is approved, every asset on it belongs to it, and the older form becomes history. */
    public const MOVE = 'move';

    /** Which of the two ways the site shows. It changes only what is shown, never what is saved, so it can be switched back. */
    public static function way(): string
    {
        return Cache::get('signed-forms-way') === self::MOVE ? self::MOVE : self::KEEP;
    }

    public static function useWay(string $way): void
    {
        Cache::forever('signed-forms-way', $way);
    }

    /** @return Collection<int, int> assignment id => id of the approved form it is under now */
    public static function currentForms(iterable $assignmentIds): Collection
    {
        $ids = collect($assignmentIds)->all();

        return self::way() === self::KEEP
            ? AssetAssignment::whereIn('id', $ids)->whereNotNull('signed_form_id')->pluck('signed_form_id', 'id')
            : DB::table('accountability_form_items as item')->join('accountability_forms as form', 'form.id', '=', 'item.form_id')
                ->whereIn('item.assignment_id', $ids)->where('form.status', AccountabilityForm::APPROVED)
                ->groupBy('item.assignment_id')->selectRaw('item.assignment_id, max(item.form_id) as form_id')->pluck('form_id', 'assignment_id');
    }

    /** SQL that is true for an approved form that newer approved ones replaced: none of its assets is under it any more. */
    public static function historySql(): string
    {
        if (self::way() === self::KEEP) {
            return '1 = 0';
        }
        $approved = "status = '".AccountabilityForm::APPROVED."'";

        return "(accountability_forms.{$approved} and exists (select 1 from accountability_forms newer where newer.user_id = accountability_forms.user_id"
            ." and newer.{$approved} and newer.id > accountability_forms.id) and not exists (select 1 from accountability_form_items item"
            .' join asset_assignments held on held.id = item.assignment_id and held.released_at is null where item.form_id = accountability_forms.id'
            .' and not exists (select 1 from accountability_form_items later join accountability_forms form on form.id = later.form_id'
            ." where later.assignment_id = item.assignment_id and form.{$approved} and form.id > accountability_forms.id)))";
    }

    /** The form each of these assignments is signed on or waits with: its number and where its scan opens. */
    public static function formsOf(iterable $assignmentIds): Collection
    {
        $ids = collect($assignmentIds)->all();
        $signed = self::currentForms($ids);
        $waiting = AccountabilityFormItem::whereIn('assignment_id', $ids)
            ->whereHas('form', fn ($form) => $form->where('status', AccountabilityForm::WAITING))->pluck('form_id', 'assignment_id');
        $formIds = $waiting->union([])->replace($signed->all());
        $forms = AccountabilityForm::whereIn('id', $formIds->unique())->get()->keyBy('id');

        return $formIds->map(fn ($id) => $forms->get($id))->filter()->map(fn (AccountabilityForm $form) => [
            'id' => $form->id,
            'number' => $form->number(),
            'signed_at' => $form->status === AccountabilityForm::APPROVED ? $form->decided_at?->toIso8601String() : null,
            'scans' => self::scanUrls($form),
        ]);
    }

    /** @return list<array{url: string, name: string, image: bool}> */
    public static function scanUrls(AccountabilityForm $form): array
    {
        return collect($form->scans ?? [])->map(fn (array $scan, int $index) => [
            // The name of the stored file changes with every upload, so a browser never shows an older scan.
            'url' => route('accountability-forms.scan', ['form' => $form->id, 'index' => $index, 'v' => substr(md5($scan['path']), 0, 8)], false),
            'name' => $scan['name'],
            'image' => $scan['mime'] !== 'application/pdf',
        ])->all();
    }

    /** How many assets this person still has to accept on the site before their form can be printed. Nobody can ask it of a disabled account. */
    public static function toAccept(User $user): int
    {
        return $user->status === 'Disabled' ? 0 : self::states($user->id)->filter(fn ($state) => $state === self::TO_ACCEPT)->count();
    }

    /**
     * The person agrees on the site that they are accountable for these assets, and IT is told that the form can be printed.
     * Only the assets they were shown count, so one given to them meanwhile still waits for its own answer.
     *
     * @param  list<int>  $assignmentIds
     */
    public function accept(User $user, array $assignmentIds): int
    {
        $accepted = DB::transaction(function () use ($user, $assignmentIds) {
            User::whereKey($user->id)->lockForUpdate()->first(['id']);
            $ids = self::states($user->id)->filter(fn ($state) => $state === self::TO_ACCEPT)->keys()->intersect($assignmentIds);
            AssetAssignment::whereIn('id', $ids)->update([
                'acknowledged_at' => now(), 'acknowledgment_method' => 'in_app', 'acknowledged_by' => $user->id,
                'acknowledged_ip' => request()?->ip(), 'acknowledged_user_agent' => Str::limit((string) request()?->userAgent(), 250, ''),
            ]);

            return $ids->count();
        });
        if (!$accepted) {
            return 0;
        }

        if (self::toAccept($user) === 0) {
            AssetAssignedNotification::unanswered($user)->update(['read_at' => now()]);
        }
        $assets = $accepted === 1 ? '1 asset' : "{$accepted} assets";
        rescue(fn () => SystemLog::create([
            'user_id' => $user->id, 'action' => 'Accept Accountability', 'module' => AssetAccountabilityService::LOG_MODULE,
            'description' => "{$user->name} accepted accountability for {$assets} on the site.", 'ip_address' => request()?->ip(), 'user_agent' => request()?->userAgent(),
        ]), null, false);
        rescue(fn () => Notification::send(
            User::notDisabled()->with('position')->whereKeyNot($user->id)->whereHas('position', fn ($position) => $position->where('name', 'like', 'IT %'))->get()
                ->filter(fn (User $it) => AssetAccess::canUploadSignedForms($it)),
            new AssetReviewFeedback("{$user->name} accepted {$assets}", 'Print the accountability form and have it signed.', route('admin.assets.forms.index', ['search' => $user->name], false), 'Open their form')
        ));

        return $accepted;
    }

    /** Asks this person, in one notification for everything that waits, to accept on the site. The newest one replaces an unread one. */
    public static function askToAccept(User $user): bool
    {
        $waiting = self::toAccept($user);
        if (!$waiting) {
            return false;
        }
        AssetAssignedNotification::unanswered($user)->delete();
        $user->notify(new AssetAssignedNotification(null, $waiting));

        return true;
    }

    /**
     * The form to print for this person. It always lists everything they hold now, also what is signed already.
     * Printing the same list again gives the same form number, so a lost paper or a second click makes no extra form.
     */
    public function print(User $user, User $actor): ?AccountabilityForm
    {
        return DB::transaction(function () use ($user, $actor) {
            User::whereKey($user->id)->lockForUpdate()->first(['id']);
            $assets = MyAccountability::for($user)->assets;
            if ($assets->isEmpty()) {
                return null;
            }

            $text = fn ($value, int $length = 255) => ($value = trim((string) $value)) === '' ? null : mb_substr($value, 0, $length);
            $items = $assets->map(fn (Asset $asset) => [
                'assignment_id' => (int) $asset->my_accountability['assignment_id'],
                'asset_tag' => (string) $asset->asset_tag,
                'name' => (string) $text($asset->name),
                'serial_no' => $text($asset->serial_no) ?? $text($asset->model_no),
                'condition' => $text($asset->condition),
                'remarks' => $text($asset->remarks, 5000),
                'accountability_type' => $asset->my_accountability['type'] === 'shared' ? 'shared' : 'individual',
            ])->sortBy('assignment_id')->values()->all();
            $person = [
                'user_name' => $user->name,
                'department' => $user->department?->name,
                'branch' => $user->branch?->name ?? $user->branches->first()?->name,
            ];

            // With nothing left to sign, the uploaded or approved form is the paper to print again.
            $toSign = self::states($user->id)->intersect([self::NOT_SIGNED, self::TO_ACCEPT])->isNotEmpty();
            $latest = AccountabilityForm::where('user_id', $user->id)
                ->when($toSign, fn ($query) => $query->whereIn('status', [AccountabilityForm::PRINTED, AccountabilityForm::RETURNED]))->latest('id')->limit(5)->get()
                ->first(fn (AccountabilityForm $form) => $form->only(array_keys($person)) === $person
                    && $form->items->map->only(array_keys($items[0]))->sortBy('assignment_id')->values()->all() === $items);
            if ($latest) {
                return $latest;
            }

            $form = AccountabilityForm::create([...$person, 'user_id' => $user->id, 'printed_by' => $actor->id, 'printed_at' => now(), 'status' => AccountabilityForm::PRINTED]);
            foreach (array_chunk($items, 200) as $part) {
                AccountabilityFormItem::insert(array_map(fn ($item) => ['form_id' => $form->id, ...$item], $part));
            }

            return $form;
        });
    }

    /** The paper, always drawn from what the form says, not from what the person holds today. */
    public function pdf(AccountabilityForm $form): string
    {
        $items = $form->items()->orderBy('asset_tag')->get();
        $shared = $items->where('accountability_type', 'shared')->values();

        return app(AccountabilityPdfService::class)->render((object) [
            'name' => $form->user_name,
            'department' => $form->department,
            'branch' => (object) ['name' => (string) $form->branch],
        ], $items->where('accountability_type', '!=', 'shared')->values(), $shared, null, $form->number());
    }

    /**
     * IT's scan of the signed paper. It waits for the supervisor, unless the person uploading it may approve it themselves.
     *
     * @param  list<UploadedFile>  $files
     */
    public function upload(AccountabilityForm $form, array $files, User $actor): AccountabilityForm
    {
        $stored = [];
        try {
            foreach ($files as $file) {
                $isPdf = $file->getMimeType() === 'application/pdf';
                $bytes = $isPdf ? $file->get() : ImageOptimizer::compressToJpeg($file);
                $mime = $isPdf ? 'application/pdf' : (getimagesizefromstring($bytes)['mime'] ?? 'image/jpeg');
                $path = "accountability-forms/{$form->id}/".Str::uuid().'.'.($isPdf ? 'pdf' : Str::after($mime, '/'));
                if (!Storage::disk('local')->put($path, $bytes)) {
                    throw ValidationException::withMessages(['files' => 'The scan could not be saved. Try again in a moment.']);
                }
                $stored[] = ['path' => $path, 'name' => mb_substr($file->getClientOriginalName(), 0, 150), 'mime' => $mime];
            }

            [$form, $old] = DB::transaction(function () use ($form, $stored, $actor) {
                $form = AccountabilityForm::whereKey($form->id)->lockForUpdate()->firstOrFail();
                if (!in_array($form->status, [AccountabilityForm::PRINTED, AccountabilityForm::RETURNED], true)) {
                    throw ValidationException::withMessages(['files' => $form->status === AccountabilityForm::WAITING
                        ? "{$form->number()} already has a scan that waits for approval."
                        : "{$form->number()} is already approved."]);
                }
                $old = $form->scans ?? [];
                $form->update([
                    'scans' => $stored, 'uploaded_by' => $actor->id, 'uploaded_at' => now(), 'status' => AccountabilityForm::WAITING,
                    'decided_by' => null, 'decided_for' => null, 'decided_at' => null, 'return_reason' => null,
                ]);
                if (self::uploadsWithoutApproval($actor)) {
                    $this->sign($form, $actor);
                }

                return [$form, $old];
            });
        } catch (\Throwable $error) {
            Storage::disk('local')->delete(array_column($stored, 'path'));
            throw $error;
        }

        Storage::disk('local')->delete(array_column($old, 'path'));
        $this->log($actor, 'Signed Form Upload', $form, $form->status === AccountabilityForm::APPROVED ? ' Saved without a separate approval.' : '');
        if ($form->status === AccountabilityForm::WAITING) {
            AssetChangeApprovalService::notifyApprovers($actor, 'uploaded a signed accountability form.', "{$form->number()}, {$form->user_name}.", 'changes',
                route('admin.assets.forms.index', ['tab' => 'waiting'], false));
        } else {
            $this->tellSigned($form, $actor);
        }

        return $form;
    }

    public static function uploadsWithoutApproval(User $user): bool
    {
        return !config('asset-accountability.signed_forms.supervisor_upload_needs_approval') && AssetAccess::savesOwnPhotos($user);
    }

    /** @param  string  $seen  when the scan the supervisor looked at was uploaded */
    public function approve(AccountabilityForm $form, User $actor, string $seen): void
    {
        $form = DB::transaction(function () use ($form, $actor, $seen) {
            $form = $this->stillAsSeen($form, $seen, [AccountabilityForm::WAITING]);
            $this->sign($form, $actor);

            return $form;
        });
        $this->log($actor, 'Signed Form Approval', $form);
        $this->tellSigned($form, $actor);
    }

    /**
     * Sends the form back to IT. On an approved form this undoes the approval: its assets are not signed again, unless
     * another approved form lists them too. Assets signed on an earlier form stay signed.
     */
    public function returnToIt(AccountabilityForm $form, User $actor, string $reason, string $seen): void
    {
        $form = DB::transaction(function () use ($form, $actor, $reason, $seen) {
            $form = $this->stillAsSeen($form, $seen, [AccountabilityForm::WAITING, AccountabilityForm::APPROVED]);
            $form->update(['status' => AccountabilityForm::RETURNED, 'return_reason' => $reason, ...$this->decision($actor)]);
            $signedHere = AssetAssignment::where('signed_form_id', $form->id)->pluck('id');
            $elsewhere = AccountabilityFormItem::whereIn('assignment_id', $signedHere)
                ->whereHas('form', fn ($other) => $other->where('status', AccountabilityForm::APPROVED))
                ->orderBy('form_id')->pluck('form_id', 'assignment_id');
            AssetAssignment::whereIn('id', $signedHere)->update(['signed_form_id' => null]);
            foreach ($elsewhere->keys()->groupBy(fn ($id) => $elsewhere[$id]) as $formId => $ids) {
                AssetAssignment::whereIn('id', $ids)->update(['signed_form_id' => $formId]);
            }

            return $form;
        });
        $this->log($actor, 'Signed Form Returned', $form, " Reason: {$reason}");
        if ($form->uploaded_by !== $actor->id) {
            rescue(fn () => $form->uploadedBy?->notify(new AssetReviewFeedback(
                "Signed form returned: {$form->number()}", "{$form->user_name}. {$reason}",
                route('admin.assets.forms.index', ['tab' => 'forms', 'search' => $form->number()], false)
            )));
        }
    }

    private function stillAsSeen(AccountabilityForm $form, string $seen, array $statuses): AccountabilityForm
    {
        $form = AccountabilityForm::whereKey($form->id)->lockForUpdate()->firstOrFail();
        if (!in_array($form->status, $statuses, true) || $form->uploaded_at?->toIso8601String() !== $seen) {
            throw ValidationException::withMessages(['form' => "{$form->number()} was just changed by someone else, so nothing was saved. Close it and open it again."]);
        }

        return $form;
    }

    /** Every asset on the paper is signed, also one that left the person after they signed. An earlier signature stays. */
    private function sign(AccountabilityForm $form, User $actor): void
    {
        $form->update(['status' => AccountabilityForm::APPROVED, 'return_reason' => null, ...$this->decision($actor)]);
        AssetAssignment::whereIn('id', $form->items()->reorder()->select('assignment_id'))->whereNull('signed_form_id')
            ->update(['signed_form_id' => $form->id]);
    }

    private function decision(User $actor): array
    {
        return [
            'decided_by' => $actor->id,
            'decided_for' => AssetAccess::canApprove($actor) ? null : AssetAccess::activeAssetDelegation($actor)?->supervisor_id,
            'decided_at' => now(),
        ];
    }

    private function tellSigned(AccountabilityForm $form, User $actor): void
    {
        rescue(function () use ($form, $actor) {
            $form->user?->notify(new AssetReviewFeedback(
                'Your signed accountability form is approved', "{$form->number()}, {$form->items()->count()} asset(s). See it under My Assets.", route('staff.assets.index', [], false)
            ));
            if ($form->uploaded_by !== $actor->id && $form->uploaded_by !== $form->user_id) {
                $form->uploadedBy?->notify(new AssetReviewFeedback(
                    "Signed form approved: {$form->number()}", "{$form->user_name}.", route('admin.assets.forms.index', ['tab' => 'forms', 'search' => $form->number()], false)
                ));
            }
        });
    }

    private function log(User $actor, string $action, AccountabilityForm $form, string $more = ''): void
    {
        rescue(fn () => SystemLog::create([
            'user_id' => $actor->id,
            'action' => $action,
            'module' => AssetAccountabilityService::LOG_MODULE,
            'description' => "{$form->number()} of {$form->user_name}, {$form->items()->count()} asset(s).{$more}",
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]), null, false);
    }
}
