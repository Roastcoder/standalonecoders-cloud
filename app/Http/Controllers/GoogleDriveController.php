<?php

namespace App\Http\Controllers;

use App\Models\S3Storage;
use App\Models\Server;
use App\Rules\ValidS3BucketName;
use App\Services\GoogleDriveGateway;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;

class GoogleDriveController extends Controller
{
    use AuthorizesRequests;

    private const SESSION_KEY = 'google_drive_setup';

    public function connect(Request $request): RedirectResponse
    {
        $this->authorize('create', S3Storage::class);
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:255', 'regex:/^[\w.-]+\.apps\.googleusercontent\.com$/'],
            'client_secret' => ['required', 'string', 'max:255', 'regex:/^\S+$/'],
            'folder' => ['required', 'string', 'min:3', 'max:63', new ValidS3BucketName],
        ]);

        $state = Str::random(40);
        $request->session()->put(self::SESSION_KEY, [
            'state' => $state,
            'client_id' => $data['client_id'],
            'client_secret' => encrypt($data['client_secret']),
            'folder' => $data['folder'],
        ]);

        return redirect()->away(GoogleDriveGateway::authorizationUrl($data['client_id'], $state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $this->authorize('create', S3Storage::class);
        $setup = $request->session()->pull(self::SESSION_KEY);
        if (! is_array($setup) || ! is_string($request->query('state')) || ! hash_equals($setup['state'], $request->query('state'))) {
            return redirect()->route('storage.index')->with('error', 'The Google sign-in expired. Start again.');
        }
        if (! is_string($request->query('code'))) {
            return redirect()->route('storage.index')->with('error', 'Google Drive was not connected: '.($request->query('error') ?: 'no access was granted').'.');
        }

        try {
            $clientSecret = decrypt($setup['client_secret']);
            $refreshToken = GoogleDriveGateway::exchangeCode($setup['client_id'], $clientSecret, $request->query('code'));
            $server = Server::where('id', 0)->firstOrFail();
            $storage = GoogleDriveGateway::connect($server, currentTeam()->id, $setup['client_id'], $clientSecret, $refreshToken, $setup['folder']);
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('storage.index')->with('error', 'Google Drive was not connected: '.$e->getMessage());
        }

        return redirect()->route('storage.index')->with('success', 'Google Drive connected to the folder "'.$storage->bucket.'". Select it as the S3 storage of a backup.');
    }
}
