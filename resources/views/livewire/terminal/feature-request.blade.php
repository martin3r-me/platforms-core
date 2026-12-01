<div class="flex-1 min-h-0 flex flex-col"
     x-data
     x-init="$wire.pagePath = window.location.pathname + window.location.search; $wire.pageTitle = (document.title || '').replace(/\s*[|·–-]\s*.*$/, '').trim() || document.title">
  <div class="flex-1 min-h-0 overflow-y-auto overscroll-contain">
    <div class="py-4 space-y-5 px-4">

      @if(!$devAvailable)
        <div class="py-8 text-center">
          <p class="text-xs text-[var(--t-text-muted)]">Das Dev-Modul ist nicht verfügbar.</p>
        </div>
      @else

        {{-- ── Target package: bound to the current module. No picker in the
             normal case; if the module isn't mapped yet, pick once — it's
             remembered. ── --}}
        @php($selectedPackage = collect($packageOptions)->firstWhere('id', $packageId))
        @if($selectedPackage && !$needsMapping)
          <div class="flex items-center gap-1.5 text-[11px] text-[var(--t-text-muted)]">
            <svg class="w-3.5 h-3.5 flex-shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m21 7.5-9-5.25L3 7.5m18 0-9 5.25m9-5.25v9l-9 5.25M3 7.5l9 5.25M3 7.5v9l9 5.25m0-9v9" /></svg>
            <span>Package: <span class="text-[var(--t-text)] font-medium">{{ $selectedPackage['name'] }}</span></span>
            @if($autoResolved)
              <span class="text-[10px] font-medium px-1.5 py-0.5 rounded-full bg-[var(--t-accent)]/15 text-[var(--t-accent)]">{{ $moduleKey ? 'Modul ' . $moduleKey : 'aktuell' }}</span>
            @endif
            <button type="button" wire:click="changePackage"
                    class="ml-auto text-[10px] text-[var(--t-text-muted)] hover:text-[var(--t-text)] underline decoration-dotted">
              ändern
            </button>
          </div>
        @elseif($needsMapping)
          <div>
            <h4 class="text-xs font-semibold text-[var(--t-text)] mb-1">Package für dieses Modul</h4>
            <p class="text-[11px] text-[var(--t-text-muted)] mb-2">
              Modul <span class="text-[var(--t-text)] font-medium">{{ $moduleKey }}</span> ist noch keinem Dev-Package zugeordnet. Einmal wählen — wird gemerkt.
            </p>
            @if(empty($packageOptions))
              <p class="text-[11px] text-[var(--t-text-muted)]">Keine Dev-Packages in diesem Team. Erst eins im Dev-Modul anlegen.</p>
            @else
              <div class="flex flex-wrap gap-1.5">
                @foreach($packageOptions as $opt)
                  <button type="button" wire:click="chooseAndMap({{ $opt['id'] }})"
                          class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-[11px] font-medium border border-[var(--t-border)]/40 text-[var(--t-text)] hover:bg-white/[0.06] transition">
                    {{ $opt['name'] }}
                  </button>
                @endforeach
              </div>
            @endif
          </div>
        @else
          {{-- No module context — plain one-off picker (not persisted). --}}
          <div>
            <h4 class="text-xs font-semibold text-[var(--t-text)] mb-2">Package</h4>
            @if(empty($packageOptions))
              <p class="text-[11px] text-[var(--t-text-muted)]">Keine Dev-Packages in diesem Team.</p>
            @else
              <select wire:model="packageId"
                      class="w-full px-3 py-1.5 text-[11px] border border-[var(--t-border)]/40 bg-[var(--t-glass-surface)] text-[var(--t-text)] rounded-md focus:outline-none focus:ring-1 focus:ring-[var(--t-accent)] focus:border-transparent">
                <option value="">Package wählen…</option>
                @foreach($packageOptions as $opt)
                  <option value="{{ $opt['id'] }}">{{ $opt['name'] }}</option>
                @endforeach
              </select>
              @error('packageId')<p class="mt-1 text-[10px] text-red-400">{{ $message }}</p>@enderror
            @endif
          </div>
        @endif

        {{-- ── Verlauf / Rücklauf ── --}}
        @if(!$composing)
          @php($stateStyles = ['inbox' => 'text-[var(--t-text-muted)] bg-white/[0.04]', 'building' => 'text-amber-300 bg-amber-400/15', 'waiting' => 'text-sky-300 bg-sky-400/15', 'done' => 'text-emerald-300 bg-emerald-400/15'])
          @php($typeLabels = \Platform\Core\Livewire\Terminal\FeatureRequest::TYPES)
          <div class="space-y-2">
            @forelse($recent as $r)
              <div class="rounded-md border border-[var(--t-border)]/30 bg-[var(--t-glass-surface)] px-2.5 py-2">
                <div class="flex items-center gap-1.5">
                  @if($r['type'] ?? null)
                    <span class="text-[10px] font-medium px-1.5 py-0.5 rounded bg-white/[0.06] text-[var(--t-text-muted)]">{{ $typeLabels[$r['type']] ?? $r['type'] }}</span>
                  @endif
                  <span class="text-[11px] text-[var(--t-text)] font-medium truncate flex-1 min-w-0">{{ $r['title'] }}</span>
                  <span class="text-[10px] font-medium px-1.5 py-0.5 rounded-full flex-shrink-0 {{ $stateStyles[$r['state']] ?? $stateStyles['inbox'] }}">{{ $r['state_label'] }}</span>
                </div>
                @if(($r['state'] === 'done') && !empty($r['agent_summary']))
                  <p class="mt-1 text-[10px] text-[var(--t-text-muted)] line-clamp-2">{{ $r['agent_summary'] }}</p>
                @elseif(($r['state'] === 'building') && !empty($r['agent_branch']))
                  <p class="mt-1 text-[10px] text-[var(--t-text-muted)] font-mono truncate">{{ $r['agent_branch'] }}</p>
                @endif
              </div>
            @empty
              <p class="text-[11px] text-[var(--t-text-muted)] text-center py-6">Noch keine Wünsche für dieses Package.</p>
            @endforelse
          </div>
          <button type="button" wire:click="startComposing"
                  class="w-full flex items-center justify-center gap-1.5 px-3 py-2 rounded-md text-[11px] font-medium border border-dashed border-[var(--t-border)]/50 text-[var(--t-text-muted)] hover:text-[var(--t-text)] hover:bg-white/[0.04] transition">
            <svg class="w-3.5 h-3.5" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" /></svg>
            Neuer Wunsch
          </button>
        @else

        <button type="button" wire:click="cancelComposing"
                class="flex items-center gap-1 text-[11px] text-[var(--t-text-muted)] hover:text-[var(--t-text)] transition">
          <svg class="w-3.5 h-3.5" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5 8.25 12l7.5-7.5" /></svg>
          Verlauf
        </button>

        {{-- ── Type ── --}}
        <div>
          <h4 class="text-xs font-semibold text-[var(--t-text)] mb-2">Art</h4>
          <div class="grid grid-cols-4 gap-1.5">
            @php($typeIcons = ['bug' => 'M12 12.75c1.148 0 2.278.08 3.383.237 1.037.146 1.866.966 1.866 2.013 0 3.728-2.35 6.75-5.25 6.75S6.75 18.728 6.75 15c0-1.047.83-1.867 1.866-2.013A24.2 24.2 0 0 1 12 12.75Zm0 0c2.883 0 5.647.508 8.207 1.44a23.9 23.9 0 0 1-1.152 6.06M12 12.75c-2.883 0-5.647.508-8.208 1.44.125 2.104.52 4.136 1.153 6.06M12 12.75a2.25 2.25 0 0 0 2.248-2.354M12 12.75a2.25 2.25 0 0 1-2.248-2.354M12 8.25c.995 0 1.971-.08 2.922-.236.403-.066.74-.358.795-.762a3.778 3.778 0 0 0-.399-2.25M12 8.25c-.995 0-1.97-.08-2.922-.236-.402-.066-.74-.358-.794-.762a3.776 3.776 0 0 1 .4-2.253M12 8.25a2.25 2.25 0 0 0-2.016 1.248m4.032 0A2.25 2.25 0 0 0 12 8.25', 'change' => 'M16.023 9.348h4.992v-.001M2.985 19.644v-4.992m0 0h4.992m-4.993 0 3.181 3.183a8.25 8.25 0 0 0 13.803-3.7M4.031 9.865a8.25 8.25 0 0 1 13.803-3.7l3.181 3.182m0-4.991v4.99', 'ui' => 'M9 17.25v1.007a3 3 0 0 1-.879 2.122L7.5 21h9l-.621-.621A3 3 0 0 1 15 18.257V17.25m6-12V15a2.25 2.25 0 0 1-2.25 2.25H5.25A2.25 2.25 0 0 1 3 15V5.25m18 0A2.25 2.25 0 0 0 18.75 3H5.25A2.25 2.25 0 0 0 3 5.25m18 0V12a2.25 2.25 0 0 1-2.25 2.25H5.25A2.25 2.25 0 0 1 3 12V5.25', 'idea' => 'M12 18v-5.25m0 0a6.01 6.01 0 0 0 1.5-.189m-1.5.189a6.01 6.01 0 0 1-1.5-.189m3.75 7.478a12.06 12.06 0 0 1-4.5 0m3.75 2.383a14.4 14.4 0 0 1-3 0M14.25 18v-.192c0-.983.658-1.823 1.508-2.316a7.5 7.5 0 1 0-7.517 0c.85.493 1.509 1.333 1.509 2.316V18'])
            @foreach($typeIcons as $value => $iconPath)
              @php($isActive = $type === $value)
              <button type="button" wire:click="$set('type', '{{ $value }}')"
                      class="flex flex-col items-center gap-1 px-1 py-2 rounded-md text-[10px] font-medium border transition {{ $isActive ? 'bg-[var(--t-accent)]/15 text-[var(--t-accent)] border-[var(--t-accent)]/40' : 'border-[var(--t-border)]/40 text-[var(--t-text-muted)] hover:text-[var(--t-text)] hover:bg-white/[0.06]' }}">
                <svg class="w-4 h-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="{{ $iconPath }}" /></svg>
                {{ \Platform\Core\Livewire\Terminal\FeatureRequest::TYPES[$value] }}
              </button>
            @endforeach
          </div>
          @error('type')<p class="mt-1 text-[10px] text-red-400">{{ $message }}</p>@enderror
        </div>

        {{-- ── Page (explicit) ── --}}
        @if($pageTitle || $pagePath)
          <div class="flex items-start gap-1.5 text-[11px] text-[var(--t-text-muted)] rounded-md border border-[var(--t-border)]/30 bg-[var(--t-glass-surface)] px-2.5 py-2">
            <svg class="w-3.5 h-3.5 flex-shrink-0 mt-0.5" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M3.75 3v11.25A2.25 2.25 0 0 0 6 16.5h2.25M3.75 3h-1.5m1.5 0h16.5m0 0h1.5m-1.5 0v11.25A2.25 2.25 0 0 1 18 16.5h-2.25m-7.5 0h7.5m-7.5 0-1 3m8.5-3 1 3m0 0 .5 1.5m-.5-1.5h-9.5m0 0-.5 1.5M9 11.25v1.5M12 9v3.75m3-6v6" /></svg>
            <span class="min-w-0">
              Diese Seite: <span class="text-[var(--t-text)] font-medium">{{ $pageTitle ?: $pagePath }}</span>
              @if($pagePath)<span class="block truncate text-[10px] opacity-70">{{ $pagePath }}</span>@endif
            </span>
          </div>
        @endif

        {{-- ── Markierte Bereiche (Feature-Modus) ── --}}
        @if($markers !== [])
          <div>
            <h4 class="text-xs font-semibold text-[var(--t-text)] mb-2 flex items-center gap-1.5">
              <svg class="w-3.5 h-3.5 text-[var(--t-accent)]" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M15 15 9 9m0 0 6-6m-6 6h12M9 9v12" /></svg>
              Markierte Bereiche <span class="text-[10px] font-normal text-[var(--t-text-muted)]">({{ count($markers) }})</span>
            </h4>
            <div class="space-y-1.5">
              @foreach($markers as $i => $m)
                <div class="flex items-start gap-1.5 rounded-md border border-[var(--t-accent)]/30 bg-[var(--t-accent)]/[0.06] px-2 py-1.5">
                  <span class="min-w-0 flex-1 text-[11px] text-[var(--t-text)]">
                    {{ $m['label'] }}
                    @if($m['text'])<span class="block truncate text-[10px] text-[var(--t-text-muted)]">„{{ $m['text'] }}"</span>@endif
                  </span>
                  <button type="button" wire:click="removeMarker({{ $i }})" class="flex-shrink-0 text-[var(--t-text-muted)] hover:text-red-400 transition" title="Entfernen">
                    <svg class="w-3.5 h-3.5" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" /></svg>
                  </button>
                </div>
              @endforeach
            </div>
          </div>
        @endif

        {{-- ── Title ── --}}
        <div>
          <h4 class="text-xs font-semibold text-[var(--t-text)] mb-2">Titel</h4>
          <input type="text"
                 wire:model="title"
                 placeholder="Was soll gebaut werden?"
                 class="w-full px-3 py-1.5 text-[11px] border border-[var(--t-border)]/40 bg-[var(--t-glass-surface)] text-[var(--t-text)] placeholder-[var(--t-text-muted)] rounded-md focus:outline-none focus:ring-1 focus:ring-[var(--t-accent)] focus:border-transparent" />
          @error('title')<p class="mt-1 text-[10px] text-red-400">{{ $message }}</p>@enderror
        </div>

        {{-- ── Description ── --}}
        <div>
          <h4 class="text-xs font-semibold text-[var(--t-text)] mb-2">Beschreibung</h4>
          <textarea wire:model="description"
                    rows="4"
                    placeholder="Kontext, Ziel, Nutzen… (optional)"
                    class="w-full px-3 py-1.5 text-[11px] border border-[var(--t-border)]/40 bg-[var(--t-glass-surface)] text-[var(--t-text)] placeholder-[var(--t-text-muted)] rounded-md focus:outline-none focus:ring-1 focus:ring-[var(--t-accent)] focus:border-transparent resize-none"></textarea>
          @error('description')<p class="mt-1 text-[10px] text-red-400">{{ $message }}</p>@enderror
        </div>

        {{-- ── Priority ── --}}
        <div>
          <h4 class="text-xs font-semibold text-[var(--t-text)] mb-2">Priorität</h4>
          <div class="flex items-center gap-1.5">
            @foreach(['low' => 'Niedrig', 'normal' => 'Normal', 'high' => 'Hoch'] as $value => $label)
              <button type="button"
                      wire:click="$set('priority', '{{ $value }}')"
                      class="px-3 py-1 rounded-full text-[11px] font-medium border transition {{ $priority === $value ? 'bg-[var(--t-accent)]/15 text-[var(--t-accent)] border-[var(--t-accent)]/40' : 'border-[var(--t-border)]/40 text-[var(--t-text-muted)] hover:text-[var(--t-text)] hover:bg-white/[0.06]' }}">
                {{ $label }}
              </button>
            @endforeach
          </div>
        </div>

        {{-- ── Context toggle ── --}}
        @if($contextType && $contextId)
          <label class="flex items-center gap-2 cursor-pointer select-none">
            <input type="checkbox" wire:model="attachContext"
                   class="rounded border-[var(--t-border)]/40 bg-[var(--t-glass-surface)] text-[var(--t-accent)] focus:ring-[var(--t-accent)]" />
            <span class="text-[11px] text-[var(--t-text-muted)]">
              Aktuellen Kontext anhängen{{ $contextSubject ? ' · ' . \Illuminate\Support\Str::limit($contextSubject, 40) : '' }}
            </span>
          </label>
        @endif

        {{-- ── Submit ── --}}
        <div class="pt-1">
          <button type="button"
                  wire:click="submit"
                  wire:loading.attr="disabled"
                  @disabled(empty($packageOptions))
                  class="w-full px-3 py-2 bg-[var(--t-accent)] text-white rounded-md text-[11px] font-medium hover:bg-[var(--t-accent)]/90 transition disabled:opacity-40 disabled:cursor-not-allowed">
            <span wire:loading.remove wire:target="submit">{{ \Platform\Core\Livewire\Terminal\FeatureRequest::TYPES[$type] ?? 'Wunsch' }} senden</span>
            <span wire:loading wire:target="submit">Senden…</span>
          </button>
        </div>
        @endif {{-- composing --}}

      @endif

    </div>
  </div>
</div>
