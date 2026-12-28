<?php

use App\Services\AccountabilityPdfService;
use Tests\TestCase;

uses(TestCase::class);

function accountabilityPdfUser(): object
{
    return (object) [
        'name' => 'Sample Employee',
        'department' => (object) ['name' => 'Operations'],
        'branches' => collect([(object) ['name' => 'Greenhills']]),
    ];
}

function accountabilityPdfAsset(int $number, string $remarks = ''): object
{
    return (object) [
        'name' => 'Asset '.$number,
        'asset_tag' => sprintf('GH-%05d', $number),
        'serial_no' => 'SERIAL-'.$number,
        'model_no' => null,
        'condition' => 'Good',
        'remarks' => $remarks,
    ];
}

it('leaves out both sections and says so when no assets are assigned', function () {
    $pdf = app(AccountabilityPdfService::class)->render(accountabilityPdfUser(), collect(), collect());

    expect($pdf)->toStartWith('%PDF-1.4')
        ->toContain('No assets listed.')
        ->toContain('Acknowledgment')
        ->toContain('Employee Signature:')
        ->toContain('IT Dept. Representative:')
        ->toContain('Date:')
        ->toContain('%%EOF')
        ->not->toContain('Individual Accountability')
        ->not->toContain('Shared Accountability')
        ->and(substr_count($pdf, ' re S'))->toBe(0);
});

it('leaves out the section that has no assets', function (string $filled, string $empty) {
    $assets = collect([accountabilityPdfAsset(1)]);
    $pdf = app(AccountabilityPdfService::class)->render(
        accountabilityPdfUser(),
        $filled === 'Individual' ? $assets : collect(),
        $filled === 'Shared' ? $assets : collect(),
    );

    expect($pdf)->toContain("$filled Accountability")
        ->toContain('GH-00001')
        ->toContain('Acknowledgment')
        ->toContain('Employee Signature:')
        ->not->toContain("$empty Accountability")
        ->not->toContain('No assets listed.')
        ->and(substr_count($pdf, '(Serial Number)'))->toBe(1);
})->with([['Individual', 'Shared'], ['Shared', 'Individual']]);

it('renders a row only for each listed asset', function () {
    $pdf = app(AccountabilityPdfService::class)->render(
        accountabilityPdfUser(),
        collect([accountabilityPdfAsset(1)]),
        collect(),
    );

    expect(substr_count($pdf, ' re S'))->toBe(10);
});

it('includes every asset and creates continuation pages for large lists', function () {
    $assets = collect(range(1, 45))->map(fn ($number) => accountabilityPdfAsset($number));
    $pdf = app(AccountabilityPdfService::class)->render(accountabilityPdfUser(), $assets, collect());

    expect($pdf)->toContain('GH-00001')
        ->toContain('GH-00045')
        ->toContain('Individual Accountability')
        ->not->toContain('Shared Accountability')
        ->and(substr_count($pdf, '/Type /Page '))->toBeGreaterThanOrEqual(2);
});

it('wraps long remarks and escapes PDF delimiters', function () {
    $remark = str_repeat('Long remark with (parentheses) and serial notes. ', 12).str_repeat('X', 5000).' LONG-END';
    $pdf = app(AccountabilityPdfService::class)->render(
        accountabilityPdfUser(),
        collect([accountabilityPdfAsset(1, $remark)]),
        collect([accountabilityPdfAsset(2, 'Shared asset')]),
    );

    expect($pdf)->toContain('parentheses')
        ->toContain('LONG-END')
        ->toContain('Shared asset')
        ->toContain('Individual Accountability')
        ->toContain('Shared Accountability')
        ->toContain('Employee Signature:')
        ->toContain('IT Dept. Representative:');

    expect(strpos($pdf, 'Individual Accountability'))->toBeLessThan(strpos($pdf, 'GH-00001'));
    expect(strpos($pdf, 'GH-00001'))->toBeLessThan(strpos($pdf, 'Shared Accountability'));
    expect(strpos($pdf, 'Shared Accountability'))->toBeLessThan(strpos($pdf, 'GH-00002'));
});

it('prints the main branch, not the first branch in the list', function () {
    $user = accountabilityPdfUser();
    $user->branch = (object) ['name' => 'Alabang'];

    expect(app(AccountabilityPdfService::class)->render($user, collect(), collect()))
        ->toContain('(Alabang)')->not->toContain('Greenhills');
});
