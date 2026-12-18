{{-- The wallpaper of Settings > Branding behind the sign-in pages (login, MFA, sign-up): the painting, Golden hour, Night lake,
     or the uploaded picture drawn whole (never enlarged) over a blurred copy of itself. Same choice as every modern page.
     Usage: include it in <head> after partials.theme-init, and put <div class="ag-wall" aria-hidden="true"></div> first in <body>. --}}
@include('partials.wallpaper-picture')
<script>
    if (window.dmsWallpaper) window.dmsWallpaper.apply();
</script>
<style>
    .ag-wall { position: fixed; inset: 0; z-index: 0; pointer-events: none; overflow: hidden; background: #3a2f22; }
    .ag-wall::before { content: ""; position: absolute; inset: -3%; background: url('{{ asset('images/wallpapers/painting-cole-consummation.jpg') }}') center / cover no-repeat, #3a2f22;
        transform: translate3d(var(--ag-px, 0px), var(--ag-py, 0px), 0) scale(1.04); animation: ag-wall-drift 48s ease-in-out infinite alternate; }
    @media (min-resolution: 1.5dppx), (min-width: 2600px) {
        html:not([data-cc-wall]) .ag-wall::before, html[data-cc-wall="painting"] .ag-wall::before { background-image: url('{{ asset('images/wallpapers/painting-cole-consummation-4k.jpg') }}'); }
    }
    html[data-cc-wall="warm"] .ag-wall::before { background:
        radial-gradient(ellipse 22% 30% at 50% 22%, rgba(246, 236, 214, .95), rgba(246, 236, 214, 0) 70%),
        radial-gradient(ellipse 30% 22% at 18% 18%, rgba(198, 160, 98, .95), rgba(198, 160, 98, 0) 70%),
        radial-gradient(ellipse 26% 26% at 82% 20%, rgba(215, 182, 120, .9), rgba(215, 182, 120, 0) 70%),
        radial-gradient(ellipse 14% 20% at 30% 62%, rgba(170, 52, 40, .95), rgba(170, 52, 40, 0) 70%),
        radial-gradient(ellipse 14% 18% at 62% 66%, rgba(60, 96, 150, .95), rgba(60, 96, 150, 0) 70%),
        radial-gradient(ellipse 12% 16% at 78% 60%, rgba(214, 120, 60, .95), rgba(214, 120, 60, 0) 70%),
        radial-gradient(ellipse 16% 14% at 12% 72%, rgba(70, 110, 72, .9), rgba(70, 110, 72, 0) 70%),
        radial-gradient(ellipse 60% 22% at 50% 92%, rgba(120, 84, 52, .95), rgba(120, 84, 52, 0) 75%),
        linear-gradient(180deg, #7a6243 0%, #9a7a50 35%, #6e5134 70%, #3e2d1e 100%); }
    html[data-cc-wall="lake"] .ag-wall::before { background:
        radial-gradient(ellipse 40% 14% at 22% 22%, rgba(34, 211, 238, .28), rgba(34, 211, 238, 0) 70%),
        radial-gradient(ellipse 44% 12% at 55% 16%, rgba(129, 140, 248, .30), rgba(129, 140, 248, 0) 70%),
        radial-gradient(ellipse 40% 14% at 85% 25%, rgba(45, 212, 191, .26), rgba(45, 212, 191, 0) 70%),
        radial-gradient(ellipse 70% 16% at 52% 70%, rgba(255, 176, 122, .45), rgba(255, 176, 122, 0) 70%),
        linear-gradient(180deg, #040915 0%, #16244a 38%, #4a3263 55%, #b8645a 64%, #e59a6a 70%, #1b2440 72%, #050b18 100%); }
    {{-- The uploaded picture: a blurred copy fills the screen, the picture itself is drawn whole on top. --}}
    html[data-cc-wall="custom"] .ag-wall::before { background: var(--mu-wall-image, none) center / cover no-repeat, #2a2118; filter: blur(40px) brightness(.62) saturate(1.15); inset: -60px; }
    html[data-cc-wall="custom"] .ag-wall { background: #2a2118; }
    html[data-cc-wall="custom"] .ag-wall > .ag-wall__picture { position: absolute; inset: 0; background: var(--mu-wall-image, none) center / var(--mu-wall-size, contain) no-repeat; transform: translate3d(calc(var(--ag-px, 0px) * .6), calc(var(--ag-py, 0px) * .6), 0); }
    .ag-wall::after { content: ""; position: absolute; inset: 0; background:
        radial-gradient(ellipse at 50% 45%, rgba(0, 0, 0, 0) 35%, rgba(0, 0, 0, .38) 100%),
        linear-gradient(180deg, rgba(0, 0, 0, .22), rgba(0, 0, 0, 0) 35%); }
    @keyframes ag-wall-drift { from { scale: 1; } to { scale: 1.05; } }
    @media (prefers-reduced-motion: reduce) { .ag-wall::before { animation: none !important; } }
</style>
