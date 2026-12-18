{{-- Lock-screen clock: filled by the browser in the page language; decorative, so it is hidden from screen readers. --}}
<div class="ag-clock ag-in" style="--i: -2" aria-hidden="true" data-ag-clock>
    <span class="ag-clock-time" data-ag-time></span>
    <span class="ag-clock-date" data-ag-date></span>
</div>
<script>
    (function () {
        const time = document.querySelector('[data-ag-time]');
        const date = document.querySelector('[data-ag-date]');
        if (!time || !date || !window.Intl) return;
        const lang = document.documentElement.lang || undefined;
        let timeFormat, dateFormat;
        try {
            timeFormat = new Intl.DateTimeFormat(lang, { hour: 'numeric', minute: '2-digit' });
            dateFormat = new Intl.DateTimeFormat(lang, { weekday: 'long', month: 'long', day: 'numeric' });
        } catch (e) { return; }
        const tick = function () {
            const now = new Date();
            time.textContent = timeFormat.format(now);
            date.textContent = dateFormat.format(now);
        };
        tick();
        setInterval(tick, 5000);
    })();
</script>
