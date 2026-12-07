<?php

namespace App\Livewire\Server;

use App\Models\Server;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Component;

/**
 * RAM and disk used by each resource on a server, read from the Docker daemon on demand.
 */
class ResourceUsage extends Component
{
    use AuthorizesRequests;

    private const SPLIT = '---SC-SPLIT---';

    /** Platform containers have no resource label, so they get a readable name here. */
    private const PLATFORM_NAMES = [
        'coolify' => 'Panel',
        'coolify-db' => 'Panel database',
        'coolify-redis' => 'Panel cache',
        'coolify-realtime' => 'Panel realtime',
        'coolify-proxy' => 'Proxy',
        'coolify-proxy-logrotate' => 'Proxy log rotation',
        'coolify-sentinel' => 'Monitoring agent',
        'coolify-ollama' => 'Yogii AI model',
        'coolify-whatsapp' => 'WhatsApp',
        'coolify-mail' => 'Mail server',
        'coolify-webmail' => 'Webmail',
        'coolify-vscode' => 'VS Code',
        'coolify-crm' => 'CRM',
        'coolify-crm-db' => 'CRM database',
        'coolify-crm-auth' => 'CRM logins',
        'coolify-crm-rest' => 'CRM data API',
        'coolify-crm-realtime' => 'CRM live updates',
        'coolify-crm-storage' => 'CRM files',
        'coolify-crm-cron' => 'CRM scheduler',
    ];

    public Server $server;

    public ?array $report = null;

    public string $sort = 'ram';

    public function mount(Server $server): void
    {
        $this->authorize('view', $server);
        $this->server = $server;
    }

    public function load(): void
    {
        $this->authorize('view', $this->server);
        try {
            if (! $this->server->isFunctional()) {
                throw new \RuntimeException('Validate the server connection first.');
            }
            $split = self::SPLIT;
            $output = instant_remote_process([
                "docker stats --no-stream --format '{{json .}}'; echo '{$split}'; "
                ."docker ps -a --no-trunc --format '{{.Names}}\t{{.Label \"coolify.resourceName\"}}\t{{.Label \"coolify.projectName\"}}'; echo '{$split}'; "
                ."docker system df -v --format '{{json .}}'",
            ], $this->server, false);
            $this->report = self::parse((string) $output);
        } catch (\Throwable $e) {
            handleError($e, $this);
        }
    }

    public function setSort(string $sort): void
    {
        $this->sort = in_array($sort, ['ram', 'disk', 'name'], true) ? $sort : 'ram';
    }

    /**
     * Turn the raw output of the three docker commands in load() into grouped rows and totals.
     */
    public static function parse(string $output): array
    {
        [$stats, $labels, $df] = array_pad(explode(self::SPLIT, $output, 3), 3, '');

        $ramByName = [];
        $ramTotal = 0;
        foreach (format_docker_command_output_to_json($stats) as $row) {
            [$used, $limit] = array_pad(explode('/', (string) data_get($row, 'MemUsage')), 2, '');
            $ramByName[(string) data_get($row, 'Name')] = self::toBytes($used);
            $ramTotal = max($ramTotal, self::toBytes($limit));
        }

        $labelsByName = [];
        foreach (preg_split('/\r?\n/', trim($labels)) as $line) {
            $parts = explode("\t", $line);
            if (($parts[0] ?? '') !== '') {
                $labelsByName[$parts[0]] = ['resource' => $parts[1] ?? '', 'project' => $parts[2] ?? ''];
            }
        }

        $df = json_decode(trim($df), true) ?: [];

        $imageSizes = [];
        $unusedImages = 0;
        foreach ($df['Images'] ?? [] as $image) {
            $imageSizes[$image['Repository'].':'.$image['Tag']] = self::toBytes($image['Size'] ?? '');
            $imageSizes[$image['ID'] ?? ''] = self::toBytes($image['Size'] ?? '');
            if (($image['Containers'] ?? '') === '0') {
                $unusedImages += self::toBytes($image['UniqueSize'] ?? '');
            }
        }

        $volumeSizes = [];
        $unusedVolumes = ['count' => 0, 'bytes' => 0];
        foreach ($df['Volumes'] ?? [] as $volume) {
            $volumeSizes[$volume['Name']] = self::toBytes($volume['Size'] ?? '');
            if ((string) ($volume['Links'] ?? '') === '0') {
                $unusedVolumes['count']++;
                $unusedVolumes['bytes'] += $volumeSizes[$volume['Name']];
            }
        }

        $buildCache = collect($df['BuildCache'] ?? [])->sum(fn ($entry) => self::toBytes($entry['Size'] ?? ''));

        $groups = [];
        foreach ($df['Containers'] ?? [] as $container) {
            $name = ltrim((string) ($container['Names'] ?? ''), '/');
            $label = $labelsByName[$name] ?? ['resource' => '', 'project' => ''];
            $image = preg_replace('#^docker\.io/(library/)?#', '', (string) ($container['Image'] ?? ''));
            $key = $label['resource'] !== '' ? $label['resource'] : self::platformName($name, $image);

            $group = $groups[$key] ?? [
                'name' => $key,
                'project' => $label['project'],
                'platform' => $label['resource'] === '',
                'containers' => [],
                'running' => 0,
                'ram' => 0,
                'images' => [],
                'volumes' => [],
                'writable' => 0,
            ];
            $group['containers'][] = $name;
            $group['running'] += ($container['State'] ?? '') === 'running' ? 1 : 0;
            $group['ram'] += $ramByName[$name] ?? 0;
            $group['writable'] += self::toBytes($container['Size'] ?? '');
            if (isset($imageSizes[$image])) {
                $group['images'][$image] = $imageSizes[$image];
            }
            foreach (explode(',', (string) ($container['Mounts'] ?? '')) as $mount) {
                if (isset($volumeSizes[$mount])) {
                    $group['volumes'][$mount] = $volumeSizes[$mount];
                }
            }
            $groups[$key] = $group;
        }

        $rows = collect($groups)->map(function (array $group) {
            $group['image_bytes'] = array_sum($group['images']);
            $group['volume_bytes'] = array_sum($group['volumes']);
            $group['volume_count'] = count($group['volumes']);
            $group['disk'] = $group['image_bytes'] + $group['volume_bytes'] + $group['writable'];
            unset($group['images'], $group['volumes']);

            return $group;
        })->values()->all();

        return [
            'rows' => $rows,
            'ram_used' => array_sum($ramByName),
            'ram_total' => $ramTotal,
            'build_cache' => $buildCache,
            'unused_images' => $unusedImages,
            'unused_volumes' => $unusedVolumes,
        ];
    }

    /**
     * Docker prints sizes as "479kB", "2.54GB" (base 1000) and "39.7MiB" (base 1024).
     */
    public static function toBytes(string $size): int
    {
        if (! preg_match('/^([\d.]+)\s*([kKMGTP]?)(i?)B$/', trim($size), $m)) {
            return 0;
        }
        $power = $m[2] === '' ? 0 : strpos('KMGTP', strtoupper($m[2])) + 1;

        return (int) round((float) $m[1] * ($m[3] === 'i' ? 1024 : 1000) ** $power);
    }

    private static function platformName(string $container, string $image): string
    {
        if (isset(self::PLATFORM_NAMES[$container])) {
            return self::PLATFORM_NAMES[$container];
        }
        if (str_contains($image, 'coolify-helper')) {
            return 'Build helper';
        }
        if (str_starts_with($container, 'coolify-')) {
            return str(substr($container, 8))->replace('-', ' ')->ucfirst()->value();
        }

        return $container;
    }

    public function render()
    {
        $rows = collect($this->report['rows'] ?? []);
        $rows = match ($this->sort) {
            'disk' => $rows->sortByDesc('disk'),
            'name' => $rows->sortBy(fn ($row) => strtolower($row['name'])),
            default => $rows->sortByDesc('ram'),
        };

        return view('livewire.server.resource-usage', ['rows' => $rows->values()]);
    }
}
