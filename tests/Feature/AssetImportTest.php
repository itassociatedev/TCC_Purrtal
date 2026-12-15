<?php

use App\Models\Asset;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AssetTestPositions;

/** Imports the CSV as an administrator and returns the success message. */
function importAssetCsv(string $csv): string
{
    Storage::fake('local');
    $admin = User::factory()->create([
        'role_id' => Role::firstOrCreate(['name' => 'Admin'])->id, 'position_id' => AssetTestPositions::idFor('Admin'),
    ]);

    test()->actingAs($admin)->post(route('admin.assets.import-workbook'), [
        'file' => UploadedFile::fake()->createWithContent('masterlist.csv', $csv),
    ])->assertRedirect()->assertSessionHasNoErrors();

    return session('success');
}

function importedAsset(string $tag): Asset
{
    return Asset::where('asset_tag', $tag)->firstOrFail();
}

function storedAsset(User $holder): Asset
{
    return Asset::create([
        'name' => 'Laptop', 'asset_tag' => 'MKT-00200', 'serial_no' => 'SN-1', 'model_no' => 'M-1',
        'branch' => 'Alabang', 'area' => 'Server Room', 'condition' => 'Fair', 'asset_status' => 'In Storage',
        'qty' => 1, 'unit_value' => 45000, 'total_value' => 45000, 'purchase_date' => '2024-03-04',
        'user_id' => $holder->id, 'assigned_personnel' => $holder->name,
    ]);
}

function assertStoredValuesKept(User $holder): void
{
    $asset = importedAsset('MKT-00200');

    expect($asset->serial_no)->toBe('SN-1')
        ->and($asset->model_no)->toBe('M-1')
        ->and($asset->branch)->toBe('Alabang')
        ->and($asset->area)->toBe('Server Room')
        ->and($asset->condition)->toBe('Fair')
        ->and($asset->asset_status)->toBe('In Storage')
        ->and((float) $asset->unit_value)->toBe(45000.0)
        ->and((float) $asset->total_value)->toBe(45000.0)
        ->and(substr((string) $asset->purchase_date, 0, 10))->toBe('2024-03-04')
        ->and($asset->user_id)->toBe($holder->id)
        ->and($asset->assigned_personnel)->toBe($holder->name);
}

it('keeps stored values when a re-imported sheet lacks their columns', function () {
    $holder = User::factory()->create(['name' => 'Ana Cruz']);
    storedAsset($holder);

    importAssetCsv("Asset Tag,Asset Name,Color\nMKT-00200,Work Laptop,Silver\n");

    assertStoredValuesKept($holder);
    expect(importedAsset('MKT-00200')->name)->toBe('Work Laptop')
        ->and(importedAsset('MKT-00200')->color)->toBe('Silver');
});

it('keeps stored values when cells are blank or the export dash', function (string $blank) {
    $holder = User::factory()->create(['name' => 'Ana Cruz']);
    storedAsset($holder);
    $header = 'Asset Tag,Asset Name,Serial No.,Model No.,Branch,Area,Condition,Status,Qty,Unit Value,Purchased Date,Assigned Personnel';

    importAssetCsv($header."\nMKT-00200".str_repeat(",{$blank}", 11)."\n");

    assertStoredValuesKept($holder);
    expect(importedAsset('MKT-00200')->name)->toBe('Laptop');
})->with(['', '-']);

it('still applies defaults to a new asset', function () {
    importAssetCsv("Asset Tag,Asset Name,Condition,Status\nMKT-00201,Chair,,\n");

    $asset = importedAsset('MKT-00201');
    expect($asset->condition)->toBe('Good')
        ->and($asset->asset_status)->toBe('New')
        ->and($asset->qty)->toBe(1)
        ->and((float) $asset->unit_value)->toBe(0.0)
        ->and($asset->branch)->toBe('Makati');
});

it('recalculates the total value from the stored quantity when only the price changes', function () {
    Asset::create(['name' => 'Chairs', 'asset_tag' => 'MKT-00202', 'qty' => 3, 'unit_value' => 100, 'total_value' => 300]);

    importAssetCsv("Asset Tag,Asset Name,Price\nMKT-00202,Chairs,150\n");

    expect((float) importedAsset('MKT-00202')->total_value)->toBe(450.0);
});

it('recognises decorated headers and common synonyms', function () {
    $message = importAssetCsv(
        "Item Name:,Property_Number*,Serial Number,Location,Price,Date Acquired *\n"
        ."Projector,MKT-00203,SN-9,Lobby,\"1,500.50\",03/04/2024\n"
    );

    $asset = importedAsset('MKT-00203');
    expect($asset->name)->toBe('Projector')
        ->and($asset->serial_no)->toBe('SN-9')
        ->and($asset->area)->toBe('Lobby')
        ->and((float) $asset->unit_value)->toBe(1500.5)
        ->and(substr((string) $asset->purchase_date, 0, 10))->toBe('2024-03-04')
        ->and($message)->not->toContain('Ignored');
});

it('reports dates it cannot read and keeps the stored date', function () {
    Asset::create(['name' => 'Desk', 'asset_tag' => 'MKT-00204', 'purchase_date' => '2023-01-15']);

    $message = importAssetCsv(
        "Asset Tag,Asset Name,Purchased Date,Warranty Exp.\n"
        ."MKT-00204,Desk,25/04/2024,12/31/2027\n"
        ."MKT-00205,Lamp,02/30/2024,soon\n"
    );

    expect(substr((string) importedAsset('MKT-00204')->purchase_date, 0, 10))->toBe('2023-01-15')
        ->and(substr((string) importedAsset('MKT-00204')->warranty_expiration, 0, 10))->toBe('2027-12-31')
        ->and(importedAsset('MKT-00205')->purchase_date)->toBeNull()
        ->and($message)->toContain('3 date(s) could not be read')
        ->toContain('row 2 purchase date "25/04/2024"')
        ->toContain('row 3 purchase date "02/30/2024"')
        ->toContain('row 3 warranty expiration "soon"');
});

it('names the columns it ignored', function () {
    $message = importAssetCsv("Asset Tag,Asset Name,Notes,,Total Value\nMKT-00206,Fan,ok,x,10\n");

    expect($message)->toContain('Ignored columns (not imported): Notes, Total Value.');
});

it('keeps the stored value on a partial re-import of a masterlist matched by its codes', function () {
    importAssetCsv("Asset Name,Sticker Code,T-Number,Branch,Serial No.,Unit Value,Remarks\nFan,A-1,T-1,Makati,SN1,250,Old fan\n");
    importAssetCsv("Asset Name,Sticker Code,T-Number,Branch,Serial No.\nFan,A-1,T-1,Makati,\n");

    expect(Asset::count())->toBe(1);
    $asset = Asset::first();
    expect($asset->serial_no)->toBe('SN1')
        ->and($asset->remarks)->toBe('Old fan')
        ->and((float) $asset->unit_value)->toBe(250.0);
});

it('reports remarks as ignored beside a verification flag column', function () {
    $message = importAssetCsv("Asset Tag,Asset Name,Remarks,Verification Flag\nMKT-00207,Fan,check,yes\n");

    expect($message)->toContain('Remarks, Verification Flag.');
});
