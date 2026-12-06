<?php

namespace App\Support;

class AssetAccess
{
    private const FULL_MANAGER_NAMES = [
        'ralph ranie saura',
        'ralph rainie saura',
        'reuben mikko s. capuno',
        'patrick mimay',
        'robert liton',
        'donald rey saberon',
    ];

    public static function isFullManager($user): bool
    {
        $name = self::value($user?->name);
        $role = self::value($user?->role?->name);

        return in_array($name, self::FULL_MANAGER_NAMES, true)
            || in_array($role, ['admin', 'super admin', 'executive vice president', 'evp', 'director of corporate services and operations'], true);
    }

    public static function isExecutiveVicePresident($user): bool
    {
        return in_array(self::value($user?->role?->name), ['executive vice president', 'evp'], true)
            || in_array(self::value($user?->name), ['ralph ranie saura', 'ralph rainie saura'], true);
    }

    public static function canManageAssetDelegations($user): bool
    {
        return self::isItSupervisor($user);
    }

    public static function isIt($user): bool
    {
        $department = self::value($user?->department?->name);
        $role = self::value($user?->role?->name);
        $position = self::value($user?->position?->name);

        return $department === 'it'
            || str_contains($department, 'information technology')
            || str_contains($role, 'information technology')
            || preg_match('/(^|\s)it(\s|$)/i', $role . ' ' . $position) === 1;
    }

    public static function isItIntern($user): bool
    {
        return self::isIt($user)
            && (str_contains(self::value($user?->role?->name), 'intern')
                || str_contains(self::value($user?->position?->name), 'intern'));
    }

    public static function isItAssociate($user): bool
    {
        return self::isIt($user)
            && preg_match('/\b(associate|member)\b/i', self::value($user?->role?->name).' '.self::value($user?->position?->name)) === 1;
    }

    public static function isItSupervisor($user): bool
    {
        return self::isExecutiveVicePresident($user)
            || (self::isIt($user)
                && preg_match('/\b(supervisor|team leader|tl)\b/i', self::value($user?->role?->name).' '.self::value($user?->position?->name)) === 1);
    }

    public static function requiresAssetApproval($user): bool
    {
        return self::isItIntern($user) || self::isItAssociate($user);
    }

    public static function activeAssetDelegation($user): ?\App\Models\AssetApprovalDelegation
    {
        if (!$user?->id) {
            return null;
        }

        return \App\Models\AssetApprovalDelegation::query()
            ->where('associate_id', $user->id)
            ->whereNull('revoked_at')
            ->where('starts_at', '<=', now())
            ->where('ends_at', '>', now())
            ->latest('starts_at')
            ->first();
    }

    public static function canManageAssets($user): bool
    {
        return self::isFullManager($user) || self::isItSupervisor($user);
    }

    /**
     * Who can archive assets directly, and approve archives queued by IT associates/interns.
     * IT Supervisors / Team Leaders and the EVP (isItSupervisor includes the EVP).
     * Interim rule (decided 2026-12-06): to be replaced once the ACL module covers assets.
     */
    public static function canArchiveAssets($user): bool
    {
        return self::isItSupervisor($user);
    }

    public static function canViewAssetApprovals($user): bool
    {
        return self::isFullManager($user) || self::isIt($user);
    }

    public static function canReviewAssetActions($user): bool
    {
        return self::canManageAssets($user) || self::activeAssetDelegation($user) !== null;
    }

    public static function canViewPhotoReview($user): bool
    {
        return self::isFullManager($user) || self::isIt($user);
    }

    public static function canEnter($user): bool
    {
        $department = self::value($user?->department?->name);
        $role = self::value($user?->role?->name);

        return self::isFullManager($user)
            || self::isIt($user)
            || self::containsAny($department . ' ' . $role, ['inventory', 'procurement', 'audit']);
    }

    public static function canReviewPhotos($user): bool
    {
        return self::canReviewAssetActions($user);
    }

    public static function canManageAssetSettings($user): bool
    {
        $department = self::value($user?->department?->name);

        return $department === 'it'
            || str_contains($department, 'information technology')
            || preg_match('/(^|\s)it(\s|$)/i', $department) === 1;
    }

    public static function canPrintAssetStickers($user): bool
    {
        $department = self::value($user?->department?->name);
        $role = self::value($user?->role?->name);
        $position = self::value($user?->position?->name);

        return self::canViewOverview($user)
            || self::isIt($user)
            || self::containsAny($department . ' ' . $role . ' ' . $position, ['inventory']);
    }

    public static function canViewOverview($user): bool
    {
        return self::isFullManager($user) || self::isIt($user);
    }

    public static function isEntryOnly($user): bool
    {
        return self::canEnter($user) && !self::isFullManager($user) && !(self::isIt($user) && !self::isItIntern($user));
    }

    private static function value($value): string
    {
        return strtolower(trim((string) $value));
    }

    private static function containsAny(string $value, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($value, $needle)) return true;
        }

        return false;
    }
}
