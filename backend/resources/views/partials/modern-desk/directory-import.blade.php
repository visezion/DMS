{{--
    Modern view, Directory > Import people: a guided three-step sheet. 1 Prepare (the known columns as chips), 2 Provide (file or pasted
    text), 3 Preview then Import (the preview result lands here). Same form, route and field names as the classic page. Shown only in
    the modern view (.mu-only).
--}}
<section class="mu-only mud mud-wizard" data-mud="import" aria-label="Import people from a CSV file">
    <a class="mud-back mud-rise" href="{{ route('admin.directory.users.index') }}"><x-icon name="arrow-left" :size="16" /> <span>People</span></a>
    <div class="mud-head mud-rise" style="--i:1">
        <div>
            <p class="mud-eyebrow">Directory</p>
            <h1 class="mud-title">Import people from a CSV file</h1>
            <p class="mud-sub">Preview first: nothing changes until you choose "Import". People are matched by user name; people that come from a directory server are never changed by an import.</p>
        </div>
    </div>

    <form method="POST" action="{{ route('admin.directory.users.import.run') }}" enctype="multipart/form-data" class="mud-steps">
        @csrf
        <article class="mu-lg mud-glass mud-step mud-rise" style="--i:2">
            <span class="mud-step__n" aria-hidden="true">1</span>
            <div class="mud-step__body">
                <h2>Prepare</h2>
                <p>The first row must name the columns. Only <strong>username</strong> is required.</p>
                <p class="mud-hint">Known columns:</p>
                <div class="mud-chips">@foreach ($columns as $c)<span class="mud-chip" translate="no">{{ $c }}</span>@endforeach</div>
                <p class="mud-hint" style="margin-top:10px">Use "ou" for a unit path such as <code>/Site/Lab 1</code> (created when missing).</p>
            </div>
        </article>

        <article class="mu-lg mud-glass mud-step mud-rise" style="--i:3">
            <span class="mud-step__n" aria-hidden="true">2</span>
            <div class="mud-step__body">
                <h2>Provide</h2>
                <label class="mud-drop"><x-icon name="upload" :size="26" /><span>CSV file (up to 2 MB, 5000 people)</span><input type="file" name="file" accept=".csv,text/csv"></label>
                <label class="mud-field" style="margin-top:12px">...or paste the contents<textarea name="csv" rows="6" class="font-mono" style="font-family: ui-monospace, Consolas, monospace">{{ old('csv', $csv ?? '') }}</textarea></label>
            </div>
        </article>

        <article class="mu-lg mud-glass mud-step mud-rise" style="--i:4">
            <span class="mud-step__n" aria-hidden="true">3</span>
            <div class="mud-step__body">
                <h2>Preview, then import</h2>
                <div class="mud-actions">
                    <button type="submit" name="mode" value="preview" class="mud-btn"><x-icon name="search" :size="16" /> <span>Preview</span></button>
                    <button type="submit" name="mode" value="apply" class="mud-btn mud-btn--primary"><x-icon name="upload" :size="16" /> <span>Import</span></button>
                    <a class="mud-btn" href="{{ route('admin.directory.users.index') }}">Back</a>
                </div>
            </div>
        </article>
    </form>

    @if ($result)
        <article class="mu-lg mud-glass mud-glass--xl mud-result mud-rise" data-import-result>
            <h2>{{ $result['applied'] ? 'Imported' : 'Preview (nothing changed yet)' }}</h2>
            <div class="mud-result__nums">
                <div><strong translate="no">{{ $result['created'] }}</strong><span>to add</span></div>
                <div><strong translate="no">{{ $result['updated'] }}</strong><span>to update</span></div>
                <div><strong translate="no">{{ $result['skipped'] }}</strong><span>skipped</span></div>
            </div>
            @if ($result['errors'])
                <ul class="mud-attn">@foreach (array_slice($result['errors'], 0, 50) as $e)<li data-tone="danger">{{ $e }}</li>@endforeach</ul>
            @endif
        </article>
    @endif
</section>
<style>
    html[data-ui="modern"] .mud-wizard { max-width: 820px; }
    html[data-ui="modern"] .mud-wizard .mud-back { display: inline-flex; align-items: center; gap: 6px; margin-bottom: 12px; font-size: 14px; font-weight: 600; color: var(--lg-text-2) !important; }
    html[data-ui="modern"] .mud-steps { display: grid; gap: 14px; position: relative; }
    html[data-ui="modern"] .mud-step { display: flex; gap: 18px; align-items: flex-start; }
    html[data-ui="modern"] .mud-step__n { flex: none; display: grid; place-items: center; width: 40px; height: 40px; border-radius: 50%; background: var(--lg-control-on); color: var(--lg-on-light); font-weight: 750; font-size: 17px; }
    html[data-ui="modern"] .mud-step__body { display: grid; gap: 8px; min-width: 0; flex: 1 1 auto; }
    html[data-ui="modern"] .mud-step h2 { font-size: 20px; font-weight: 700; letter-spacing: -.02em; }
    html[data-ui="modern"] .mud-step p { font-size: 14px; line-height: 1.5; color: var(--lg-text-2); }
    html[data-ui="modern"] .mud-step code, html[data-ui="modern"] .mud-wizard code { padding: 1px 6px; border-radius: 6px; background: rgba(255, 255, 255, .12); }
    html[data-ui="modern"] .mud-chips { display: flex; flex-wrap: wrap; gap: 8px; }
    html[data-ui="modern"] .mud-drop { position: relative; display: grid; justify-items: center; gap: 8px; padding: 22px; border-radius: var(--lg-r-md); border: 1.5px dashed rgba(255, 255, 255, .35); text-align: center; font-size: 14px; color: var(--lg-text-2); cursor: pointer; transition: background-color .25s, transform .3s var(--lg-spring); }
    html[data-ui="modern"] .mud-drop:hover, html[data-ui="modern"] .mud-drop:focus-within { background: rgba(255, 255, 255, .08); transform: scale(1.01); }
    html[data-ui="modern"] .mud-drop input { max-width: 100%; }
    html[data-ui="modern"] .mud-result h2 { font-size: 20px; font-weight: 700; margin-bottom: 14px; }
    html[data-ui="modern"] .mud-result__nums { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
    html[data-ui="modern"] .mud-result__nums div { display: grid; gap: 2px; padding: 14px; border-radius: var(--lg-r-md); background: rgba(255, 255, 255, .08); text-align: center; }
    html[data-ui="modern"] .mud-result__nums strong { font-size: 34px; line-height: 1; font-weight: 750; letter-spacing: -.03em; }
    html[data-ui="modern"] .mud-result__nums span { font-size: 13px; color: var(--lg-text-3); }
    html[data-ui="modern"] .mud-wizard .mud-attn { margin: 14px 0 0; padding: 0; list-style: none; display: grid; gap: 6px; font-size: 14px; }
    html[data-ui="modern"] .mud-wizard .mud-attn li::before { content: ""; display: inline-block; width: 8px; height: 8px; margin-right: 8px; border-radius: 50%; background: var(--lg-bad); }
    @media (max-width: 560px) { html[data-ui="modern"] .mud-step { flex-direction: column; gap: 10px; } }
</style>
