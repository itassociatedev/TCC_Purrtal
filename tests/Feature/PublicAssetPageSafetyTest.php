<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** The sticker page opens for anyone who scans. It must show one asset and be no way further into the site. */
class PublicAssetPageSafetyTest extends TestCase
{
    use RefreshDatabase;

    private function asset(string $tag = 'GH-92001', array $details = []): Asset
    {
        Storage::fake('public');
        Storage::disk('public')->put('assets/chair.png', UploadedFile::fake()->image('chair.png', 20, 20)->getContent());

        return Asset::create(['name' => 'Chair', 'asset_tag' => $tag, 'image_path' => 'assets/chair.png', ...$details]);
    }

    public function test_the_page_tells_an_outsider_only_what_it_shows(): void
    {
        $asset = $this->asset(details: ['serial_no' => 'SECRET-SERIAL', 'remarks' => 'SECRET-REMARK']);

        $page = $this->get('/a/'.$asset->qr_code)->assertOk()
            ->assertDontSee('SECRET-')
            ->assertDontSee('Ziggy')
            ->assertDontSee('/assets/'.$asset->id.'/')
            ->viewData('page');

        $this->assertSame(['name', 'assetTag', 'branch', 'location', 'assignedPersonnel', 'imageUrl', 'fullImageUrl'], array_keys($page['props']['asset']));
        $this->assertNull($page['props']['auth']['user']);
        $this->assertSame([], $page['props']['auth']['notifications']);
        $this->get($page['props']['asset']['imageUrl'])->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get($page['props']['asset']['fullImageUrl'])->assertOk()->assertHeader('Cache-Control', 'max-age=300, private');
        $this->assertGuest();
    }

    public function test_the_photo_does_not_tell_where_it_was_taken(): void
    {
        $asset = $this->asset();
        $jpeg = UploadedFile::fake()->image('phone.jpg', 40, 20)->getContent();
        $exif = "Exif\0\0MM\0*".pack('NnnnNnnN', 8, 1, 0x0112, 3, 1, 6, 0, 0).'GPS 14.5995 N';
        $phone = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2).'second picture GPS';
        Storage::disk('public')->put('assets/chair.png', $phone);

        $sent = $this->get('/a/'.$asset->qr_code.'/photo')->assertOk()->assertHeader('Content-Type', 'image/jpeg')->getContent();
        $this->assertStringNotContainsString('GPS', $sent);
        $this->assertSame(6, exif_read_data('data://image/jpeg;base64,'.base64_encode($sent))['Orientation'], 'The photo must still stand the right way up.');
        $this->assertSame([40, 20], array_slice(getimagesizefromstring($sent), 0, 2));
        $this->assertNotFalse(imagecreatefromstring($sent));
    }

    public function test_someone_logged_in_still_gets_the_addresses_their_notifications_need(): void
    {
        $this->actingAs(User::factory()->create())->get('/a/'.$this->asset()->qr_code)->assertOk()->assertSee('Ziggy');
    }

    public function test_script_in_the_details_stays_text(): void
    {
        $asset = $this->asset(details: ['name' => '</script><script>alert(1)</script>', 'area' => '"><img src=x onerror=alert(1)>']);

        $html = $this->get('/a/'.$asset->qr_code)->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
    }

    public function test_the_page_cannot_be_framed_or_listed_by_search_engines(): void
    {
        $asset = $this->asset();
        foreach (['/a/'.$asset->qr_code, URL::signedRoute('assets.public-view', ['asset' => $asset->id])] as $url) {
            $this->get($url)->assertOk()->assertHeader('X-Frame-Options', 'DENY')->assertHeader('X-Robots-Tag', 'noindex, nofollow')
                ->assertHeader('Referrer-Policy', 'same-origin');
        }
    }

    public function test_nothing_can_be_sent_to_the_page(): void
    {
        $code = $this->asset()->qr_code;
        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            $this->{$method}('/a/'.$code)->assertStatus(405);
            $this->{$method}('/a/'.$code.'/photo')->assertStatus(405);
        }
    }

    public function test_an_old_signed_link_opens_only_its_own_asset(): void
    {
        $one = $this->asset();
        $two = $this->asset('GH-92002');

        foreach (['assets.public-view', 'assets.public-image-file'] as $route) {
            $link = URL::signedRoute($route, ['asset' => $one->id]);
            $this->get($link)->assertOk();
            $this->get(str_replace("/assets/{$one->id}/", "/assets/{$two->id}/", $link))->assertForbidden();
            $this->get(route($route, ['asset' => $two->id]))->assertForbidden();
        }
    }

    public function test_guessing_codes_is_cut_off(): void
    {
        foreach (range(1, 60) as $_) {
            $this->get('/a/ZZZZZZZZZZ')->assertNotFound();
        }
        $this->get('/a/ZZZZZZZZZZ')->assertTooManyRequests();
    }

    public function test_an_archived_asset_looks_the_same_as_an_unknown_code(): void
    {
        $asset = $this->asset();
        DB::table('assets')->where('id', $asset->id)->delete();

        $this->get('/a/'.$asset->qr_code)->assertNotFound()->assertDontSee('Chair');
        $this->get('/a/'.$asset->qr_code.'/photo')->assertNotFound();
    }
}
