<?php

use App\Livewire\Ai\Crm;
use App\Models\AiSettings;
use App\Models\InstanceSettings;
use App\Models\Team;
use App\Models\User;
use App\Services\CrmServer;
use App\Services\WhatsappGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Once;
use Livewire\Livewire;
use Symfony\Component\Yaml\Yaml;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::forceCreate(['id' => 0, 'fqdn' => 'https://app.example.com']);
    $this->rootTeam = Team::find(0) ?? Team::factory()->create(['id' => 0]);
    $this->admin = User::factory()->create();
    $this->admin->teams()->attach($this->rootTeam, ['role' => 'owner']);
    AiSettings::current()->update(['whatsapp_secret' => str_repeat('s', 48)]);
    Once::flush();
});

function crmWithEnv(array $env): CrmServer
{
    $crm = Mockery::mock(CrmServer::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $crm->shouldReceive('env')->andReturn($env);

    return $crm;
}

it('passes the bridge self-check', function () {
    $result = Process::run(['node', '--test', resource_path('whatsapp/crm.test.js')]);

    expect($result->successful())->toBeTrue($result->output());
})->skip(fn () => Process::run('node --version')->failed(), 'needs node');

it('makes secrets once and keeps them, and refuses a bad domain', function () {
    $crm = new CrmServer;
    $first = $crm->environment('crm.example.com');
    $second = $crm->environment('crm.example.org', $first);

    expect(array_diff_assoc($second, $first))->toBe(['CRM_DOMAIN' => 'crm.example.org'])
        ->and($first['WEBHOOK_SECRET'])->toBe(hash_hmac('sha256', 'crm-webhook', str_repeat('s', 48)));
    [$header, $payload, $signature] = explode('.', $first['SERVICE_KEY']);
    expect(json_decode(base64_decode(strtr($payload, '-_', '+/')), true)['role'])->toBe('service_role')
        ->and($signature)->toBe(rtrim(strtr(base64_encode(hash_hmac('sha256', "{$header}.{$payload}", $first['JWT_SECRET'], true)), '+/', '-_'), '='));

    expect(fn () => $crm->environment("crm.example.com\nX=1"))->toThrow(RuntimeException::class)
        ->and(fn () => $crm->environment('crm.example.com`) || Host(`x.com'))->toThrow(RuntimeException::class);
});

it('names every setting the stack needs and serves it on one domain', function () {
    $compose = file_get_contents(resource_path('crm/compose.yaml'));
    preg_match_all('/(?<!\$)\$\{(\w+)\}/', $compose, $used);
    expect(array_diff(array_unique($used[1]), array_keys((new CrmServer)->environment('crm.example.com'))))->toBe([])
        ->and(Yaml::parse($compose)['services']['db']['networks'])->toBe(['private']);

    $route = Yaml::parse((new CrmServer)->proxyRoute('crm.example.com'))['http'];
    expect($route['routers']['sc-crm-auth']['rule'])->toBe('Host(`crm.example.com`) && PathPrefix(`/auth/v1/`)')
        ->and($route['middlewares']['sc-crm-realtime']['replacePathRegex']['replacement'])->toBe('/socket/$1')
        ->and($route['services']['sc-crm-realtime']['loadBalancer']['servers'][0]['url'])->toBe('http://realtime-dev.coolify-crm:4000')
        ->and(array_keys($route['services']))->toHaveCount(5);
});

it('creates the first login and connects the linked number to it', function () {
    $key = bin2hex(random_bytes(32));
    Http::fake([
        'coolify-crm-auth:9999/*' => fn ($request) => Http::response($request->method() === 'GET' ? ['users' => []] : ['id' => 'user-1']),
        'coolify-crm-rest:3000/whatsapp_config*' => fn ($request) => Http::response($request->method() === 'GET' ? [] : null, $request->method() === 'GET' ? 200 : 201),
        'coolify-crm-rest:3000/profiles*' => Http::response([['account_id' => 'account-1']]),
    ]);
    crmWithEnv(['SERVICE_KEY' => 'service', 'ENCRYPTION_KEY' => $key])->saveLogin('Me@Example.com', 'long-password');

    Http::assertSent(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), 'admin/users') && $request['email'] === 'me@example.com' && $request['email_confirm'] === true);
    Http::assertSent(function ($request) use ($key) {
        if ($request->method() !== 'POST' || ! str_contains($request->url(), 'whatsapp_config')) {
            return false;
        }
        [$iv, $cipher, $tag] = array_map('hex2bin', explode(':', $request['access_token']));

        return $request['account_id'] === 'account-1'
            && openssl_decrypt($cipher, 'aes-256-gcm', hex2bin($key), OPENSSL_RAW_DATA, $iv, $tag) === hash_hmac('sha256', 'crm-token', str_repeat('s', 48));
    });
});

it('only sets a new password for an existing login', function () {
    Http::fake([
        'coolify-crm-auth:9999/*' => fn ($request) => Http::response($request->method() === 'GET' ? ['users' => [['id' => 'user-1', 'email' => 'me@example.com']]] : ['id' => 'user-1']),
        'coolify-crm-rest:3000/*' => Http::response([['id' => 'config-1']]),
    ]);
    crmWithEnv(['SERVICE_KEY' => 'service'])->saveLogin('me@example.com', 'long-password');

    Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request->data() === ['password' => 'long-password']);
    Http::assertNotSent(fn ($request) => $request->method() === 'POST');
});

it('shows the CRM page to instance admins only and forgets the password', function () {
    $crm = Mockery::mock(CrmServer::class);
    $crm->shouldReceive('status')->andReturn(['state' => 'running', 'domain' => 'crm.example.com']);
    $crm->shouldReceive('saveLogin')->once()->with('me@example.com', 'long-password');
    app()->instance(CrmServer::class, $crm);
    app()->instance(WhatsappGateway::class, Mockery::mock(WhatsappGateway::class, ['isLinked' => true]));

    Livewire::actingAs($this->admin)->test(Crm::class)
        ->assertSee('https://crm.example.com', false)
        ->set('email', 'me@example.com')
        ->set('password', 'short')->call('saveLogin')->assertHasErrors('password')
        ->set('password', 'long-password')->call('saveLogin')->assertHasNoErrors()->assertSet('password', '');

    $employee = User::factory()->create();
    $employee->teams()->attach(Team::factory()->create(), ['role' => 'member']);
    Once::flush();
    Livewire::actingAs($employee)->test(Crm::class)->assertRedirect(route('dashboard'));
});

it('ships every resource folder the services read in the production image', function () {
    $dockerfile = file_get_contents(base_path('docker/production/Dockerfile'));

    expect($dockerfile)->toContain('resources/crm ./resources/crm')->toContain('resources/whatsapp ./resources/whatsapp');
});

it('lets the bots answer saved contacts only', function () {
    $contact = fn (string $created, ?string $first, array $tags = []) => [['created_at' => $created, 'conversations' => [['first_inbound_at' => $first]], 'contact_tags' => array_map(fn ($name) => ['tags' => ['name' => $name]], $tags)]];
    Http::fake(['coolify-crm-rest:3000/contacts*' => Http::sequence()
        ->push($contact('2026-12-01T10:00:00Z', '2026-12-05T10:00:00Z'))
        ->push($contact('2026-12-01T10:00:00Z', null))
        ->push($contact('2026-12-05T10:00:00Z', '2026-12-05T10:00:00Z'))
        ->push($contact('2026-12-05T10:00:00Z', '2026-12-05T10:00:00Z', ['bot on']))
        ->push([])
        ->push('down', 500)]);
    $crm = crmWithEnv(['SERVICE_KEY' => 'service']);

    expect(array_map(fn () => $crm->botMayAnswer('+91 90000 00001'), range(1, 6)))->toBe([true, true, false, true, false, null]);
    Http::assertSent(fn ($request) => $request['phone_normalized'] === 'eq.919000000001');
});
