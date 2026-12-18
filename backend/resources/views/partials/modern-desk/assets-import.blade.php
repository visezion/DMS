{{--
    Modern view, Assets > Asset register > Import ("the intake slot"): the CSV upload as a large dashed glass slot with the column hints as
    chips below it. The preview block stays as the page has it. Included by admin/assets/register/import.blade.php; reads $columns from that
    view. Same form (route, field name file, CSRF, accept) and template link; the classic upload block stays in the page
    (data-aimp-classic) and is hidden here.
--}}
<section class="mu-only mu-ak mu-aimp" data-mu-desk="assets-import" aria-label="Import assets">
    <header class="mu-aim-head" style="--i: 0">
        <a class="mu-aimp-back" href="{{ route('admin.assets.register') }}"><x-icon name="arrow-left" :size="14" /> <span>Asset register</span></a>
        <p class="mu-ak-sub">Upload a CSV file. You see a preview first and nothing is saved until you confirm. Rows are matched by asset tag, else by serial number; a matching row updates that asset, any other row creates one.</p>
    </header>
    <form method="post" action="{{ route('admin.assets.register.import.preview') }}" enctype="multipart/form-data" class="mu-aimp-slot mu-lg" style="--i: 1" data-mu-import-form>
        @csrf
        <span class="mu-aimp-ic" aria-hidden="true"><x-icon name="upload" :size="30" /></span>
        <label class="mu-ak-field"><span>CSV file (up to 2 MB, {{ \App\Services\Assets\AssetCsv::MAX_ROWS }} rows)</span><input type="file" name="file" accept=".csv,text/csv,text/plain" required></label>
        <div class="mu-aimp-act">
            <button class="mu-ak-btn mu-ak-btn--primary" type="submit">Preview</button>
            <a class="mu-ak-btn" href="{{ route('admin.assets.register.export') }}"><x-icon name="download" :size="15" /> <span>Download current register as a template</span></a>
        </div>
    </form>
    <article class="mu-ak-glass mu-lg" style="--i: 2">
        <h3>Columns</h3>
        <ul class="mu-aimp-cols">@foreach ($columns as $c)<li translate="no">{{ $c }}</li>@endforeach</ul>
        <p class="mu-ak-sub">The first row names the columns. Status values: in_stock, deployed, in_repair, retired, disposed. Dates like 2025-09-30. Warranty information is supplied by you here; DMS does not scrape manufacturer websites.</p>
        <p class="mu-ak-sub">Kind values: computer, server, monitor, printer, projector, network, phone, peripheral, other.</p>
    </article>
</section>

<style>
    html[data-ui="modern"] [data-aimp-classic] { display: none !important; }
    html[data-ui="modern"] .mu-aimp { max-width: 860px; width: 100%; margin-inline: auto; }
    html[data-ui="modern"] .mu-aimp > header { display: grid; gap: 8px; justify-items: start; }
    html[data-ui="modern"] .mu-aimp-back { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; font-weight: 600; color: var(--lg-text-2); }
    html[data-ui="modern"] .mu-aimp-slot { display: grid; justify-items: center; gap: 16px; padding: 34px 28px; border-radius: var(--lg-r-xl); border-style: dashed; text-align: center; }
    html[data-ui="modern"] .mu-aimp-ic { display: grid; place-items: center; width: 64px; height: 64px; border-radius: 50%; background: var(--lg-control); animation: mu-aimp-bob 3s ease-in-out infinite; }
    @keyframes mu-aimp-bob { 50% { transform: translateY(-5px); } }
    html[data-ui="modern"] .mu-aimp-slot .mu-ak-field { width: min(100%, 460px); text-align: left; }
    html[data-ui="modern"] .mu-aimp-slot input[type="file"] { padding: 8px 12px; min-height: 44px; }
    html[data-ui="modern"] .mu-aimp-act { display: flex; flex-wrap: wrap; gap: 10px; justify-content: center; }
    html[data-ui="modern"] .mu-aimp article { display: grid; gap: 12px; border-radius: var(--lg-r-xl); }
    html[data-ui="modern"] .mu-aimp article h3 { font-size: 19px; font-weight: 700; letter-spacing: -.025em; }
    html[data-ui="modern"] .mu-aimp-cols { display: flex; flex-wrap: wrap; gap: 6px; }
    html[data-ui="modern"] .mu-aimp-cols li { padding: 4px 11px; border-radius: 99px; font: 500 12px ui-monospace, Consolas, monospace; background: var(--lg-control); }
    @media (prefers-reduced-motion: reduce) { html[data-ui="modern"] .mu-aimp * { animation: none !important; } }
</style>
