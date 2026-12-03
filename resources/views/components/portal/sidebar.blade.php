@props([
    'id' => 'portal-sidebar',
    'roleLabel' => 'Portal Jurnal',
    'homeRoute' => url('/'),
    'guidelineUrl' => null,
    'guidelineLabel' => 'Pedoman Peran',
    'guidelineActive' => false,
    'guidelineTarget' => null,
])

<script>
    (function() {
        try {
            if (window.innerWidth >= 1024 && localStorage.getItem('sirida_portal_sidebar_collapsed') === '1') {
                document.documentElement.classList.add('sidebar-is-collapsed');
            }
        } catch (e) {}
    })();
</script>
<aside id="{{ $id }}" class="portal-sidebar fixed inset-y-0 left-0 z-40 w-60 bg-white border-r border-divider flex flex-col transition-all duration-300 -translate-x-full lg:translate-x-0 lg:static lg:h-full lg:shrink-0 select-none">
    <script>
        (function() {
            try {
                if (window.innerWidth >= 1024 && localStorage.getItem('sirida_portal_sidebar_collapsed') === '1') {
                    document.getElementById('{{ $id }}')?.classList.add('sidebar-collapsed');
                }
            } catch (e) {}
        })();
    </script>
    <!-- Header Brand & Tombol Kontrol -->
    <div class="h-14 px-4 flex items-center justify-between border-b border-divider shrink-0 sidebar-header">
        <!-- Logo & Nama Platform -->
        <a href="{{ $homeRoute }}" class="flex items-center gap-2.5 min-w-0 group sidebar-brand-link" title="{{ $roleLabel }} BRIDA Kota Makassar">
            <img src="{{ asset('images/brida-logo.png') }}" alt="Logo BRIDA Kota Makassar" class="w-8 h-8 object-contain shrink-0 sidebar-logo transition-transform duration-200 group-hover:scale-105">
            <div class="flex flex-col min-w-0 sidebar-brand-text text-left">
                <span class="text-xs font-bold text-brand-logo leading-tight truncate">BRIDA MAKASSAR</span>
                <span class="text-[11px] font-medium text-gray-500 leading-tight truncate">{{ $roleLabel }}</span>
            </div>
        </a>

        <!-- Desktop Minimize / Maximize Toggle Button -->
        <button id="sidebar-collapse-toggle-btn" type="button" class="sidebar-collapse-btn w-7 h-7 items-center justify-center rounded-lg text-gray-500 hover:text-gray-900 hover:bg-gray-100 border border-outline-variant bg-white focus:outline-hidden transition shrink-0 cursor-pointer shadow-2xs" title="Kecilkan Navigasi" aria-label="Kecilkan atau perluas navigasi">
            <svg id="collapse-icon-left" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 19l-7-7 7-7m8 14l-7-7 7-7" />
            </svg>
            <svg id="collapse-icon-right" class="w-4 h-4 hidden" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 5l7 7-7 7M5 5l7 7-7 7" />
            </svg>
        </button>

        <!-- Mobile Close Button -->
        <button id="close-sidebar-btn" type="button" class="lg:hidden ml-auto min-w-11 min-h-11 flex items-center justify-center rounded-lg text-gray-400 hover:text-gray-600 hover:bg-gray-100 focus:outline-hidden transition shrink-0 cursor-pointer" aria-label="Tutup navigasi">
            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
            </svg>
        </button>
    </div>

    <!-- Navigation Menu Items (Sesuai Peran) -->
    <nav class="flex-1 px-3 py-3 overflow-y-auto space-y-1 sidebar-scroll" aria-label="Navigasi Utama {{ $roleLabel }}">
        <x-portal.menu-section>Menu utama</x-portal.menu-section>

        {{ $slot }}
        <x-portal.menu-section>Referensi jurnal</x-portal.menu-section>
        @if($guidelineUrl)
            <a
                href="{{ $guidelineUrl }}"
                @if($guidelineTarget) target="{{ $guidelineTarget }}" rel="noopener noreferrer" @endif
                title="{{ $guidelineLabel }}"
                class="group flex items-center gap-3 px-3 py-2 text-[13px] font-medium rounded-lg transition duration-150 sidebar-nav-item {{ $guidelineActive ? 'bg-brand-maroon text-white font-semibold shadow-2xs' : 'text-gray-700 hover:text-gray-900 hover:bg-gray-100' }}"
            >
                <svg class="w-4 h-4 shrink-0 {{ $guidelineActive ? 'text-white' : 'text-gray-500 group-hover:text-gray-700' }}" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01" />
                </svg>
                <span class="truncate sidebar-label">{{ $guidelineLabel }}</span>
            </a>
        @endif

        <a
            href="{{ rtrim(config('app.url'), '/') . route('journal.issues.current', absolute: false) }}"
            target="_blank"
            rel="noopener noreferrer"
            title="Buka situs jurnal"
            class="group flex items-center justify-between px-3 py-2 text-[13px] font-medium text-gray-700 hover:text-gray-900 hover:bg-gray-100 rounded-lg transition duration-150 sidebar-nav-item"
        >
            <div class="flex items-center gap-3 min-w-0">
                <svg class="w-4 h-4 text-gray-500 group-hover:text-gray-700 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                </svg>
                <span class="truncate sidebar-label">Buka situs jurnal</span>
            </div>
        </a>

    </nav>

    <div class="p-3 border-t border-divider shrink-0 bg-gray-50/50 sidebar-footer">
        <a
            href="{{ route('orcid.show') }}"
            class="w-full group flex items-center gap-3 px-3 py-2 mb-1 text-xs font-medium text-gray-700 hover:text-gray-900 hover:bg-gray-100 rounded-lg transition duration-150 sidebar-nav-item"
        >
            <span class="inline-flex h-4 w-4 shrink-0 items-center justify-center rounded-full bg-[#a6ce39] text-[8px] font-bold text-white" aria-hidden="true">iD</span>
            <span class="truncate sidebar-label">Akun ORCID</span>
        </a>
        <form action="{{ route('logout') }}" method="POST" class="m-0">
            @csrf
            <button
                type="submit"
                title="Keluar dari akun"
                aria-label="Keluar dari akun"
                class="w-full group flex items-center gap-3 px-3 py-2 text-xs font-medium text-red-600 hover:text-red-700 hover:bg-red-50/80 rounded-lg transition duration-150 sidebar-nav-item cursor-pointer text-left"
            >
                <svg class="w-4 h-4 text-red-500 group-hover:text-red-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
                </svg>
                <span class="truncate sidebar-label">Keluar</span>
            </button>
        </form>
    </div>
</aside>

<!-- Mobile Overlay Backdrop -->
<div id="sidebar-backdrop" class="fixed inset-0 z-30 bg-gray-900/40 backdrop-blur-xs hidden lg:hidden transition-opacity"></div>

@once
<script>
    document.addEventListener('DOMContentLoaded', function () {
        if (window.__siridaSidebarInitialized) {
            return;
        }
        window.__siridaSidebarInitialized = true;

        const sidebar = document.querySelector('.portal-sidebar') || document.querySelector('aside[id$="-sidebar"]');
        const backdrop = document.getElementById('sidebar-backdrop');
        const openBtn = document.getElementById('open-sidebar-btn');
        const closeBtn = document.getElementById('close-sidebar-btn');
        const collapseBtn = document.getElementById('sidebar-collapse-toggle-btn');
        const iconLeft = document.getElementById('collapse-icon-left');
        const iconRight = document.getElementById('collapse-icon-right');

        if (!sidebar) {
            return;
        }

        const STORAGE_KEY = 'sirida_portal_sidebar_collapsed';

        function applyCollapseState(collapsed) {
            document.documentElement.classList.toggle('sidebar-is-collapsed', collapsed);
            if (collapsed) {
                sidebar.classList.add('sidebar-collapsed');
                iconLeft?.classList.add('hidden');
                iconRight?.classList.remove('hidden');
                if (collapseBtn) collapseBtn.setAttribute('title', 'Perluas Navigasi');
            } else {
                sidebar.classList.remove('sidebar-collapsed');
                iconLeft?.classList.remove('hidden');
                iconRight?.classList.add('hidden');
                if (collapseBtn) collapseBtn.setAttribute('title', 'Kecilkan Navigasi');
            }
        }

        if (window.innerWidth >= 1024 && localStorage.getItem(STORAGE_KEY) === '1') {
            applyCollapseState(true);
        }

        requestAnimationFrame(() => {
            requestAnimationFrame(() => {
                sidebar.classList.add('sidebar-ready');
            });
        });

        function toggleSidebarDesktop() {
            const nextState = !sidebar.classList.contains('sidebar-collapsed');
            applyCollapseState(nextState);
            localStorage.setItem(STORAGE_KEY, nextState ? '1' : '0');
        }

        collapseBtn?.addEventListener('click', toggleSidebarDesktop);

        function toggleMobileDrawer(open) {
            if (open) {
                sidebar.classList.remove('-translate-x-full');
                backdrop?.classList.remove('hidden');
            } else {
                sidebar.classList.add('-translate-x-full');
                backdrop?.classList.add('hidden');
            }
        }

        // Tombol drawer hanya untuk mobile (<1024px)
        openBtn?.addEventListener('click', function () {
            toggleMobileDrawer(true);
        });
        closeBtn?.addEventListener('click', function () {
            toggleMobileDrawer(false);
        });
        backdrop?.addEventListener('click', function () {
            toggleMobileDrawer(false);
        });
    });
</script>
@endonce
