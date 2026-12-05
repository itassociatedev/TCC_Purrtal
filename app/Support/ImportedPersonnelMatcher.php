<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ImportedPersonnelMatcher
{
    public static function match(string $importedName, Collection $users): ?User
    {
        $normalizedName = self::normalize($importedName);
        if ($normalizedName === '') {
            return null;
        }

        $exactMatches = $users->filter(
            fn (User $user): bool => self::normalize((string) $user->name) === $normalizedName
        );
        if ($exactMatches->count() === 1) {
            return $exactMatches->first();
        }
        if ($exactMatches->isNotEmpty()) {
            return null;
        }

        $nameParts = explode(' ', $normalizedName);
        if (\count($nameParts) < 2) {
            return null;
        }

        $firstName = $nameParts[0];
        $lastName = $nameParts[\count($nameParts) - 1];
        $matches = $users->filter(function (User $user) use ($firstName, $lastName): bool {
            $userNameParts = explode(' ', self::normalize((string) $user->name));

            return \count($userNameParts) >= 2
                && $userNameParts[0] === $firstName
                && $userNameParts[\count($userNameParts) - 1] === $lastName;
        });

        return $matches->count() === 1 ? $matches->first() : null;
    }

    private static function normalize(string $name): string
    {
        $name = Str::lower(trim($name));
        $name = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name) ?? '';

        return trim(preg_replace('/\s+/', ' ', $name) ?? '');
    }
}
