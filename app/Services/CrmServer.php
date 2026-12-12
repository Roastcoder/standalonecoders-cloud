<?php

namespace App\Services;

use App\Helpers\SshMultiplexingHelper;
use App\Models\Server;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Fork-only: the WhatsApp CRM (Roastcoder/wacrm) next to the panel, with its own database (resources/crm).
 *
 * It uses the number linked in WhatsappGateway: that gateway answers the CRM like Meta's API would (resources/whatsapp/crm.js).
 * Everyone who writes to the number gets a contact in the CRM, except the chats the panel keeps (Webhook\Whatsapp). Its secrets live in .env on the host, beside the database they unlock.
 */
class CrmServer
{
    public const CONTAINER = 'coolify-crm';

    public const IMAGE = 'ghcr.io/roastcoder/wacrm:latest';

    /** The ids resources/whatsapp/crm.js gives the linked number. */
    public const PHONE_ID = '100000000000001';

    public const ACCOUNT_ID = '100000000000002';

    private const DIR = '/data/coolify/crm';

    /** @return array{state: string, domain: string} state is off, starting, failed or running */
    public function status(): array
    {
        $output = (string) instant_remote_process([
            'grep -s ^CRM_DOMAIN= '.self::DIR.'/.env || echo CRM_DOMAIN=',
            'docker inspect -f "{{.State.Health.Status}}" '.self::CONTAINER.' 2>/dev/null || echo none',
            'cat '.self::DIR.'/state 2>/dev/null || echo off',
        ], $this->host());
        [$domain, $health, $state] = array_pad(array_map('trim', explode("\n", $output)), 3, '');

        return [
            'state' => $health === 'healthy' ? 'running' : (in_array($state, ['starting', 'failed'], true) ? $state : 'off'),
            'domain' => substr($domain, strlen('CRM_DOMAIN=')),
        ];
    }

    /** Downloads and starts everything in the background on the host; status() follows it. */
    public function start(string $domain): void
    {
        $dir = self::DIR;
        $this->writeEnv($this->environment($domain, $this->env()));
        Cache::forget('crm-service-key');

        $commands = ["mkdir -p {$dir}/db {$dir}/files"];
        foreach (['compose.yaml', 'roles.sql', 'migrate.sh'] as $file) {
            $commands[] = 'printf %s '.escapeshellarg(base64_encode(file_get_contents(resource_path("crm/{$file}"))))." | base64 -d > {$dir}/{$file}";
        }
        $commands[] = 'printf %s '.escapeshellarg(base64_encode($this->proxyRoute($domain))).' | base64 -d > '.escapeshellarg($this->proxyFile());
        $commands[] = "echo starting > {$dir}/state";
        $run = "cd {$dir} && if docker compose pull -q && docker compose up -d --remove-orphans; then echo started > state; else echo failed > state; fi";
        $commands[] = 'nohup sh -c '.escapeshellarg($run)." > {$dir}/start.log 2>&1 &";
        instant_remote_process($commands, $this->host());

        // A gateway started before the CRM existed has to be rebuilt once. The WhatsApp link is kept.
        $gateway = app(WhatsappGateway::class);
        if ($gateway->status()['state'] !== 'offline' && ! $gateway->supportsCrm()) {
            $gateway->start();
        }
    }

    /** Stops the containers. Chats, contacts and logins stay on the server. */
    public function stop(): void
    {
        instant_remote_process([
            'cd '.self::DIR.' && docker compose down && echo off > state',
            'rm -f '.escapeshellarg($this->proxyFile()),
        ], $this->host(), true, false, 120);
    }

    public function startLog(): string
    {
        return (string) instant_remote_process(['tail -n 15 '.self::DIR.'/start.log 2>/dev/null || true'], $this->host(), false);
    }

    /** Creates a CRM login, or sets a new password for an existing one. The first login gets the linked WhatsApp number. */
    public function saveLogin(string $email, string $password): void
    {
        $env = $this->env();
        $email = strtolower(trim($email));
        $auth = 'http://'.self::CONTAINER.'-auth:9999/admin/users';
        $api = $this->api($env);

        $user = collect($api->get($auth, ['per_page' => 1000])->throw()->json('users'))->firstWhere('email', $email);
        $response = $user
            ? $api->put("{$auth}/{$user['id']}", ['password' => $password])
            : $api->post($auth, ['email' => $email, 'password' => $password, 'email_confirm' => true]);
        if (! $response->successful()) {
            throw new RuntimeException('The CRM did not accept this login: '.($response->json('msg') ?? 'HTTP '.$response->status()));
        }
        $this->connectWhatsapp($env, (string) $response->json('id'));
    }

    /** The tag that lets the CRM's bots answer a contact it created by itself. */
    public const BOT_TAG = 'Bot on';

    /**
     * Whether the CRM's bots may answer this number: only contacts saved before they first wrote, or tagged BOT_TAG.
     * Everyone else only shows there. Null when the CRM is off, so the panel answers as it would without it.
     */
    public function botMayAnswer(string $number): ?bool
    {
        try {
            $key = Crypt::decryptString(Cache::remember('crm-service-key', now()->addMinutes(10), fn () => Crypt::encryptString($this->env()['SERVICE_KEY'] ?? '')));
            $contact = $this->api(['SERVICE_KEY' => $key])->connectTimeout(2)->timeout(5)
                ->get('http://'.self::CONTAINER.'-rest:3000/contacts', [
                    'select' => 'created_at,conversations(first_inbound_at),contact_tags(tags(name))',
                    'phone_normalized' => 'eq.'.preg_replace('/\D/', '', $number),
                    'limit' => 1,
                ])->throw()->json(0);
        } catch (\Throwable) {
            return null;
        }
        if (! $contact) {
            return false;
        }
        $firstMessage = collect($contact['conversations'] ?? [])->pluck('first_inbound_at')->filter()->min();
        // The CRM creates a contact for a new sender in the same second as their first message.
        $saved = ! $firstMessage || strtotime($contact['created_at']) < strtotime($firstMessage) - 60;

        return $saved || collect($contact['contact_tags'] ?? [])->contains(fn (array $tag) => strcasecmp($tag['tags']['name'] ?? '', self::BOT_TAG) === 0);
    }

    /** Fills in the CRM's WhatsApp settings, which would otherwise ask for a Meta token. */
    private function connectWhatsapp(array $env, string $userId): void
    {
        $api = $this->api($env);
        $rest = 'http://'.self::CONTAINER.'-rest:3000';
        if ($api->get("{$rest}/whatsapp_config", ['select' => 'id', 'limit' => 1])->throw()->json() !== []) {
            return;
        }
        $accountId = $api->get("{$rest}/profiles", ['select' => 'account_id', 'user_id' => "eq.{$userId}"])->throw()->json('0.account_id');
        if (! $accountId) {
            throw new RuntimeException('The login was created, but the CRM has no account for it.');
        }
        $now = now()->toIso8601String();
        $api->post("{$rest}/whatsapp_config", [
            'user_id' => $userId,
            'account_id' => $accountId,
            'phone_number_id' => self::PHONE_ID,
            'waba_id' => self::ACCOUNT_ID,
            'access_token' => self::encrypt($this->gatewayKey('crm-token'), $env['ENCRYPTION_KEY']),
            'status' => 'connected',
            'connected_at' => $now,
            'registered_at' => $now,
            'subscribed_apps_at' => $now,
        ])->throw();
    }

    /**
     * The stack's settings. Secrets are made once and kept: the database was created with them.
     *
     * @param  array<string, string>  $current
     * @return array<string, string>
     */
    public function environment(string $domain, array $current = []): array
    {
        if (! preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $domain)) {
            throw new RuntimeException('Enter a domain such as crm.example.com.');
        }
        $secret = fn (string $name, int $bytes = 32) => $current[$name] ?? bin2hex(random_bytes($bytes));
        $jwtSecret = $secret('JWT_SECRET');

        return [
            'CRM_DOMAIN' => $domain,
            'CRM_IMAGE' => self::IMAGE,
            'DB_PASSWORD' => $secret('DB_PASSWORD'),
            'JWT_SECRET' => $jwtSecret,
            'ANON_KEY' => $current['ANON_KEY'] ?? self::jwt('anon', $jwtSecret),
            'SERVICE_KEY' => $current['SERVICE_KEY'] ?? self::jwt('service_role', $jwtSecret),
            'REALTIME_SECRET' => $secret('REALTIME_SECRET'),
            'ENCRYPTION_KEY' => $secret('ENCRYPTION_KEY'),
            'CRON_SECRET' => $secret('CRON_SECRET'),
            'WEBHOOK_SECRET' => $this->gatewayKey('crm-webhook'),
        ];
    }

    /** One domain: Supabase's paths go to their services, everything else to the CRM. */
    public function proxyRoute(string $domain): string
    {
        $routers = $services = '';
        foreach (['auth' => 9999, 'rest' => 3000, 'storage' => 5000, 'realtime' => 4000] as $name => $port) {
            $host = $name === 'realtime' ? 'realtime-dev.'.self::CONTAINER : self::CONTAINER."-{$name}";
            $passHost = $name === 'realtime' ? 'false' : 'true';
            $routers .= <<<YAML
    sc-crm-{$name}:
      rule: Host(`{$domain}`) && PathPrefix(`/{$name}/v1/`)
      entryPoints: [https]
      middlewares: [sc-crm-{$name}]
      service: sc-crm-{$name}
      tls:
        certResolver: letsencrypt

YAML;
            $services .= <<<YAML
    sc-crm-{$name}:
      loadBalancer:
        passHostHeader: {$passHost}
        servers:
          - url: http://{$host}:{$port}

YAML;
        }
        $app = self::CONTAINER;

        return <<<YAML
http:
  routers:
    sc-crm-http:
      rule: Host(`{$domain}`)
      entryPoints: [http]
      middlewares: [sc-crm-https]
      service: sc-crm
    sc-crm:
      rule: Host(`{$domain}`)
      entryPoints: [https]
      service: sc-crm
      tls:
        certResolver: letsencrypt
{$routers}  middlewares:
    sc-crm-https:
      redirectScheme:
        scheme: https
    sc-crm-auth:
      stripPrefix:
        prefixes: [/auth/v1]
    sc-crm-rest:
      stripPrefix:
        prefixes: [/rest/v1]
    sc-crm-storage:
      stripPrefix:
        prefixes: [/storage/v1]
    sc-crm-realtime:
      replacePathRegex:
        regex: ^/realtime/v1/(.*)
        replacement: /socket/\$1
  services:
    sc-crm:
      loadBalancer:
        servers:
          - url: http://{$app}:3000
{$services}
YAML;
    }

    /** The token format of the CRM's src/lib/whatsapp/encryption.ts. */
    public static function encrypt(string $text, string $hexKey): string
    {
        $iv = random_bytes(12);
        $cipher = openssl_encrypt($text, 'aes-256-gcm', hex2bin($hexKey), OPENSSL_RAW_DATA, $iv, $tag);

        return bin2hex($iv).':'.bin2hex($cipher).':'.bin2hex($tag);
    }

    private static function jwt(string $role, string $secret): string
    {
        $encode = fn (string $data) => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
        $payload = $encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'])).'.'
            .$encode(json_encode(['role' => $role, 'iss' => 'supabase', 'iat' => time(), 'exp' => time() + 10 * 365 * 86400]));

        return $payload.'.'.$encode(hash_hmac('sha256', $payload, $secret, true));
    }

    /** The gateway derives the same keys from the secret it shares with the panel. */
    private function gatewayKey(string $name): string
    {
        return hash_hmac('sha256', $name, app(WhatsappGateway::class)->secret());
    }

    /** @return array<string, string> */
    protected function env(): array
    {
        $env = [];
        foreach (explode("\n", (string) instant_remote_process(['cat '.self::DIR.'/.env 2>/dev/null || true'], $this->host())) as $line) {
            if (str_contains($line, '=')) {
                [$name, $value] = explode('=', trim($line), 2);
                $env[$name] = $value;
            }
        }

        return $env;
    }

    /** Through stdin, so no secret is part of a command line. */
    protected function writeEnv(array $env): void
    {
        $contents = collect($env)->map(fn (string $value, string $name) => "{$name}={$value}\n")->implode('');
        $write = 'umask 077 && mkdir -p '.self::DIR.' && cat > '.self::DIR.'/.env.new && mv '.self::DIR.'/.env.new '.self::DIR.'/.env';
        $process = runSshProcess(SshMultiplexingHelper::generateSshStdinCommand($this->host(), $write, disableMultiplexing: true, commandTimeout: 60), 60, $contents);
        if ($process->exitCode() !== 0) {
            throw new RuntimeException('Could not write the CRM settings on the server: '.trim($process->errorOutput()));
        }
    }

    private function api(array $env): PendingRequest
    {
        if (blank($env['SERVICE_KEY'] ?? null)) {
            throw new RuntimeException('Start the CRM first.');
        }

        return Http::withToken($env['SERVICE_KEY'])->acceptJson()->connectTimeout(5)->timeout(20);
    }

    private function proxyFile(): string
    {
        return rtrim($this->host()->proxyPath(), '/').'/dynamic/sc-crm.yaml';
    }

    protected function host(): Server
    {
        return Server::findOrFail(0);
    }
}
