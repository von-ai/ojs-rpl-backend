function enhanceNativeSelects() {
    document.querySelectorAll('select:not([multiple])').forEach(select => {
        if (select.closest('.custom-dropdown-container') || select.hidden || select.classList.contains('sr-only') || select.classList.contains('hidden')) return;
        const wrapper = document.createElement('div');
        wrapper.className = 'relative custom-dropdown-container w-full';
        wrapper.dataset.nativeDropdown = '';
        wrapper.dataset.dropdown = select.name || select.id || 'Pilih opsi';
        select.before(wrapper);
        wrapper.append(select);
        select.classList.add('custom-dropdown-native');
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'custom-dropdown-btn w-full text-xs sm:text-sm bg-gray-50/90 hover:bg-gray-100/80 border border-gray-300 hover:border-gray-400 rounded-md px-3 py-2.5 text-gray-700 font-medium flex items-center justify-between gap-2 shadow-2xs transition cursor-pointer focus:ring-2 focus:ring-brand-maroon/20 focus:border-brand-maroon';
        button.setAttribute('aria-haspopup', 'listbox');
        button.setAttribute('aria-expanded', 'false');
        const label = document.createElement('span');
        label.className = 'custom-dropdown-label truncate';
        button.append(label);
        const arrow = document.createElement('span');
        arrow.className = 'custom-dropdown-chevron text-gray-400 transition-transform';
        arrow.textContent = '⌄';
        arrow.setAttribute('aria-hidden', 'true');
        button.append(arrow);
        wrapper.append(button);
        const panel = document.createElement('div');
        panel.className = 'custom-dropdown-panel invisible opacity-0 scale-95 pointer-events-none transition-all absolute left-0 top-full mt-1.5 min-w-full max-h-60 overflow-y-auto bg-white rounded-md border border-gray-200 shadow-lg p-1 z-50';
        for (const option of select.options) {
            const item = document.createElement('div');
            item.className = 'custom-dropdown-item px-2.5 py-1.5 text-xs sm:text-sm rounded cursor-pointer text-gray-700 hover:bg-gray-50';
            item.dataset.value = option.value;
            item.dataset.label = option.label;
            item.textContent = option.label;
            item.setAttribute('role', 'option');
            item.setAttribute('aria-disabled', String(option.disabled || option.parentElement.disabled === true));
            panel.append(item);
        }
        wrapper.append(panel);
    });
}

function positionDropdownPanel(container, button, panel) {
    if (!button || !panel) return;

    panel.style.top = '';
    panel.style.bottom = '';
    panel.style.maxHeight = '';

    const btnRect = button.getBoundingClientRect();
    const viewportHeight = window.innerHeight;

    const modalDialog = button.closest('[role="dialog"], .modal, [id^="modal-"], .modal-dialog');
    const modalCard = modalDialog ? (modalDialog.querySelector('.relative.bg-white, [class*="rounded-xl"], [class*="rounded-2xl"]') || modalDialog) : null;

    let boundaryTop = 8;
    let boundaryBottom = viewportHeight - 8;

    if (modalCard) {
        const cardRect = modalCard.getBoundingClientRect();
        const cardStyle = window.getComputedStyle(modalCard);
        if (cardStyle.overflow === 'hidden' || cardStyle.overflowY === 'hidden') {
            boundaryTop = Math.max(8, cardRect.top + 8);
            boundaryBottom = Math.min(viewportHeight - 8, cardRect.bottom - 8);
        }
    }

    const spaceBelow = boundaryBottom - btnRect.bottom;
    const spaceAbove = btnRect.top - boundaryTop;
    const preferredHeight = 240;

    const shouldDropUp = spaceBelow < 180 && spaceAbove > spaceBelow;

    if (shouldDropUp) {
        panel.classList.add('custom-dropdown-panel-up');
        panel.classList.remove('custom-dropdown-panel-down');
        panel.style.top = 'auto';
        panel.style.bottom = 'calc(100% + 5px)';
        const maxH = Math.max(120, Math.min(preferredHeight, spaceAbove - 10));
        panel.style.maxHeight = `${maxH}px`;
    } else {
        panel.classList.add('custom-dropdown-panel-down');
        panel.classList.remove('custom-dropdown-panel-up');
        panel.style.top = 'calc(100% + 5px)';
        panel.style.bottom = 'auto';
        const maxH = Math.max(120, Math.min(preferredHeight, spaceBelow - 10));
        panel.style.maxHeight = `${maxH}px`;
    }

    container.classList.add('is-open');
    container.style.zIndex = '60';
}

/** Shared dropdown behavior for every portal. Native selects remain usable without JavaScript. */
function closeAllCustomDropdowns({ restoreFocus = false } = {}) {
    document.querySelectorAll('.custom-dropdown-container').forEach(container => {
        const button = container.querySelector('.custom-dropdown-btn');
        const panel = container.querySelector('.custom-dropdown-panel');
        if (!panel || !button) return;
        const wasOpen = button.getAttribute('aria-expanded') === 'true';
        panel.classList.add('invisible', 'opacity-0', 'scale-95', 'pointer-events-none');
        panel.classList.remove('visible', 'opacity-100', 'scale-100', 'pointer-events-auto');
        button.setAttribute('aria-expanded', 'false');
        container.querySelector('.custom-dropdown-chevron')?.classList.remove('rotate-180');
        container.classList.remove('is-open');
        container.style.zIndex = '';
        if (wasOpen && restoreFocus) button.focus();
    });
}

function initCustomDropdowns() {
    enhanceNativeSelects();
    document.querySelectorAll('.custom-dropdown-container:not([data-dropdown-initialized])').forEach(container => {
        const button = container.querySelector('.custom-dropdown-btn');
        const panel = container.querySelector('.custom-dropdown-panel');
        const label = container.querySelector('.custom-dropdown-label');
        const select = container.querySelector('select');
        if (!button || !panel) return;
        container.dataset.dropdownInitialized = 'true';
        const listId = panel.id || `sirida-listbox-${document.querySelectorAll('[data-dropdown-initialized]').length}`;
        panel.id = listId;
        panel.setAttribute('role', 'listbox');
        button.setAttribute('aria-controls', listId);
        const items = [...panel.querySelectorAll('.custom-dropdown-item')];
        const enabledItems = () => items.filter(item => item.getAttribute('aria-disabled') !== 'true' && !item.hidden);
        const isOpen = () => button.getAttribute('aria-expanded') === 'true';
        const fieldLabel = select?.id && [...document.querySelectorAll('label[for]')].find(el => el.htmlFor === select.id);
        const baseName = button.getAttribute('aria-label') || (fieldLabel ? fieldLabel.textContent.trim() : '') || container.dataset.dropdown || 'Pilih opsi';
        // Nama aksesibel memuat teks yang terlihat (WCAG 2.5.3 Label in Name).
        const syncName = () => button.setAttribute('aria-label', label && label.textContent.trim() ? `${label.textContent.trim()}: ${baseName}` : baseName);
        syncName();
        if (select) { select.tabIndex = -1; select.setAttribute('aria-hidden', 'true'); }
        const sync = () => {
            if (!select) return;
            const option = select.selectedOptions[0];
            if (label) label.textContent = option?.textContent.trim() || container.dataset.placeholder || 'Pilih opsi...';
            syncName();
            button.disabled = select.disabled;
            button.setAttribute('aria-required', String(select.required));
            items.forEach(item => {
                const selected = item.dataset.value === select.value;
                item.setAttribute('aria-selected', String(selected));
                item.classList.toggle('bg-brand-maroon-light', selected);
                item.classList.toggle('text-brand-maroon', selected);
                item.classList.toggle('font-semibold', selected);
                item.classList.toggle('text-gray-700', !selected);
                item.querySelector('.custom-dropdown-check')?.classList.toggle('hidden', !selected);
            });
        };
        const open = (last = false) => {
            if (button.disabled) return;
            closeAllCustomDropdowns();
            positionDropdownPanel(container, button, panel);
            panel.classList.remove('invisible', 'opacity-0', 'scale-95', 'pointer-events-none');
            panel.classList.add('visible', 'opacity-100', 'scale-100', 'pointer-events-auto');
            button.setAttribute('aria-expanded', 'true');
            container.querySelector('.custom-dropdown-chevron')?.classList.add('rotate-180');
            const candidates = enabledItems();
            const activeItem = (last ? candidates.at(-1) : candidates.find(item => item.getAttribute('aria-selected') === 'true') || candidates[0]);
            if (activeItem) {
                activeItem.focus();
                activeItem.scrollIntoView({ block: 'nearest' });
            }
        };
        const choose = item => {
            if (item.getAttribute('aria-disabled') === 'true') return;
            if (select) {
                select.value = item.dataset.value;
                select.dispatchEvent(new Event('input', { bubbles: true }));
                select.dispatchEvent(new Event('change', { bubbles: true }));
                sync();
            } else if (label) {
                label.textContent = item.dataset.label || item.textContent.trim();
            }
            container.dataset.value = item.dataset.value;
            items.forEach(option => {
                const chosen = option === item;
                option.setAttribute('aria-selected', String(chosen));
                option.classList.toggle('bg-brand-maroon-light', chosen);
                option.classList.toggle('text-brand-maroon', chosen);
                option.classList.toggle('font-semibold', chosen);
                option.querySelector('.custom-dropdown-check')?.classList.toggle('hidden', !chosen);
            });
            container.dispatchEvent(new CustomEvent('dropdown:change', { bubbles: true, detail: { value: item.dataset.value } }));
            closeAllCustomDropdowns();
            button.focus();
            if (container.dataset.autoSubmit === 'true' && !select?.hasAttribute('onchange')) container.closest('form')?.requestSubmit();
        };
        button.addEventListener('click', event => {
            event.stopPropagation();
            if (isOpen()) closeAllCustomDropdowns(); else open();
        });
        button.addEventListener('keydown', event => {
            if (['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) {
                event.preventDefault();
                open(['ArrowUp', 'End'].includes(event.key));
            }
        });
        items.forEach(item => {
            item.tabIndex = -1;
            item.addEventListener('click', event => { event.stopPropagation(); choose(item); });
            item.addEventListener('keydown', event => {
                const candidates = enabledItems();
                let index = candidates.indexOf(item);
                if (event.key === 'ArrowDown') index = (index + 1) % candidates.length;
                else if (event.key === 'ArrowUp') index = (index - 1 + candidates.length) % candidates.length;
                else if (event.key === 'Home') index = 0;
                else if (event.key === 'End') index = candidates.length - 1;
                else if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); choose(item); return; }
                else if (event.key === 'Escape') { event.preventDefault(); closeAllCustomDropdowns({ restoreFocus: true }); return; }
                else if (event.key === 'Tab') { closeAllCustomDropdowns(); return; }
                else if (event.key.length === 1 && !event.ctrlKey && !event.metaKey) {
                    const ordered = [...candidates.slice(index + 1), ...candidates.slice(0, index + 1)];
                    const found = ordered.find(el => (el.dataset.label || el.textContent).trim().toLocaleLowerCase().startsWith(event.key.toLocaleLowerCase()));
                    if (found) { event.preventDefault(); found.focus(); }
                    return;
                } else return;
                event.preventDefault();
                candidates[index]?.focus();
            });
        });
        if (select) new MutationObserver(sync).observe(select, { attributes: true, attributeFilter: ['disabled', 'required'] });
        select?.addEventListener('change', sync);
        select?.addEventListener('focus', () => button.focus());
        select?.addEventListener('invalid', event => {
            event.preventDefault();
            button.setAttribute('aria-invalid', 'true');
            button.focus();
        });
        select?.addEventListener('change', () => button.removeAttribute('aria-invalid'));
        container.closest('form')?.addEventListener('reset', () => setTimeout(sync, 0));
        sync();
    });
}

document.addEventListener('click', event => {
    if (!event.target.closest('.custom-dropdown-container')) closeAllCustomDropdowns();
});
document.addEventListener('focusin', event => {
    if (!event.target.closest('.custom-dropdown-container')) closeAllCustomDropdowns();
});
document.addEventListener('keydown', event => {
    if (event.key === 'Escape') closeAllCustomDropdowns({ restoreFocus: true });
});
document.addEventListener('scroll', event => {
    const openContainer = document.querySelector('.custom-dropdown-container.is-open');
    if (!openContainer) return;
    const panel = openContainer.querySelector('.custom-dropdown-panel');
    if (panel && (event.target === panel || panel.contains(event.target))) return;
    const btn = openContainer.querySelector('.custom-dropdown-btn');
    if (btn && panel) positionDropdownPanel(openContainer, btn, panel);
}, true);
window.addEventListener('resize', () => {
    const openContainer = document.querySelector('.custom-dropdown-container.is-open');
    if (!openContainer) return;
    const btn = openContainer.querySelector('.custom-dropdown-btn');
    const panel = openContainer.querySelector('.custom-dropdown-panel');
    if (btn && panel) positionDropdownPanel(openContainer, btn, panel);
});
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => {
        initCustomDropdowns();
        initSidebarCollapse();
        initMobileNavigation();
    });
} else {
    initCustomDropdowns();
    initSidebarCollapse();
    initMobileNavigation();
}
window.initCustomDropdowns = initCustomDropdowns;
window.closeAllCustomDropdowns = closeAllCustomDropdowns;
window.initSidebarCollapse = initSidebarCollapse;
window.initMobileNavigation = initMobileNavigation;

function initSidebarCollapse() {
    if (window.__siridaSidebarInitialized) {
        return;
    }
    const sidebar = document.querySelector('.portal-sidebar') || document.querySelector('aside[id$="-sidebar"]');
    if (!sidebar) {
        return;
    }
    window.__siridaSidebarInitialized = true;

    const backdrop = document.getElementById('sidebar-backdrop');
    const openBtn = document.getElementById('open-sidebar-btn');
    const closeBtn = document.getElementById('close-sidebar-btn');
    const collapseBtn = document.getElementById('sidebar-collapse-toggle-btn');
    const iconLeft = document.getElementById('collapse-icon-left');
    const iconRight = document.getElementById('collapse-icon-right');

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
}

function initMobileNavigation() {
    if (typeof window.toggleMobileNav === 'function' || window.__siridaMobileNavInitialized) {
        return;
    }
    window.__siridaMobileNavInitialized = true;

    function openDrawer() {
        drawer.classList.remove('translate-x-full');
        drawer.classList.add('translate-x-0');
        backdrop.classList.remove('opacity-0', 'pointer-events-none');
        backdrop.classList.add('opacity-100', 'pointer-events-auto');
        toggleBtn.setAttribute('aria-expanded', 'true');
        drawer.setAttribute('aria-hidden', 'false');
        document.body.classList.add('overflow-hidden');
        closeBtn?.focus();
    }

    function closeDrawer() {
        drawer.classList.add('translate-x-full');
        drawer.classList.remove('translate-x-0');
        backdrop.classList.add('opacity-0', 'pointer-events-none');
        backdrop.classList.remove('opacity-100', 'pointer-events-auto');
        toggleBtn.setAttribute('aria-expanded', 'false');
        drawer.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('overflow-hidden');
    }

    toggleBtn.addEventListener('click', function (e) {
        e.stopPropagation();
        const isOpen = toggleBtn.getAttribute('aria-expanded') === 'true';
        if (isOpen) {
            closeDrawer();
        } else {
            openDrawer();
        }
    });

    closeBtn?.addEventListener('click', closeDrawer);
    backdrop?.addEventListener('click', closeDrawer);

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && toggleBtn.getAttribute('aria-expanded') === 'true') {
            closeDrawer();
            toggleBtn.focus();
        }
    });

    window.addEventListener('resize', function () {
        if (window.innerWidth >= 1024 && toggleBtn.getAttribute('aria-expanded') === 'true') {
            closeDrawer();
        }
    });

    drawer.querySelectorAll('a').forEach(function (link) {
        link.addEventListener('click', function () {
            closeDrawer();
        });
    });
}

// Pastikan halaman admin/portal tidak menampilkan data basi dari bfcache saat tombol Back/Forward ditekan
window.addEventListener('pageshow', function (event) {
    if (event.persisted && /^\/(sysadmin|journalmanager|eic|section-editor|reviewer|copyeditor|layouteditor|proofreader|author|dashboard)(\/|$)/.test(window.location.pathname)) {
        window.location.reload();
    }
});

// Pengatur Ukuran Teks Ramah Pengguna Senior (Normal / Besar / Sangat Besar)
(function initTextScaleControls() {
    if (window.__siridaTextScaleInitialized) return;
    window.__siridaTextScaleInitialized = true;

    const STORAGE_KEY = 'sirida_text_scale';
    const SCALES = ['normal', 'lg', 'xl'];

    function applyScale(scale) {
        const valid = SCALES.includes(scale) ? scale : 'normal';
        const root = document.documentElement;
        root.classList.remove('text-scale-lg', 'text-scale-xl');
        if (valid === 'lg') {
            root.classList.add('text-scale-lg');
            root.style.fontSize = '112.5%';
        } else if (valid === 'xl') {
            root.classList.add('text-scale-xl');
            root.style.fontSize = '125%';
        } else {
            root.style.fontSize = '';
        }

        try {
            localStorage.setItem(STORAGE_KEY, valid);
        } catch (e) {}

        document.querySelectorAll('[data-text-scale-btn]').forEach((btn) => {
            const target = btn.getAttribute('data-text-scale-btn');
            if (target === 'cycle') {
                const label = valid === 'normal' ? 'A+' : (valid === 'lg' ? 'A++' : 'A');
                const title = valid === 'normal'
                    ? 'Perbesar ukuran teks (Besar)'
                    : (valid === 'lg' ? 'Perbesar ukuran teks (Sangat Besar)' : 'Kembalikan ukuran teks normal');
                btn.setAttribute('aria-label', `${label}: ${title}`);
                btn.setAttribute('title', title);
                btn.setAttribute('aria-pressed', valid !== 'normal' ? 'true' : 'false');
                const span = btn.querySelector('[data-text-scale-label]');
                if (span) span.textContent = label;
                btn.classList.toggle('bg-red-50', valid !== 'normal');
                btn.classList.toggle('text-brand-maroon', valid !== 'normal');
                btn.classList.toggle('border-brand-maroon/40', valid !== 'normal');
            } else {
                const isActive = target === valid;
                btn.setAttribute('aria-pressed', isActive ? 'true' : 'false');
                btn.classList.toggle('bg-brand-maroon', isActive);
                btn.classList.toggle('text-white', isActive);
                btn.classList.toggle('text-gray-700', !isActive);
            }
        });
    }

    function getSavedScale() {
        try {
            return localStorage.getItem(STORAGE_KEY) || 'normal';
        } catch (e) {
            return 'normal';
        }
    }

    window.siridaApplyTextScale = applyScale;
    applyScale(getSavedScale());

    document.addEventListener('DOMContentLoaded', function () {
        applyScale(getSavedScale());
    });

    document.addEventListener('click', function (e) {
        const btn = e.target.closest('[data-text-scale-btn]');
        if (!btn) return;
        const target = btn.getAttribute('data-text-scale-btn');
        if (target === 'cycle') {
            const current = getSavedScale();
            const next = SCALES[(SCALES.indexOf(current) + 1) % SCALES.length];
            applyScale(next);
        } else {
            applyScale(target);
        }
    });
})();
