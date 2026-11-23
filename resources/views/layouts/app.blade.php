@extends('layouts.base')
@section('body')
    @parent
    @if (isSubscribed() || !isCloud())
        <livewire:layout-popups />
    @endif
    <!-- Global search component - included once to prevent keyboard shortcut duplication -->
    <livewire:global-search />
    @auth
        <div x-data="{
            open: false,
            // New users start expanded.
            collapsed: localStorage.getItem('sidebarCollapsed') === 'true',
            pageWidth: localStorage.getItem('pageWidth') || 'centered',
            sidebarReady: false,
            init() {
                this.$nextTick(() => {
                    requestAnimationFrame(() => {
                        this.sidebarReady = true;
                    });
                });
                if (!window.__coolifyMarkScrolled) {
                    window.__coolifyMarkScrolled = () => {
                        document.documentElement.classList.toggle('is-scrolled', window.scrollY > 2);
                    };
                    window.addEventListener('scroll', window.__coolifyMarkScrolled, { passive: true });
                    document.addEventListener('livewire:navigated', () => requestAnimationFrame(window.__coolifyMarkScrolled));
                }
                window.__coolifyMarkScrolled();
            },
            toggleSidebar() {
                this.collapsed = !this.collapsed;
                localStorage.setItem('sidebarCollapsed', this.collapsed);
            }
        }" @open-global-search.window="open = false" @page-width-changed.window="pageWidth = $event.detail"
            :style="{ '--sidebar-w': collapsed ? 'var(--sidebar-collapsed-w)' : '14rem' }" x-cloak
            @class(['app-shell dark:text-inherit text-black', 'app-shell-canvas flex h-dvh flex-col' => $fullBleed ?? false])>
            {{-- ============ DESKTOP TOP BAR ============ --}}
            <header
                x-data="{ resourceActionsOpen: false }"
                {{-- Floating style: the resource actions are a separate panel at the top right.
                     Publish its width so the top bar panel stops before it. --}}
                x-init="new ResizeObserver(([entry]) => $el.style.setProperty('--resource-actions-w', entry.borderBoxSize[0].inlineSize + 'px')).observe($refs.resourceActions)"
                @resource-actions-toggled.window="resourceActionsOpen = $event.detail.open"
                :class="{ 'z-[1000]': resourceActionsOpen }"
                class="app-topbar hidden lg:flex fixed top-0 inset-x-0 z-50 h-12 items-center bg-white/90 dark:bg-[#0b0f0d]/90 backdrop-blur-md border-b border-black/[0.06] dark:border-white/[0.06] shadow-xs">
                {{-- Brand (width tracks sidebar) --}}
                <div class="app-topbar-brand flex items-center gap-2 h-full shrink-0 border-r border-black/[0.06] bg-[#fcfdfe] dark:border-white/[0.06] dark:bg-[#0d1310] transition-[width] duration-200"
                    :class="collapsed ? 'w-(--sidebar-collapsed-w) justify-center px-0 border-b' : 'w-56 px-4'">
                    <div class="flex items-baseline gap-1.5 min-w-0">
                        <a href="/" {{ wireNavigate() }} title="StandaloneCoders"
                            class="flex shrink-0 items-center gap-2 hover:opacity-80 transition-opacity">
                            <img src="/standalonecoders-mark.svg" alt="StandaloneCoders" class="size-6 shrink-0" />
                            {{-- Wordmark as text so it follows the light/dark scheme. --}}
                            <span x-show="!collapsed" class="text-[14px] tracking-tight text-black dark:text-white"><span class="font-extrabold">Standalone</span><span class="font-normal">Coders</span> <span class="font-normal text-emerald-600 dark:text-emerald-400 font-mono text-xs ml-0.5">Cloud</span></span>
                        </a>
                        <x-version x-show="!collapsed" title="v{{ config('constants.coolify.version') }}"
                            class="min-w-0 truncate !text-[10px] font-mono text-neutral-400 dark:text-fg-faint !opacity-100 hover:!opacity-100 dark:hover:text-fg hover:text-black" />
                    </div>
                </div>
                {{-- Collapse toggle + team switcher --}}
                <div
                    class="flex h-full items-center gap-2 min-w-0 flex-1 pl-3 pr-4">
                    <div class="relative flex min-w-0 flex-1 items-center">
                        <x-top-breadcrumb />
                        <div id="server-topbar-context" class="min-w-0"></div>
                        {{-- Dev Server-Timing HUD docks here, after the breadcrumb (local only; empty in production) --}}
                        <div id="server-timing-hud-slot" data-server-timing-hud-slot class="ml-2 hidden shrink-0 items-center"></div>
                    </div>
                    {{-- Page toolbars (the canvases) dock here on desktop. --}}
                    <div id="page-toolbar-slot" class="flex shrink-0 items-center empty:hidden"></div>
                    <div id="configuration-warning-hud-slot" class="relative shrink-0"></div>
                    @if (isInstanceAdmin() && !isCloud())
                        {{-- Update badge on the right: the sidebar-wide brand block is too narrow for it. --}}
                        <div class="shrink-0">
                            @persist('upgrade')
                                <livewire:custom-upgrade />
                            @endpersist
                        </div>
                    @endif
                    <livewire:deployments-indicator variant="topbar" />
                    {{-- Resource actions dock here on desktop. --}}
                    <div id="resource-action-hud-slot" x-ref="resourceActions" class="hidden shrink-0 items-center xl:flex"></div>
                </div>
            </header>

            {{-- ============ MOBILE SLIDE-OVER SIDEBAR (shadcn-style sheet) ============ --}}
            <div class="mobile-sidebar-sheet relative z-[1000] lg:hidden"
                x-on:keydown.escape.window="open = false"
                x-on:livewire:navigated.window="open = false">
                {{-- Scrim: fades in/out --}}
                <div class="fixed inset-0 bg-black/50" x-show="open" x-cloak x-on:click="open = false"
                    x-transition:enter="transition-opacity ease-out duration-300"
                    x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"
                    x-transition:leave="transition-opacity ease-in duration-200"
                    x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"></div>
                {{-- Panel: slides in from the right (iOS drawer curve), exits faster --}}
                <div class="fixed inset-y-0 right-0 flex" :class="!open && 'pointer-events-none'">
                    <div x-show="open" x-cloak x-trap.inert.noscroll="open"
                        role="dialog" aria-modal="true" aria-label="Navigation menu"
                        x-transition:enter="transform transition ease-[cubic-bezier(0.32,0.72,0,1)] duration-300"
                        x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0"
                        x-transition:leave="transform transition ease-in duration-200"
                        x-transition:leave-start="translate-x-0" x-transition:leave-end="translate-x-full"
                        class="relative flex h-full w-72 max-w-[85vw] min-w-0 flex-col overflow-hidden rounded-l-2xl border-l border-neutral-200 bg-white shadow-[-8px_0_30px_-6px_rgba(0,0,0,0.18)] dark:border-white/[0.12] dark:bg-panel dark:shadow-[-8px_0_30px_-4px_rgba(0,0,0,0.5)]">
                        <div data-mobile-sidebar-brand
                            class="flex h-12 shrink-0 items-center justify-between gap-1.5 border-b border-neutral-200 px-4 dark:border-white/[0.06]">
                            <div class="flex min-w-0 items-baseline gap-1.5">
                                <a href="/" {{ wireNavigate() }} title="{{ config('custom_build.product_name') }}"
                                    class="text-[15px] font-semibold tracking-tight text-black transition-opacity hover:opacity-80 dark:text-white">
                                    {{ config('custom_build.product_name') }}
                                </a>
                                <x-version class="!text-[10.5px] font-medium text-neutral-400 dark:text-fg-faint !opacity-100 hover:!opacity-100 hover:text-black dark:hover:text-fg" />
                            </div>
                            <button type="button" x-on:click="open = false" aria-label="Close menu"
                                class="-mr-1.5 flex size-8 shrink-0 items-center justify-center rounded-md text-neutral-500 transition-colors hover:bg-neutral-100 hover:text-black active:scale-95 dark:text-fg-dim dark:hover:bg-white/[0.06] dark:hover:text-fg">
                                <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke-width="1.75"
                                    stroke="currentColor" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        </div>
                        <div class="flex min-h-0 min-w-0 flex-1 flex-col overflow-y-auto pb-2 scrollbar">
                            <x-navbar />
                        </div>
                        {{-- Fork-only: Developer Info in mobile sidebar footer --}}
                        <div class="shrink-0 border-t border-neutral-200 px-4 py-2.5 text-xs text-neutral-500 dark:border-white/10 dark:text-fg-faint">
                            <span class="flex items-center gap-1.5 font-medium">
                                <span class="inline-block size-1.5 rounded-full bg-emerald-500 animate-pulse"></span>
                                <span>Dev: <a href="https://github.com/Roastcoder" target="_blank" rel="noopener" class="font-semibold text-black dark:text-white hover:underline underline-offset-2">@Roastcoder</a></span>
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            {{-- ============ DESKTOP SIDEBAR (below top bar) ============ --}}
            <div class="app-sidebar hidden lg:fixed lg:top-12 lg:bottom-0 lg:left-0 lg:z-40 lg:flex lg:flex-col min-w-0"
                :class="[collapsed ? 'lg:w-(--sidebar-collapsed-w)' : 'lg:w-56', sidebarReady ? 'transition-[width] duration-200' : '']">
                <div class="flex min-h-0 grow min-w-0 flex-col overflow-visible">
                    <x-navbar desktop />
                </div>
            </div>

            {{-- ============ MOBILE TOP BAR ============ --}}
            <div
                class="mobile-topbar sticky top-0 z-40 flex items-center justify-between px-4 py-2.5 gap-x-3 sm:px-6 lg:hidden bg-white/90 dark:bg-panel/90 backdrop-blur-md border-b border-neutral-200/60 dark:border-white/[0.06]">
                <div class="flex min-w-0 flex-1 items-center gap-2.5">
                    <a href="/"
                        class="flex size-8 shrink-0 items-center justify-center rounded-lg transition-opacity hover:opacity-80">
                        <img src="/standalonecoders-mark.svg" alt="StandaloneCoders" class="size-8" />
                    </a>
                    <div class="min-w-0" x-data="{ collapsed: false }">
                        <livewire:switch-team />
                    </div>
                </div>
                <div class="flex shrink-0 items-center gap-1">
                    {{-- Dev Server-Timing HUD docks here on <lg (desktop uses #server-timing-hud-slot) --}}
                    <div id="server-timing-hud-slot-mobile" data-server-timing-hud-slot
                        class="hidden shrink-0 items-center"></div>
                    <div id="configuration-warning-hud-slot-mobile" class="relative shrink-0"></div>
                    <livewire:deployments-indicator variant="mobile" />
                    @if (isInstanceAdmin() && !isCloud())
                        <livewire:custom-upgrade key="mobile-upgrade" />
                    @endif
                    <x-top-user-menu />
                </div>
            </div>

            {{-- ============ MAIN ============ --}}
            @if ($fullBleed ?? false)
                {{-- Full-bleed pages (canvases) fill the space between the top bar and the sidebar. --}}
                <main class="app-main app-main-full relative min-h-0 flex-1 bg-neutral-50 dark:bg-app pb-[calc(4rem+env(safe-area-inset-bottom))] lg:pb-0 lg:pt-12"
                    :class="[collapsed ? 'lg:ml-(--sidebar-collapsed-w)' : 'lg:ml-56', sidebarReady ? 'transition-[margin] duration-200' : '']">
                    <div class="relative h-full">
                        {{ $slot }}
                    </div>
                </main>
            @else
                <main
                    class="app-main min-h-screen bg-neutral-50 dark:bg-app px-4 pt-5 pb-[calc(5.5rem+env(safe-area-inset-bottom))] sm:px-8 lg:px-10 lg:pt-[calc(3rem+1.75rem)] lg:pb-10"
                    :class="[collapsed ? 'lg:ml-(--sidebar-collapsed-w)' : 'lg:ml-56', sidebarReady ? 'transition-[margin] duration-200' : '', pageWidth === 'centered' ? '' : 'app-main-wide']">
                    <div class="w-full" :class="pageWidth === 'centered' ? 'mx-auto max-w-[1400px]' : 'max-w-none'">
                        {{ $slot }}
                    </div>
                </main>
            @endif
            <x-mobile-tab-bar />
        </div>
    @endauth
@endsection
