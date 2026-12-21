<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Http;

/** Archiving needs OneDrive. This answers in its place, so the tests also run where it is off (GitHub) and never reach the real one. */
trait FakesOneDrive
{
    protected function setUpFakesOneDrive(): void
    {
        config()->set('services.onedrive', [
            'enabled' => true, 'tenant_id' => 't', 'client_id' => 'c', 'client_secret' => 's', 'user_id' => 'owner@example.test', 'site_id' => null,
            'folder_path' => 'Asset management', 'removed_masterlist_folder' => 'Removed Masterlists',
            'branch_folders' => ['GH' => 'Greenhills', 'MKT' => 'Makati', 'ALB' => 'Alabang'],
        ]);
        Http::fake([
            'https://login.microsoftonline.com/*' => Http::response(['access_token' => 'test-token']),
            '*' => Http::response(['id' => 'test-item', 'webUrl' => 'https://onedrive.example.test/item']),
        ]);
    }
}
