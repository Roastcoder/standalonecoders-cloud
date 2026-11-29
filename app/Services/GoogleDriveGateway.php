<?php

namespace App\Services;

use App\Helpers\SshMultiplexingHelper;
use App\Models\S3Storage;
use App\Models\Server;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Google Drive as a backup destination. An rclone container on the panel server serves the Drive as an
 * S3 API (`rclone serve s3`), so backups, retention, restore and downloads use the S3 code unchanged.
 * Each bucket is a folder in the root of the Drive. The `drive.file` scope only reaches files rclone created.
 */
class GoogleDriveGateway
{
    public const IMAGE = 'rclone/rclone:1.71.2';

    public const SCOPE = 'https://www.googleapis.com/auth/drive.file';

    private const ENV_FILE = '/data/coolify/gdrive/rclone.env';

    private const PORT = 8080;

    public static function redirectUri(): string
    {
        return rtrim(base_url(), '/').'/storages/google-drive/callback';
    }

    public static function authorizationUrl(string $clientId, string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => self::redirectUri(),
            'response_type' => 'code',
            'scope' => self::SCOPE,
            // offline + consent: Google returns a refresh token, also when the account approved this client before.
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
        ]);
    }

    public static function exchangeCode(string $clientId, string $clientSecret, string $code): string
    {
        $response = Http::asForm()->timeout(20)->post('https://oauth2.googleapis.com/token', [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'code' => $code,
            'redirect_uri' => self::redirectUri(),
            'grant_type' => 'authorization_code',
        ]);
        $refreshToken = $response->json('refresh_token');
        if (! $response->successful() || ! is_string($refreshToken) || $refreshToken === '') {
            throw new RuntimeException('Google did not return access to the Drive: '.($response->json('error_description') ?? $response->json('error') ?? 'HTTP '.$response->status()));
        }

        return $refreshToken;
    }

    /**
     * The env file of the rclone container: the Drive remote and the S3 keys of the gateway.
     */
    public static function envFile(string $clientId, string $clientSecret, string $refreshToken, string $key, string $secret): string
    {
        $token = json_encode([
            'access_token' => '',
            'token_type' => 'Bearer',
            'refresh_token' => $refreshToken,
            // An expired access token makes rclone fetch a new one with the refresh token on the first request.
            'expiry' => '2000-01-01T00:00:00Z',
        ], JSON_UNESCAPED_SLASHES);

        foreach ([$clientId, $clientSecret, $refreshToken, $key, $secret] as $value) {
            if (preg_match('/[\r\n",]/', $value)) {
                throw new RuntimeException('Google Drive credentials must not contain line breaks, quotes or commas.');
            }
        }

        return implode("\n", [
            'RCLONE_CONFIG_GDRIVE_TYPE=drive',
            'RCLONE_CONFIG_GDRIVE_CLIENT_ID='.$clientId,
            'RCLONE_CONFIG_GDRIVE_CLIENT_SECRET='.$clientSecret,
            'RCLONE_CONFIG_GDRIVE_SCOPE=drive.file',
            'RCLONE_CONFIG_GDRIVE_TOKEN='.$token,
            // rclone splits list flags from env vars on commas; the quotes keep "key,secret" one pair.
            'RCLONE_AUTH_KEY="'.$key.','.$secret.'"',
        ])."\n";
    }

    /**
     * Writes the env file through stdin, so no secret is part of a command line, then (re)starts the container
     * on the `coolify` network and creates the bucket folder.
     */
    public static function start(Server $server, string $envFile, string $bucket): void
    {
        $writeEnv = 'umask 077 && mkdir -p '.dirname(self::ENV_FILE).' && cat > '.self::ENV_FILE;
        $process = runSshProcess(
            SshMultiplexingHelper::generateSshStdinCommand($server, $writeEnv, disableMultiplexing: true, commandTimeout: 60),
            60,
            $envFile,
        );
        if ($process->exitCode() !== 0) {
            throw new RuntimeException('Could not write the Google Drive settings on the server: '.trim($process->errorOutput()));
        }

        instant_remote_process([
            'docker rm -f '.S3Storage::GOOGLE_DRIVE_HOST.' >/dev/null 2>&1 || true',
            'docker run -d --name '.S3Storage::GOOGLE_DRIVE_HOST.' --restart unless-stopped --network coolify'
                .' --env-file '.self::ENV_FILE.' '.self::IMAGE
                // No VFS write cache: an upload is in the Drive when the S3 request returns.
                .' serve s3 --addr :'.self::PORT.' --force-path-style=true gdrive: >/dev/null',
            'docker exec '.S3Storage::GOOGLE_DRIVE_HOST.' rclone mkdir '.escapeshellarg('gdrive:'.$bucket),
        ], $server, timeout: 180);
    }

    /**
     * Connects the Drive and returns the storage the backups can select.
     */
    public static function connect(Server $server, int $teamId, string $clientId, string $clientSecret, string $refreshToken, string $bucket): S3Storage
    {
        $key = Str::random(20);
        $secret = Str::random(40);
        self::start($server, self::envFile($clientId, $clientSecret, $refreshToken, $key, $secret), $bucket);

        $storage = S3Storage::where('uuid', S3Storage::GOOGLE_DRIVE_UUID)->first() ?? new S3Storage;
        $storage->uuid = S3Storage::GOOGLE_DRIVE_UUID;
        $storage->team_id = $teamId;
        $storage->fill([
            'name' => 'Google Drive',
            'description' => 'Backups in the Google Drive folder "'.$bucket.'"',
            'region' => 'us-east-1',
            'key' => $key,
            'secret' => $secret,
            'bucket' => $bucket,
            'endpoint' => 'http://'.S3Storage::GOOGLE_DRIVE_HOST.':'.self::PORT,
            'use_path_style_endpoint' => true,
        ]);
        $storage->save();

        // Wait until the container answers, so testConnection() does not mail a failure while it starts.
        retry(10, fn () => $storage->filesystem()->files(), 2000);
        $storage->testConnection(shouldSave: true);

        return $storage;
    }
}
