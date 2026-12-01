{{-- resources/views/vendor/platform/layouts/app.blade.php --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="{{ csrf_token() }}">
  @if(config('broadcasting.default') === 'reverb')
  <meta name="reverb-key" content="{{ config('broadcasting.connections.reverb.key') }}">
  <meta name="reverb-host" content="{{ parse_url(config('app.url'), PHP_URL_HOST) }}">
  <meta name="reverb-port" content="443">
  @endif

  <title>{{ config('app.name', 'Platform') }}</title>

  {{-- Favicons --}}
  <link rel="icon" type="image/x-icon" href="/favicon/favicon.ico">
  <link rel="icon" type="image/png" sizes="16x16" href="/favicon/favicon-16x16.png">
  <link rel="icon" type="image/png" sizes="32x32" href="/favicon/favicon-32x32.png">
  <link rel="apple-touch-icon" sizes="180x180" href="/favicon/apple-touch-icon.png">
  <link rel="icon" type="image/png" sizes="192x192" href="/favicon/android-chrome-192x192.png">
  <link rel="icon" type="image/png" sizes="512x512" href="/favicon/android-chrome-512x512.png">
  <link rel="manifest" href="/favicon/site.webmanifest">

  {{-- UI Token & Utility CSS --}}
  <x-ui-styles />

  {{-- Feature-Modus: Markier-Cursor, Composer/Schalter ausgenommen --}}
  <style>
    body.feature-mode, body.feature-mode * { cursor: crosshair !important; }
    body.feature-mode [data-feature-ui], body.feature-mode [data-feature-ui] * { cursor: auto !important; }
    /* Markierte Bereiche bleiben umrahmt, bis gesendet oder entfernt */
    [data-feature-mark] { outline: 2px solid var(--nx-accent, #6366f1) !important; outline-offset: 2px; border-radius: 3px; }
  </style>

  {{-- optional: eigenes JS / Livewire --}}
  @vite(['resources/css/app.css', 'resources/js/app.js'])
  @livewireStyles

  <script src="https://unpkg.com/@wotz/livewire-sortablejs@1.0.0/dist/livewire-sortable.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/apexcharts"></script>
  <script src="/_platform/assets/platform-tiptap.iife.js?v={{ config('platform.tiptap_hash', '0') }}" defer></script>
  <script src="/_platform/assets/platform-workshop.iife.js?v={{ config('platform.workshop_hash', '0') }}" defer></script>
  @if(config('broadcasting.default') === 'reverb')
  <script src="/_platform/assets/platform-echo.iife.js?v={{ config('platform.echo_hash', '0') }}" defer></script>
  @endif
</head>

<body class="bg-[var(--ui-body-bg)] text-[var(--ui-body-color)] overflow-hidden">

  @auth
  @php
    $uiState = \Platform\Core\Models\UserUiPreference::where('user_id', auth()->id())->value('state') ?? new \stdClass();
    $uiModule = explode('.', request()->route()?->getName() ?? '')[0] ?: 'core';
  @endphp
  <script>
    window.__UI_PREFS__ = @json($uiState);
    window.__UI_MODULE__ = @json($uiModule);
    window.__UI_PREFS_URL__ = @json(route('platform.ui-preferences.update'));
  </script>
  <script>
    document.addEventListener('alpine:init', () => {
      const DEFAULTS = {
        main_sidebar: { collapsed: false, width: 288 },
        page_sidebar: { open: true, width: 320 },
        activity: { open: false, width: 320 },
        terminal: { open: false },
      };

      Alpine.store('ui', {
        state: (window.__UI_PREFS__ && typeof window.__UI_PREFS__ === 'object') ? window.__UI_PREFS__ : {},
        module: window.__UI_MODULE__ || 'core',
        _syncTimer: null,

        g(scope, field) {
          return this.state?.[scope]?.[field] ?? DEFAULTS[scope]?.[field];
        },
        gSet(scope, field, value) {
          if (!this.state[scope]) this.state[scope] = {};
          this.state[scope][field] = value;
          this._scheduleSync();
        },

        m(scope, field) {
          const mod = this.state?.modules?.[this.module];
          return mod?.[scope]?.[field] ?? DEFAULTS[scope]?.[field];
        },
        mSet(scope, field, value) {
          if (!this.state.modules) this.state.modules = {};
          if (!this.state.modules[this.module]) this.state.modules[this.module] = {};
          if (!this.state.modules[this.module][scope]) this.state.modules[this.module][scope] = {};
          this.state.modules[this.module][scope][field] = value;
          this._scheduleSync();
        },
        mToggle(scope, field) {
          this.mSet(scope, field, !this.m(scope, field));
        },

        _scheduleSync() {
          clearTimeout(this._syncTimer);
          this._syncTimer = setTimeout(() => this._sync(), 300);
        },
        _sync() {
          const token = document.querySelector('meta[name="csrf-token"]')?.content;
          fetch(window.__UI_PREFS_URL__, {
            method: 'PUT',
            credentials: 'same-origin',
            headers: {
              'Content-Type': 'application/json',
              'Accept': 'application/json',
              'X-CSRF-TOKEN': token || '',
              'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({ state: this.state }),
          }).catch(() => { /* silent — UI bleibt intakt */ });
        },
      });

      // ── Feature-Modus: Seite per Hover markieren und als Wunsch mitgeben ──
      const clearFeatureMarks = () => document.querySelectorAll('[data-feature-mark]').forEach(e => e.removeAttribute('data-feature-mark'));
      Alpine.store('feature', {
        active: false,
        hover: null, // { top, left, width, height, label }
        _seq: 0,
        toggle() { this.active ? this.stop() : this.start(); },
        start() { this.active = true; document.body.classList.add('feature-mode'); },
        stop() { this.active = false; this.hover = null; document.body.classList.remove('feature-mode'); clearFeatureMarks(); },

        // Lesbaren Selektor für ein Element bilden — bevorzugt stabile Anker.
        selectorFor(el) {
          if (!el || el === document.body) return 'body';
          const key = el.closest('[wire\\:key]');
          if (key && key.getAttribute('wire:key')) return '[wire:key="' + key.getAttribute('wire:key') + '"]';
          if (el.id) return '#' + el.id;
          const df = el.closest('[data-feature]');
          if (df) return '[data-feature="' + df.getAttribute('data-feature') + '"]';
          // Fallback: kurzer CSS-Pfad (max. 3 Ebenen)
          const parts = [];
          let node = el;
          for (let i = 0; node && node.nodeType === 1 && i < 3; i++) {
            let sel = node.tagName.toLowerCase();
            const cls = (node.className && typeof node.className === 'string')
              ? node.className.trim().split(/\s+/).filter(c => !c.startsWith('t-') && !c.includes('[')).slice(0, 2).join('.')
              : '';
            if (cls) sel += '.' + cls;
            parts.unshift(sel);
            node = node.parentElement;
          }
          return parts.join(' > ');
        },

        // Sprechende deutsche Rollenbezeichnung statt Tag-Name.
        roleFor(el) {
          if (!el) return 'Element';
          if (el.getAttribute?.('role') === 'button') return 'Schaltfläche';
          const map = {
            h1: 'Überschrift', h2: 'Überschrift', h3: 'Überschrift', h4: 'Überschrift', h5: 'Überschrift', h6: 'Überschrift',
            a: 'Link', button: 'Schaltfläche', img: 'Bild', svg: 'Icon',
            input: 'Eingabefeld', textarea: 'Textfeld', select: 'Auswahl',
            nav: 'Navigation', table: 'Tabelle', ul: 'Liste', ol: 'Liste', li: 'Listenpunkt',
            form: 'Formular', label: 'Beschriftung', p: 'Absatz',
          };
          return map[el.tagName.toLowerCase()] || (el.closest('[wire\\:key]') ? 'Bereich' : 'Element');
        },

        labelFor(el) {
          const aria = el.getAttribute?.('aria-label');
          if (aria) return aria.trim().slice(0, 60);
          return this.roleFor(el);
        },

        // Kontext-Pfad aus Eltern-Überschriften/aria-Labels — hilft dem Entwickler, die Stelle zu finden.
        breadcrumbFor(el) {
          const parts = [];
          let node = el.parentElement, hops = 0;
          while (node && node !== document.body && hops < 8 && parts.length < 3) {
            let label = node.getAttribute?.('aria-label')?.trim();
            if (!label) {
              const h = node.querySelector(':scope > h1, :scope > h2, :scope > h3, :scope > h4, :scope > header, :scope > legend');
              if (h) label = h.textContent.replace(/\s+/g, ' ').trim();
            }
            if (label && label.length <= 40 && !parts.includes(label)) parts.unshift(label);
            node = node.parentElement; hops++;
          }
          return parts.join(' › ');
        },

        capture(el) {
          if (!el) return;
          const id = 'fm' + (++this._seq);
          el.setAttribute('data-feature-mark', id); // bleibt umrahmt, bis gesendet/entfernt
          const text = (el.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 120);
          window.Livewire && window.Livewire.dispatch('feature-marker', { marker: {
            markId: id,
            selector: this.selectorFor(el),
            label: this.labelFor(el),
            path: this.breadcrumbFor(el),
            text,
          }});
        },
      });

      // Zeiger verfolgen + Klick abfangen, nur wenn der Modus an ist.
      const inFeatureUI = (el) => !!(el && el.closest && el.closest('[data-feature-ui]'));
      document.addEventListener('mousemove', (e) => {
        const s = Alpine.store('feature');
        if (!s.active) return;
        const el = document.elementFromPoint(e.clientX, e.clientY);
        if (!el || inFeatureUI(el)) { s.hover = null; return; }
        const r = el.getBoundingClientRect();
        s.hover = { top: r.top, left: r.left, width: r.width, height: r.height, label: s.labelFor(el) };
      }, true);
      document.addEventListener('click', (e) => {
        const s = Alpine.store('feature');
        if (!s.active) return;
        if (inFeatureUI(e.target)) return; // Klicks im Composer/Schalter normal lassen
        e.preventDefault(); e.stopPropagation();
        const el = document.elementFromPoint(e.clientX, e.clientY);
        s.capture(el);
      }, true);
      document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') { const s = Alpine.store('feature'); if (s.active) s.stop(); }
      });
      // Gesendet: Modus schließen und alle Umrahmungen weg. stop() räumt die Marks mit auf.
      window.addEventListener('feature-sent', () => Alpine.store('feature').stop());
      // Einzelnen Marker entfernt: nur dessen Umrahmung lösen.
      window.addEventListener('feature-unmark', (e) => {
        const id = e.detail?.id ?? (Array.isArray(e.detail) ? e.detail[0]?.id : undefined);
        if (id) document.querySelector('[data-feature-mark="' + id + '"]')?.removeAttribute('data-feature-mark');
      });
    });
  </script>
  @endauth

  {{-- Modals früh laden, damit sie Events empfangen können --}}
  @auth
    @livewire('core.modal-team')
    @livewire('core.modal-user')
    @livewire('core.modal-checkin')
    @livewire('core.modal-algedonic')
    @livewire('core.modal-pricing')
    @livewire('core.modal-modules')
    @livewire('core.modal-help')
  @endauth

  @php
    $currentModuleKey = explode('.', request()->route()?->getName())[0] ?? null;
    $class = $currentModuleKey 
        ? "\\Platform\\".str_replace('-', '', ucwords($currentModuleKey, '-'))."\\Livewire\\Sidebar"
        : null;
  @endphp

  <div class="flex h-screen w-full">
    <!-- Sidebar -->
    <x-ui-sidebar>
        @if($class && class_exists($class))
            @livewire($currentModuleKey.'.sidebar')
        @endif
    </x-ui-sidebar>

    <!-- Main Content -->
    <main class="flex-1 min-w-0 h-screen bg-white flex flex-col overflow-hidden">
      @livewire('core.terminal')
      <div class="flex-1 min-h-0 overflow-y-auto order-first">
        {{ $slot }}
      </div>
    </main>

    {{-- Kontext-Panel (rechts) — erscheint nur, wenn die Seite per page-context ein Modell meldet --}}
    @auth
      @livewire('core.context-panel')
    @endauth
  </div>
    
  {{-- ── Feature-Modus: Overlay (Highlight + Banner) + schwebender Composer ── --}}
  @auth
    {{-- x-data-Wrapper: ohne Alpine-Scope initialisiert Alpine das Teleport-Template nicht --}}
    <div x-data>
    <template x-teleport="body">
      <div x-data x-show="$store.feature.active" x-cloak>
        {{-- Hover-Highlight (klick-transparent) --}}
        <div class="fixed z-[90] pointer-events-none rounded transition-all duration-75 ease-out ring-2 ring-[color:var(--nx-accent,#6366f1)] bg-[color:var(--nx-accent,#6366f1)]/10"
             x-show="$store.feature.hover"
             :style="$store.feature.hover ? `top:${$store.feature.hover.top}px;left:${$store.feature.hover.left}px;width:${$store.feature.hover.width}px;height:${$store.feature.hover.height}px` : ''">
          <span class="absolute -top-5 left-0 px-1.5 py-0.5 rounded bg-[color:var(--nx-accent,#6366f1)] text-white text-[10px] font-medium whitespace-nowrap" x-text="$store.feature.hover?.label"></span>
        </div>

        {{-- Banner oben --}}
        <div data-feature-ui class="fixed top-2 left-1/2 -translate-x-1/2 z-[95] flex items-center gap-2 px-3 py-1.5 rounded-full bg-[color:var(--nx-accent,#6366f1)] text-white text-xs font-medium shadow-lg">
          <svg class="w-4 h-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M15 15 9 9m0 0 6-6m-6 6h12M9 9v12" /></svg>
          Feature-Modus — Bereich anklicken, um ihn mitzugeben
          <button type="button" @click="$store.feature.stop()" class="ml-1 hover:opacity-80" title="Beenden (Esc)">
            <svg class="w-4 h-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" /></svg>
          </button>
        </div>

        {{-- Schwebender Composer rechts unten --}}
        <div data-feature-ui @feature-sent.window="$store.feature.stop()"
             class="fixed bottom-4 right-4 z-[95] w-80 max-h-[70vh] flex flex-col rounded-xl border border-[color:var(--nx-line)] bg-[color:var(--nx-surface)] shadow-[var(--nx-shadow-pop)] overflow-hidden">
          <div class="flex items-center justify-between px-3 py-2 border-b border-[color:var(--nx-line)]">
            <span class="text-xs font-semibold text-[color:var(--nx-text)]">Feature</span>
            <button type="button" @click="$store.feature.stop()" class="text-[color:var(--nx-muted)] hover:text-[color:var(--nx-text)]" title="Schließen">
              <svg class="w-4 h-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" /></svg>
            </button>
          </div>
          <div class="flex-1 min-h-0 flex flex-col"
               style="--t-text:var(--nx-text);--t-text-muted:var(--nx-muted);--t-border:var(--nx-line);--t-accent:var(--nx-accent,#6366f1);--t-glass-surface:var(--nx-hover);--t-surface:var(--nx-surface)">
            <livewire:core.terminal.feature-request :floating="true" lazy wire:key="feature-floating" />
          </div>
        </div>
      </div>
    </template>
    </div>
  @endauth

  {{-- Presenter-Overlay: Echtzeit-Kommentare (Demo/Screencast), per Cache-Poll --}}
  @auth
      @livewire('core.presenter-overlay')
  @endauth

  <livewire:notifications.notices.index />
  @if(config('notifications.show_modal'))
      <livewire:notifications.notices.modal />
  @endif

  @livewireScripts

</body>
</html>