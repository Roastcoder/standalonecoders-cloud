<?php

use App\Livewire\Server\ResourceUsage;

it('converts docker sizes in both unit systems', function () {
    expect(ResourceUsage::toBytes('479kB'))->toBe(479000)
        ->and(ResourceUsage::toBytes('2.54GB'))->toBe(2540000000)
        ->and(ResourceUsage::toBytes(' 39.7MiB '))->toBe((int) round(39.7 * 1024 ** 2))
        ->and(ResourceUsage::toBytes('0B'))->toBe(0)
        ->and(ResourceUsage::toBytes('N/A'))->toBe(0);
});

it('groups containers by resource and totals ram and disk', function () {
    $split = '---SC-SPLIT---';
    $stats = implode("\n", [
        '{"Name":"app-x","MemUsage":"400MiB / 16GiB"}',
        '{"Name":"db-x","MemUsage":"100MiB / 16GiB"}',
        '{"Name":"coolify","MemUsage":"300MiB / 16GiB"}',
    ]);
    $labels = "app-x\tshop\tstore\ndb-x\tshop\tstore\ncoolify\t\t";
    $df = json_encode([
        'Images' => [
            ['ID' => 'sha256:a', 'Repository' => 'shop_app', 'Tag' => 'v1', 'Size' => '1GB', 'UniqueSize' => '1GB', 'Containers' => '1'],
            ['ID' => 'sha256:b', 'Repository' => 'postgres', 'Tag' => '17', 'Size' => '300MB', 'UniqueSize' => '300MB', 'Containers' => '1'],
            ['ID' => 'sha256:c', 'Repository' => 'old', 'Tag' => 'x', 'Size' => '500MB', 'UniqueSize' => '200MB', 'Containers' => '0'],
        ],
        'Containers' => [
            ['Names' => 'app-x', 'Image' => 'shop_app:v1', 'Size' => '1MB', 'State' => 'running', 'Mounts' => ''],
            ['Names' => 'db-x', 'Image' => 'docker.io/library/postgres:17', 'Size' => '2MB', 'State' => 'running', 'Mounts' => 'pgdata,/data/x'],
            ['Names' => 'coolify', 'Image' => 'panel:latest', 'Size' => '0B', 'State' => 'running', 'Mounts' => ''],
        ],
        'Volumes' => [
            ['Name' => 'pgdata', 'Size' => '5GB', 'Links' => 1],
            ['Name' => 'stale', 'Size' => '2GB', 'Links' => 0],
        ],
        'BuildCache' => [['Size' => '3GB'], ['Size' => '1GB']],
    ]);

    $report = ResourceUsage::parse("{$stats}\n{$split}\n{$labels}\n{$split}\n{$df}");
    $rows = collect($report['rows'])->keyBy('name');

    expect($rows->keys()->all())->toBe(['shop', 'Panel'])
        ->and($rows['shop']['ram'])->toBe(500 * 1024 ** 2)
        ->and($rows['shop']['project'])->toBe('store')
        ->and($rows['shop']['running'])->toBe(2)
        ->and($rows['shop']['image_bytes'])->toBe(1_300_000_000)
        ->and($rows['shop']['volume_bytes'])->toBe(5_000_000_000)
        ->and($rows['shop']['disk'])->toBe(1_300_000_000 + 5_000_000_000 + 3_000_000)
        ->and($rows['Panel']['platform'])->toBeTrue()
        ->and($report['ram_total'])->toBe(16 * 1024 ** 3)
        ->and($report['build_cache'])->toBe(4_000_000_000)
        ->and($report['unused_images'])->toBe(200_000_000)
        ->and($report['unused_volumes'])->toBe(['count' => 1, 'bytes' => 2_000_000_000]);
});
