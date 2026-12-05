<?php

use App\Models\User;
use App\Support\ImportedPersonnelMatcher;
use Tests\TestCase;

uses(TestCase::class);

it('matches a unique employee when the workbook omits a middle name', function () {
    $employee = new User();
    $employee->setAttribute('id', 42);
    $employee->setAttribute('name', 'Maria Clara Santos');

    $match = ImportedPersonnelMatcher::match('Maria Santos', collect([$employee]));

    expect($match?->id)->toBe(42);
});

it('uses an exact full-name match when another employee shares the same first and last names', function () {
    $exact = new User();
    $exact->setAttribute('id', 12);
    $exact->setAttribute('name', 'Maria Santos');

    $other = new User();
    $other->setAttribute('id', 34);
    $other->setAttribute('name', 'Maria Clara Santos');

    $match = ImportedPersonnelMatcher::match('Maria Santos', collect([$exact, $other]));

    expect($match?->id)->toBe(12);
});

it('does not guess when an incomplete name matches multiple employees', function () {
    $first = new User();
    $first->setAttribute('id', 12);
    $first->setAttribute('name', 'Maria Clara Santos');

    $second = new User();
    $second->setAttribute('id', 34);
    $second->setAttribute('name', 'Maria Elena Santos');

    $match = ImportedPersonnelMatcher::match('Maria Santos', collect([$first, $second]));

    expect($match)->toBeNull();
});
