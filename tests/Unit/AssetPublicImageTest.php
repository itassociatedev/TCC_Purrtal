<?php

use App\Http\Controllers\AssetPhotoController;
use App\Models\Asset;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

uses(TestCase::class);

it('serves a linked local image as image bytes without asset-page details', function () {
    Storage::fake('public');
    $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC');
    Storage::disk('public')->put('asset-photos/photo.png', $image);

    $submissions = Mockery::mock(HasMany::class);
    $submissions->shouldReceive('current')->once()->andReturnSelf();
    $submissions->shouldReceive('first')->once()->andReturnNull();

    $asset = Mockery::mock(Asset::class)->makePartial();
    $asset->setAttribute('image_path', 'asset-photos/photo.png');
    $asset->shouldReceive('photoSubmissions')->once()->andReturn($submissions);

    $response = app(AssetPhotoController::class)->showPublicImageFile($asset);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Content-Type'))->toBe('image/png')
        ->and($response->headers->get('Cache-Control'))->toContain('public')
        ->and($response->headers->get('Cache-Control'))->toContain('max-age=300')
        ->and($response->getContent())->toBe($image);
});

it('renders a public asset card with non-financial details and a signed image URL', function () {
    $asset = Mockery::mock(Asset::class)->makePartial();
    $asset->setAttribute('id', 42);
    $asset->setAttribute('name', 'Exam Table');
    $asset->setAttribute('asset_tag', 'GH-0042');
    $asset->setAttribute('branch', 'Greenhills');
    $asset->setAttribute('area', 'Treatment Room 2');
    $asset->setAttribute('assigned_personnel', 'Jordan Lee');
    $asset->setAttribute('image_path', 'asset-photos/exam-table.png');

    $response = app(AssetPhotoController::class)->showPublicAsset($asset);
    $request = Request::create('/assets/42/public-view');
    $request->headers->set('X-Inertia', 'true');
    $page = $response->toResponse($request)->getData(true);
    $details = $page['props']['asset'];

    parse_str((string) parse_url($details['imageUrl'], PHP_URL_QUERY), $query);

    expect($page['component'])->toBe('PublicAssetImage')
        ->and(array_keys($details))->toBe(['name', 'assetTag', 'branch', 'location', 'assignedPersonnel', 'imageUrl', 'fullImageUrl'])
        ->and($details['name'])->toBe('Exam Table')
        ->and($details['assetTag'])->toBe('GH-0042')
        ->and($details['branch'])->toBe('Greenhills')
        ->and($details['location'])->toBe('Treatment Room 2')
        ->and($details['assignedPersonnel'])->toBe('Jordan Lee')
        ->and(parse_url($details['imageUrl'], PHP_URL_PATH))->toBe('/assets/42/public-image-file')
        ->and($query)->toHaveKey('signature')
        ->and($query['size'])->toBe('medium')
        // Both addresses must open: a size added after signing would be refused.
        ->and(URL::hasValidSignature(Request::create($details['imageUrl'])))->toBeTrue()
        ->and(URL::hasValidSignature(Request::create($details['fullImageUrl'])))->toBeTrue()
        ->and($details['fullImageUrl'])->not->toContain('size=');
});

it('redirects previously printed image QR links to the public asset card', function () {
    $asset = new Asset;
    $asset->setAttribute('id', 42);

    $response = app(AssetPhotoController::class)->showPublicImage($asset);
    parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);

    expect($response->getStatusCode())->toBe(302)
        ->and(parse_url($response->headers->get('Location'), PHP_URL_PATH))->toBe('/assets/42/public-view')
        ->and($query)->toHaveKey('signature');
});
