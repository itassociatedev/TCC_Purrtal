<?php

use App\Models\Asset;
use App\Services\OneDriveAssetPhotoService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    config()->set('services.onedrive', [
        'enabled' => true,
        'tenant_id' => 'tenant-test',
        'client_id' => 'client-test',
        'client_secret' => 'secret-test',
        'user_id' => 'onedrive-owner@example.test',
        'site_id' => null,
        'folder_path' => 'Asset management',
        'removed_masterlist_folder' => 'Removed Masterlists',
        'branch_folders' => ['GH' => 'Greenhills', 'MKT' => 'Makati', 'ALB' => 'Alabang'],
    ]);
});

it('uploads to the configured branch folder using the asset tag and submission version', function () {
    Http::fake([
        'https://login.microsoftonline.com/*' => Http::response(['access_token' => 'test-token']),
        'https://graph.microsoft.com/v1.0/*' => Http::response(['id' => 'drive-item-44', 'webUrl' => 'https://onedrive.example.test/item']),
    ]);
    $asset = new Asset(['branch' => 'Greenhills', 'asset_tag' => 'GH-00044']);
    $asset->id = 44;
    $imageBytes = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\xFF\xD9";

    $result = app(OneDriveAssetPhotoService::class)->upload($asset, $imageBytes, 'image/jpeg', 'jpg', 91);

    expect($result['item_id'])->toBe('drive-item-44')
        ->and($result['filename'])->toBe('GH-00044-91.jpg')
        ->and($result['branch_code'])->toBe('GH');

    Http::assertSent(fn ($request) => $request->method() === 'PUT'
        && str_contains($request->url(), 'Asset%20management/Greenhills/GH-00044-91.jpg:/content')
        && $request->body() === $imageBytes
        && $request->hasHeader('Content-Type', 'image/jpeg')
        && $request->hasHeader('Authorization', 'Bearer test-token'));
});

it('uses the asset tag branch code if the branch name is missing', function () {
    Http::fake([
        'https://login.microsoftonline.com/*' => Http::response(['access_token' => 'test-token']),
        'https://graph.microsoft.com/v1.0/*' => Http::response(['id' => 'drive-item-45', 'webUrl' => 'https://onedrive.example.test/item']),
    ]);
    $asset = new Asset(['branch' => null, 'asset_tag' => 'MKT-00045']);
    $asset->id = 45;

    $result = app(OneDriveAssetPhotoService::class)->upload($asset, 'jpeg-bytes', 'image/jpeg', 'jpg', 92);

    expect($result['branch_code'])->toBe('MKT')
        ->and($result['filename'])->toBe('MKT-00045-92.jpg');
    Http::assertSent(fn ($request) => str_contains($request->url(), 'Asset%20management/Makati/MKT-00045-92.jpg:/content'));
});

it('archives proof photos as unique files in the asset branch folder', function () {
    Http::fake([
        'https://login.microsoftonline.com/*' => Http::response(['access_token' => 'test-token']),
        'https://graph.microsoft.com/v1.0/*' => Http::response(['id' => 'drive-item-46', 'webUrl' => 'https://onedrive.example.test/proof']),
    ]);
    $asset = new Asset(['branch' => 'Greenhills', 'asset_tag' => 'GH-00046']);
    $asset->id = 46;
    $imageBytes = 'proof-image-bytes';

    $result = app(OneDriveAssetPhotoService::class)->archiveProof($asset, $imageBytes, 'image/jpeg', 'jpg');

    expect($result['item_id'])->toBe('drive-item-46')
        ->and($result['filename'])->toStartWith('GH-00046-archive-proof-')
        ->and($result['branch_code'])->toBe('GH');

    Http::assertSent(fn ($request) => $request->method() === 'PUT'
        && str_contains($request->url(), 'Asset%20management/Greenhills/GH-00046-archive-proof-')
        && $request->body() === $imageBytes
        && $request->hasHeader('Content-Type', 'image/jpeg')
        && $request->hasHeader('Authorization', 'Bearer test-token'));
});

it('answers 503 instead of crashing when a photo is opened without internet', function () {
    Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('Could not resolve host'));

    expect(fn () => app(OneDriveAssetPhotoService::class)->download('drive-item-47'))
        ->toThrow(fn (\Symfony\Component\HttpKernel\Exception\HttpException $e) => expect($e->getStatusCode())->toBe(503));
});

it('does not archive proof photos when OneDrive is disabled', function () {
    config()->set('services.onedrive.enabled', false);
    $asset = new Asset(['branch' => 'Greenhills', 'asset_tag' => 'GH-00047']);
    $asset->id = 47;

    expect(fn () => app(OneDriveAssetPhotoService::class)->archiveProof($asset, 'proof', 'image/jpeg', 'jpg'))
        ->toThrow(RuntimeException::class, 'OneDrive is not enabled for asset archive proof storage.');
});

it('archives a masterlist in the removed masterlists folder without altering its contents', function () {
    Http::fake([
        'https://login.microsoftonline.com/*' => Http::response(['access_token' => 'test-token']),
        'https://graph.microsoft.com/v1.0/*' => Http::response(['id' => 'drive-item-48', 'webUrl' => 'https://onedrive.example.test/archive']),
    ]);
    $workbook = 'saved-workbook-bytes';

    $result = app(OneDriveAssetPhotoService::class)->archiveMasterlist(
        $workbook,
        'batch-12-masterlist.xlsx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
    );

    expect($result['item_id'])->toBe('drive-item-48')
        ->and($result['filename'])->toBe('batch-12-masterlist.xlsx');
    Http::assertSent(fn ($request) => $request->method() === 'PUT'
        && str_contains($request->url(), 'Asset%20management/Removed%20Masterlists/batch-12-masterlist.xlsx:/content')
        && $request->body() === $workbook
        && $request->hasHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        && $request->hasHeader('Authorization', 'Bearer test-token'));
});

it('does not archive a masterlist when OneDrive is disabled', function () {
    config()->set('services.onedrive.enabled', false);

    expect(fn () => app(OneDriveAssetPhotoService::class)->archiveMasterlist('workbook', 'batch-13.xlsx', 'application/octet-stream'))
        ->toThrow(RuntimeException::class, 'OneDrive is not enabled');
});

it('refuses to upload an asset whose branch cannot be routed safely', function () {
    $asset = new Asset(['branch' => 'Unknown branch', 'asset_tag' => 'TCC-00046']);
    $asset->id = 46;

    expect(fn () => app(OneDriveAssetPhotoService::class)->upload($asset, 'bytes', 'image/jpeg', 'jpg', 93))
        ->toThrow(RuntimeException::class, 'branch could not be matched');
});

it('can read approved image bytes through the selected site drive endpoint', function () {
    config()->set('services.onedrive.site_id', 'tenant.sharepoint.com,site-guid,web-guid');
    Http::fake([
        'https://login.microsoftonline.com/*' => Http::response(['access_token' => 'test-token']),
        'https://graph.microsoft.com/v1.0/*' => Http::response('image-bytes', 200, ['Content-Type' => 'image/jpeg']),
    ]);

    $file = app(OneDriveAssetPhotoService::class)->download('drive-item-47');

    expect($file['contents'])->toBe('image-bytes')->and($file['content_type'])->toBe('image/jpeg');
    Http::assertSent(fn ($request) => $request->method() === 'GET'
        && str_contains($request->url(), '/sites/tenant.sharepoint.com%2Csite-guid%2Cweb-guid/drive/items/drive-item-47/content'));
});

it('reuses the Microsoft sign-in until it is about to end, and not after the settings change', function () {
    Http::fake([
        'https://login.microsoftonline.com/*' => Http::response(['access_token' => 'test-token', 'expires_in' => 3599]),
        'https://graph.microsoft.com/v1.0/*' => Http::response('bytes'),
    ]);
    $signIns = fn () => Http::recorded(fn ($request) => str_contains($request->url(), 'login.microsoftonline.com'))->count();
    $read = fn () => app(OneDriveAssetPhotoService::class)->download('item');

    $read();
    $read();
    expect($signIns())->toBe(1);
    Http::assertSent(fn ($request) => str_contains($request->url(), 'graph.microsoft.com') && $request->hasHeader('Authorization', 'Bearer test-token'));

    $this->travel(56)->minutes();
    $read();
    expect($signIns())->toBe(2);

    config()->set('services.onedrive.client_secret', 'new-secret');
    $read();
    expect($signIns())->toBe(3);
});
