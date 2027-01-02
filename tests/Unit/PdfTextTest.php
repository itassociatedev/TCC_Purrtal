<?php

use App\Services\AccountabilityPdfService;
use App\Services\AssetAccountabilityFormPdfService;
use App\Support\PdfText;
use Tests\TestCase;

uses(TestCase::class);

test('every line fits the column, also capitals and words without spaces', function (string $text) {
    foreach (PdfText::wrap($text, 137, 11) as $line) {
        expect(PdfText::width($line, 11))->toBeLessThanOrEqual(137);
    }
    expect(str_replace([' ', "\n"], '', implode('', PdfText::wrap($text, 137, 11))))->toBe(str_replace([' ', "\n"], '', $text));
})->with([
    'DEFECTIVE KEYBOARD, WAITING FOR WARRANTY REPLACEMENT FROM SUPPLIER', str_repeat('M', 90), 'https://example.test/'.str_repeat('Abc9', 40),
    "Charger: yes\nBag: yes", 'Issued to Niño Peñaranda – “spare” unit', '',
]);

test('typed line breaks stay and Filipino letters and signs print', function () {
    expect(PdfText::wrap("Charger: yes\r\n\nBag: yes", 137, 11))->toBe(['Charger: yes', 'Bag: yes'])
        ->and(PdfText::latin('Niño ₱1,500'))->toBe("Ni\xF1o PHP 1,500")
        ->and(PdfText::escape('Niño (A\\B)'))->toBe('Ni\\361o \\(A\\\\B\\)');
});

test('a remark taller than a page continues on the next one in both forms', function () {
    $asset = fn (string $remarks) => (object) ['id' => 1, 'name' => 'Laptop', 'asset_tag' => 'MKT-1', 'serial_no' => 'S', 'model_no' => null, 'condition' => 'Good', 'remarks' => $remarks];
    $user = (object) ['name' => 'Ana', 'department' => 'Operations', 'branch' => (object) ['name' => 'Makati']];
    $assets = collect([$asset(str_repeat("line\n", 200).'LAST')]);
    foreach ([
        app(AccountabilityPdfService::class)->render($user, $assets, collect()),
        app(AssetAccountabilityFormPdfService::class)->render([['user' => $user, 'personal' => $assets, 'shared' => collect()]]),
    ] as $pdf) {
        preg_match_all('/1 0 0 1 [\d.]+ (-?[\d.]+) Tm \((line|LAST)\)/', $pdf, $found);
        expect($found[1])->toHaveCount(201)->and(min(array_map('floatval', $found[1])))->toBeGreaterThan(50);
    }
});
