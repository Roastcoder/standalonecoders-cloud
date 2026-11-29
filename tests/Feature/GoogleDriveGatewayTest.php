<?php

use App\Models\InstanceSettings;
use App\Models\S3Storage;
use App\Models\Team;
use App\Models\User;
use App\Services\GoogleDriveGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0]);
});

it('writes the rclone env file with the drive remote and gateway keys', function () {
    $env = GoogleDriveGateway::envFile('id.apps.googleusercontent.com', 'sec', 'refresh-1', 'KEY', 'SECRET');

    expect($env)->toContain("RCLONE_CONFIG_GDRIVE_TYPE=drive\n")
        ->toContain("RCLONE_CONFIG_GDRIVE_SCOPE=drive.file\n")
        ->toContain('"refresh_token":"refresh-1"')
        ->toContain("RCLONE_AUTH_KEY=\"KEY,SECRET\"\n");
});

it('rejects credentials that would add lines to the env file', function () {
    GoogleDriveGateway::envFile('id', "sec\nRCLONE_X=1", 'r', 'k', 's');
})->throws(RuntimeException::class);

it('asks google for offline access to app files only', function () {
    parse_str(parse_url(GoogleDriveGateway::authorizationUrl('cid', 'st'), PHP_URL_QUERY), $query);

    expect($query)->toMatchArray([
        'client_id' => 'cid',
        'scope' => 'https://www.googleapis.com/auth/drive.file',
        'access_type' => 'offline',
        'prompt' => 'consent',
        'state' => 'st',
    ])->and($query['redirect_uri'])->toEndWith('/storages/google-drive/callback');
});

it('trusts the gateway host only for the google drive storage', function () {
    $drive = new S3Storage(['endpoint' => 'http://coolify-gdrive:8080']);
    $drive->uuid = S3Storage::GOOGLE_DRIVE_UUID;
    $other = new S3Storage(['endpoint' => 'http://coolify-gdrive:8080']);
    $other->uuid = 'abc';

    expect($drive->isGoogleDrive())->toBeTrue()
        ->and($drive->trustedInternalHosts())->toBe(['coolify-gdrive'])
        ->and($drive->helperNetworkOption())->toBe(' --network coolify')
        ->and($other->isGoogleDrive())->toBeFalse()
        ->and($other->trustedInternalHosts())->toBe([])
        ->and($other->helperNetworkOption())->toBe('');
});

it('refuses a google callback whose state does not match', function () {
    $user = User::factory()->create();
    $team = $user->teams()->first() ?? Team::factory()->create();
    $user->teams()->syncWithoutDetaching([$team->id => ['role' => 'owner']]);
    $team->forceFill(['show_boarding' => false])->save();

    $this->actingAs($user)
        ->withSession(['currentTeam' => $team, 'google_drive_setup' => ['state' => 'right', 'client_id' => 'c', 'client_secret' => encrypt('s'), 'folder' => 'backups']])
        ->get('/storages/google-drive/callback?state=wrong&code=x')
        ->assertRedirect(route('storage.index'))
        ->assertSessionHas('error');

    expect(S3Storage::where('uuid', S3Storage::GOOGLE_DRIVE_UUID)->exists())->toBeFalse();
});
