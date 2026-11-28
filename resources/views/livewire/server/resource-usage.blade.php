<div>
    <x-application.settings-section id="server-resource-usage-section" title="Resource usage"
        helper="RAM and disk used by each resource. Disk counts its image, data volumes and container changes; folders mounted from the server are not counted."
        flush>
        @if ($report)
            <x-slot:badges>
                <x-status-badge :status="'RAM ' . formatBytes($report['ram_used'], 1) . ' of ' . formatBytes($report['ram_total'], 1)" type="neutral" />
            </x-slot:badges>
        @endif
        <x-slot:actions>
            <x-forms.button type="button" wire:click="load" wire:loading.attr="disabled" wire:target="load">
                <x-reicon name="refresh" class="size-3.5" />
                <span wire:loading.remove wire:target="load">{{ $report ? 'Refresh usage' : 'Load usage' }}</span>
                <span wire:loading wire:target="load">Reading…</span>
            </x-forms.button>
        </x-slot:actions>

        @if (! $report)
            <p class="p-4 text-xs text-neutral-500 dark:text-fg-dim" wire:loading.remove wire:target="load">
                Load usage to see which resources use RAM and storage. It takes a few seconds.
            </p>
            <div wire:loading wire:target="load" role="status" class="w-full">
                <span class="sr-only">Reading usage from the Docker daemon</span>
                <x-skeleton.table flush :rows="5" />
            </div>
        @else
            <div class="grid grid-cols-2 gap-px border-b border-neutral-200 bg-neutral-200 sm:grid-cols-4 dark:border-white/[0.08] dark:bg-white/[0.08]">
                @foreach ([
                    ['RAM in use', formatBytes($report['ram_used'], 1), 'of ' . formatBytes($report['ram_total'], 1)],
                    ['Build cache', formatBytes($report['build_cache'], 1), 'Safe to clear'],
                    ['Unused images', formatBytes($report['unused_images'], 1), 'No container uses them'],
                    ['Unused volumes', formatBytes($report['unused_volumes']['bytes'], 1), $report['unused_volumes']['count'] . ' volumes, may hold old data'],
                ] as [$label, $value, $hint])
                    <div class="bg-white p-3 dark:bg-base">
                        <p class="text-[11px] text-neutral-500 dark:text-fg-dim">{{ $label }}</p>
                        <p class="mt-0.5 text-sm font-semibold text-neutral-950 dark:text-fg">{{ $value }}</p>
                        <p class="text-[11px] text-neutral-500 dark:text-fg-faint">{{ $hint }}</p>
                    </div>
                @endforeach
            </div>

            <div class="overflow-x-auto" wire:loading.class="opacity-50" wire:target="load,setSort">
                <table class="w-full min-w-[640px] text-left text-[12px]">
                    <thead class="text-[11px] text-neutral-500 dark:text-fg-dim">
                        <tr class="border-b border-neutral-200 dark:border-white/[0.08]">
                            @foreach (['name' => 'Resource', 'ram' => 'RAM', 'disk' => 'Disk'] as $key => $label)
                                <th class="px-3 py-2 font-medium {{ $key === 'name' ? '' : 'text-right' }}">
                                    <button type="button" wire:click="setSort('{{ $key }}')"
                                        class="hover:text-neutral-950 dark:hover:text-fg {{ $sort === $key ? 'text-neutral-950 dark:text-fg' : '' }}">
                                        {{ $label }}{{ $sort === $key ? ($key === 'name' ? ' ↑' : ' ↓') : '' }}
                                    </button>
                                </th>
                            @endforeach
                            <th class="px-3 py-2 text-right font-medium">Image</th>
                            <th class="px-3 py-2 text-right font-medium">Volumes</th>
                            <th class="px-3 py-2 text-right font-medium">Changes</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr wire:key="usage-{{ md5($row['name']) }}"
                                class="border-b border-neutral-200 last:border-b-0 dark:border-white/[0.08]">
                                <td class="px-3 py-2">
                                    <p class="font-medium text-neutral-950 dark:text-fg">{{ $row['name'] }}</p>
                                    <p class="text-[11px] text-neutral-500 dark:text-fg-faint"
                                        title="{{ implode(', ', $row['containers']) }}">
                                        {{ $row['platform'] ? 'Platform' : ($row['project'] ?: 'No project') }}
                                        · {{ $row['running'] }}/{{ count($row['containers']) }} running
                                    </p>
                                </td>
                                <td class="px-3 py-2 text-right font-medium text-neutral-950 dark:text-fg">
                                    {{ $row['ram'] ? formatBytes($row['ram'], 1) : '—' }}
                                    @if ($report['ram_total'] && $row['ram'])
                                        <span class="block text-[11px] font-normal text-neutral-500 dark:text-fg-faint">
                                            {{ round($row['ram'] / $report['ram_total'] * 100, 1) }}%
                                        </span>
                                    @endif
                                </td>
                                <td class="px-3 py-2 text-right font-medium text-neutral-950 dark:text-fg">{{ formatBytes($row['disk'], 1) }}</td>
                                <td class="px-3 py-2 text-right text-neutral-600 dark:text-fg-dim">{{ formatBytes($row['image_bytes'], 1) }}</td>
                                <td class="px-3 py-2 text-right text-neutral-600 dark:text-fg-dim">
                                    {{ $row['volume_count'] ? formatBytes($row['volume_bytes'], 1) . ' (' . $row['volume_count'] . ')' : '—' }}
                                </td>
                                <td class="px-3 py-2 text-right text-neutral-600 dark:text-fg-dim">{{ formatBytes($row['writable'], 1) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-application.settings-section>
</div>
