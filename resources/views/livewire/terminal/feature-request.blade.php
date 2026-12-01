<div class="flex-1 min-h-0 flex flex-col"
     x-data
     x-init="$wire.pagePath = window.location.pathname + window.location.search; $wire.pageTitle = (document.title || '').replace(/\s*[|·–-]\s*.*$/, '').trim() || document.title">

  @php($TYPES = \Platform\Core\Livewire\Terminal\FeatureRequest::TYPES)
  @php($typeIcons = [
    'bug' => 'M12 12.75c1.148 0 2.278.08 3.383.237 1.037.146 1.866.966 1.866 2.013 0 3.728-2.35 6.75-5.25 6.75S6.75 18.728 6.75 15c0-1.047.83-1.867 1.866-2.013A24.2 24.2 0 0 1 12 12.75Zm0 0c2.883 0 5.647.508 8.207 1.44a23.9 23.9 0 0 1-1.152 6.06M12 12.75c-2.883 0-5.647.508-8.208 1.44.125 2.104.52 4.136 1.153 6.06M12 8.25a2.25 2.25 0 0 0-2.016 1.248m4.032 0A2.25 2.25 0 0 0 12 8.25',
    'change' => 'M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0 3.181 3.183a8.25 8.25 0 0 0 13.803-3.7M4.031 9.865a8.25 8.25 0 0 1 13.803-3.7l3.181 3.182m0-4.991v4.99',
    'ui' => 'M9 17.25v1.007a3 3 0 0 1-.879 2.122L7.5 21h9l-.621-.621A3 3 0 0 1 15 18.257V17.25m6-12V15a2.25 2.25 0 0 1-2.25 2.25H5.25A2.25 2.25 0 0 1 3 15V5.25m18 0A2.25 2.25 0 0 0 18.75 3H5.25A2.25 2.25 0 0 0 3 5.25m18 0V12a2.25 2.25 0 0 1-2.25 2.25H5.25A2.25 2.25 0 0 1 3 12V5.25',
    'idea' => 'M12 18v-5.25m0 0a6.01 6.01 0 0 0 1.5-.189m-1.5.189a6.01 6.01 0 0 1-1.5-.189m3.75 7.478a12.06 12.06 0 0 1-4.5 0m3.75 2.383a14.4 14.4 0 0 1-3 0M14.25 18v-.192c0-.983.658-1.823 1.508-2.316a7.5 7.5 0 1 0-7.517 0c.85.493 1.509 1.333 1.509 2.316V18',
  ])
  @php($selectedPackage = collect($packageOptions)->firstWhere('id', $packageId))

  @if(!$devAvailable)
    <div class="flex-1 flex items-center justify-center px-6">
      <p class="text-[11px] text-[var(--t-text-muted)] text-center">Das Dev-Modul ist nicht verfügbar.</p>
    </div>
  @else

    {{-- ══ Meta-Kopf: Package + Seite, dezent ══ --}}
    <div class="shrink-0 px-4 py-2.5 border-b border-[var(--t-border)]/60 space-y-1">
      <div class="flex items-center gap-1.5 text-[11px] min-w-0">
        <svg class="w-3.5 h-3.5 flex-shrink-0 text-[var(--t-text-muted)]" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m21 7.5-9-5.25L3 7.5m18 0-9 5.25m9-5.25v9l-9 5.25M3 7.5l9 5.25M3 7.5v9l9 5.25m0-9v9" /></svg>
        @if($selectedPackage && !$needsMapping)
          <span class="text-[var(--t-text)] font-medium truncate">{{ $selectedPackage['name'] }}</span>
          <button type="button" wire:click="changePackage" class="ml-auto text-[10px] text-[var(--t-text-muted)] hover:text-[var(--t-text)] transition">ändern</button>
        @else
          <span class="text-[var(--t-text-muted)] truncate">Kein Package zugeordnet</span>
        @endif
      </div>
      @if($pageTitle || $pagePath)
        <div class="flex items-center gap-1.5 text-[10px] text-[var(--t-text-muted)] min-w-0">
          <svg class="w-3 h-3 flex-shrink-0 opacity-70" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 12.75V12A2.25 2.25 0 0 1 4.5 9.75h15A2.25 2.25 0 0 1 21.75 12v.75m-8.69-6.44-2.12-2.12a1.5 1.5 0 0 0-1.061-.44H4.5A2.25 2.25 0 0 0 2.25 6v12a2.25 2.25 0 0 0 2.25 2.25h15A2.25 2.25 0 0 0 21.75 18V9a2.25 2.25 0 0 0-2.25-2.25h-5.379a1.5 1.5 0 0 1-1.06-.44Z" /></svg>
          <span class="truncate" title="{{ $pagePath }}">{{ $pageTitle ?: $pagePath }}</span>
        </div>
      @endif
    </div>

    {{-- ══ Package noch zuzuordnen ══ --}}
    @if($needsMapping)
      <div class="flex-1 min-h-0 overflow-y-auto px-4 py-4">
        <h4 class="text-[11px] font-semibold text-[var(--t-text)] mb-1">Package für dieses Modul</h4>
        <p class="text-[11px] text-[var(--t-text-muted)] mb-3">
          Modul <span class="text-[var(--t-text)] font-medium">{{ $moduleKey }}</span> ist noch keinem Dev-Package zugeordnet. Einmal wählen — wird gemerkt.
        </p>
        @if(empty($packageOptions))
          <p class="text-[11px] text-[var(--t-text-muted)]">Keine Dev-Packages in diesem Team. Erst eins im Dev-Modul anlegen.</p>
        @else
          <div class="flex flex-wrap gap-1.5">
            @foreach($packageOptions as $opt)
              <button type="button" wire:click="chooseAndMap({{ $opt['id'] }})"
                      class="inline-flex items-center px-2.5 py-1.5 rounded-lg text-[11px] font-medium border border-[var(--t-border)]/50 text-[var(--t-text)] hover:border-[var(--t-accent)]/50 hover:bg-[var(--t-accent)]/[0.06] transition">
                {{ $opt['name'] }}
              </button>
            @endforeach
          </div>
        @endif
      </div>

    {{-- ══ Verlauf (Startansicht) ══ --}}
    @elseif(!$composing)
      @php($stateStyles = ['inbox' => 'text-[var(--t-text-muted)] bg-[var(--t-glass-surface)]', 'building' => 'text-amber-500 bg-amber-400/15', 'waiting' => 'text-sky-500 bg-sky-400/15', 'done' => 'text-emerald-500 bg-emerald-400/15'])
      <div class="flex-1 min-h-0 overflow-y-auto px-4 py-3 space-y-1.5">
        @forelse($recent as $r)
          <div class="rounded-lg border border-[var(--t-border)]/40 px-3 py-2">
            <div class="flex items-center gap-1.5">
              @if($r['type'] ?? null)
                <span class="text-[9px] font-semibold uppercase tracking-wide px-1.5 py-0.5 rounded bg-[var(--t-glass-surface)] text-[var(--t-text-muted)]">{{ $TYPES[$r['type']] ?? $r['type'] }}</span>
              @endif
              <span class="text-[11px] text-[var(--t-text)] font-medium truncate flex-1 min-w-0">{{ $r['title'] }}</span>
              <span class="text-[9px] font-semibold px-1.5 py-0.5 rounded-full flex-shrink-0 {{ $stateStyles[$r['state']] ?? $stateStyles['inbox'] }}">{{ $r['state_label'] }}</span>
            </div>
            @if(($r['state'] === 'done') && !empty($r['agent_summary']))
              <p class="mt-1 text-[10px] text-[var(--t-text-muted)] line-clamp-2">{{ $r['agent_summary'] }}</p>
            @elseif(($r['state'] === 'building') && !empty($r['agent_branch']))
              <p class="mt-1 text-[10px] text-[var(--t-text-muted)] font-mono truncate">{{ $r['agent_branch'] }}</p>
            @endif
          </div>
        @empty
          <p class="text-[11px] text-[var(--t-text-muted)] text-center py-8">Noch keine Wünsche für dieses Package.</p>
        @endforelse
      </div>
      <div class="shrink-0 px-4 py-3 border-t border-[var(--t-border)]/60">
        <button type="button" wire:click="startComposing"
                class="w-full flex items-center justify-center gap-1.5 px-3 py-2.5 rounded-lg text-[11px] font-semibold bg-[var(--t-accent)] text-white hover:opacity-90 transition">
          <svg class="w-4 h-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" /></svg>
          Neuer Wunsch
        </button>
      </div>

    {{-- ══ Formular ══ --}}
    @else
      <div class="flex-1 min-h-0 overflow-y-auto px-4 py-3.5 space-y-4">

        {{-- Zurück --}}
        <button type="button" wire:click="cancelComposing"
                class="flex items-center gap-1 text-[11px] text-[var(--t-text-muted)] hover:text-[var(--t-text)] transition -mt-0.5">
          <svg class="w-3.5 h-3.5" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5 8.25 12l7.5-7.5" /></svg>
          Verlauf
        </button>

        {{-- Art — Segmented --}}
        <div>
          <label class="block text-[10px] font-semibold uppercase tracking-wider text-[var(--t-text-muted)] mb-1.5">Art</label>
          <div class="grid grid-cols-4 gap-1 p-1 rounded-xl bg-[var(--t-glass-surface)]">
            @foreach($typeIcons as $value => $iconPath)
              @php($isActive = $type === $value)
              <button type="button" wire:click="$set('type', '{{ $value }}')"
                      class="flex flex-col items-center gap-1 px-1 py-2 rounded-lg text-[10px] font-medium transition {{ $isActive ? 'bg-[var(--t-surface)] text-[var(--t-accent)] shadow-sm' : 'text-[var(--t-text-muted)] hover:text-[var(--t-text)]' }}">
                <svg class="w-4 h-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="{{ $iconPath }}" /></svg>
                {{ $TYPES[$value] }}
              </button>
            @endforeach
          </div>
          @error('type')<p class="mt-1 text-[10px] text-red-400">{{ $message }}</p>@enderror
        </div>

        {{-- Markierte Bereiche --}}
        @if($markers !== [])
          <div>
            <label class="block text-[10px] font-semibold uppercase tracking-wider text-[var(--t-text-muted)] mb-1.5">
              Markierte Bereiche <span class="text-[var(--t-accent)]">{{ count($markers) }}</span>
            </label>
            <div class="space-y-1.5">
              @foreach($markers as $i => $m)
                <div class="group flex items-start gap-2 rounded-lg border border-[var(--t-accent)]/30 bg-[var(--t-accent)]/[0.05] px-2.5 py-1.5">
                  <svg class="w-3.5 h-3.5 flex-shrink-0 mt-0.5 text-[var(--t-accent)]" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M15 15 9 9m0 0 6-6m-6 6h12M9 9v12" /></svg>
                  <span class="min-w-0 flex-1 leading-snug">
                    <span class="text-[11px] text-[var(--t-text)] font-medium">{{ $m['label'] }}</span>
                    @if($m['text'])<span class="block truncate text-[10px] text-[var(--t-text-muted)]">„{{ $m['text'] }}"</span>@endif
                    @if(!empty($m['path']))<span class="block truncate text-[9px] text-[var(--t-text-muted)] opacity-70">{{ $m['path'] }}</span>@endif
                  </span>
                  <button type="button" wire:click="removeMarker({{ $i }})" class="flex-shrink-0 text-[var(--t-text-muted)] hover:text-red-400 transition" title="Entfernen">
                    <svg class="w-3.5 h-3.5" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" /></svg>
                  </button>
                </div>
              @endforeach
            </div>
          </div>
        @endif

        {{-- Titel --}}
        <div>
          <label class="block text-[10px] font-semibold uppercase tracking-wider text-[var(--t-text-muted)] mb-1.5">Titel</label>
          <input type="text" wire:model="title" placeholder="Was soll gebaut werden?"
                 class="w-full px-3 py-2 text-[12px] rounded-lg border border-[var(--t-border)]/50 bg-[var(--t-glass-surface)] text-[var(--t-text)] placeholder-[var(--t-text-muted)] focus:outline-none focus:ring-2 focus:ring-[var(--t-accent)]/40 focus:border-[var(--t-accent)]/50 transition" />
          @error('title')<p class="mt-1 text-[10px] text-red-400">{{ $message }}</p>@enderror
        </div>

        {{-- Beschreibung --}}
        <div>
          <label class="block text-[10px] font-semibold uppercase tracking-wider text-[var(--t-text-muted)] mb-1.5">Beschreibung <span class="font-normal normal-case tracking-normal opacity-60">optional</span></label>
          <textarea wire:model="description" rows="3" placeholder="Kontext, Ziel, Nutzen…"
                    class="w-full px-3 py-2 text-[11px] rounded-lg border border-[var(--t-border)]/50 bg-[var(--t-glass-surface)] text-[var(--t-text)] placeholder-[var(--t-text-muted)] focus:outline-none focus:ring-2 focus:ring-[var(--t-accent)]/40 focus:border-[var(--t-accent)]/50 transition resize-none"></textarea>
          @error('description')<p class="mt-1 text-[10px] text-red-400">{{ $message }}</p>@enderror
        </div>

        {{-- Priorität — Segmented --}}
        <div>
          <label class="block text-[10px] font-semibold uppercase tracking-wider text-[var(--t-text-muted)] mb-1.5">Priorität</label>
          <div class="grid grid-cols-3 gap-1 p-1 rounded-xl bg-[var(--t-glass-surface)]">
            @foreach(['low' => 'Niedrig', 'normal' => 'Normal', 'high' => 'Hoch'] as $value => $label)
              <button type="button" wire:click="$set('priority', '{{ $value }}')"
                      class="px-2 py-1.5 rounded-lg text-[11px] font-medium transition {{ $priority === $value ? 'bg-[var(--t-surface)] text-[var(--t-accent)] shadow-sm' : 'text-[var(--t-text-muted)] hover:text-[var(--t-text)]' }}">
                {{ $label }}
              </button>
            @endforeach
          </div>
        </div>

        {{-- Kontext anhängen --}}
        @if($contextType && $contextId)
          <label class="flex items-center gap-2 cursor-pointer select-none">
            <input type="checkbox" wire:model="attachContext"
                   class="rounded border-[var(--t-border)]/50 bg-[var(--t-glass-surface)] text-[var(--t-accent)] focus:ring-[var(--t-accent)]" />
            <span class="text-[11px] text-[var(--t-text-muted)]">
              Kontext anhängen{{ $contextSubject ? ' · ' . \Illuminate\Support\Str::limit($contextSubject, 36) : '' }}
            </span>
          </label>
        @endif
      </div>

      {{-- Footer: Absenden (sticky) --}}
      <div class="shrink-0 px-4 py-3 border-t border-[var(--t-border)]/60">
        <button type="button" wire:click="submit" wire:loading.attr="disabled" @disabled(empty($packageOptions))
                class="w-full flex items-center justify-center gap-1.5 px-3 py-2.5 rounded-lg text-[11px] font-semibold bg-[var(--t-accent)] text-white hover:opacity-90 transition disabled:opacity-40 disabled:cursor-not-allowed">
          <span wire:loading.remove wire:target="submit">{{ $TYPES[$type] ?? 'Wunsch' }} senden</span>
          <span wire:loading wire:target="submit">Senden…</span>
        </button>
      </div>
    @endif

  @endif
</div>
