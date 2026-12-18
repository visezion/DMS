{{--
    The wallpaper of Settings > Branding: one choice, saved on the server, for every modern page, the Command Center and the
    sign-in pages, for everyone (the painting, Golden hour, Night lake, or a picture uploaded in Branding).
    window.dmsWallpaper.apply() sets html[data-cc-wall] and, for an uploaded picture, --mu-wall-image. The picture is drawn
    whole and never enlarged: --mu-wall-size is "contain" when it is larger than the screen, and its own size (one picture
    pixel per screen pixel) when it is smaller.
    Older versions kept a wallpaper in each browser (localStorage and IndexedDB); that copy is deleted once to free the space.
--}}
@php
    $muWallBrand = \App\Support\Branding::get();
    $muWall = [
        'name' => (string) $muWallBrand['wallpaper'],
        'url' => (string) $muWallBrand['wallpaper_url'],
        'w' => (int) $muWallBrand['wallpaper_width'],
        'h' => (int) $muWallBrand['wallpaper_height'],
    ];
@endphp
<script>
    (function () {
        if (window.dmsWallpaper) return;
        const root = document.documentElement;
        const wall = @json($muWall);

        try {
            ['dms.cc.wallpaper', 'dms.cc.wallpaper.preview', 'dms.cc.wallpaper.size', 'dms.cc.wallpaper.image'].forEach(function (k) { window.localStorage.removeItem(k); });
            if (window.indexedDB && window.localStorage.getItem('dms.wallpaper.moved') !== '1') {
                window.indexedDB.deleteDatabase('dms-wallpaper');
                window.localStorage.setItem('dms.wallpaper.moved', '1');
            }
        } catch (error) { /* nothing kept in this browser */ }

        const picture = wall.name === 'custom' && typeof wall.url === 'string' && wall.url.indexOf('/') === 0;
        const fit = function () {
            if (!picture || !(wall.w > 0 && wall.h > 0)) { root.style.setProperty('--mu-wall-size', 'contain'); return; }
            const dpr = window.devicePixelRatio || 1;
            const w = wall.w / dpr;
            const h = wall.h / dpr;
            const smaller = w <= window.innerWidth && h <= window.innerHeight;
            root.style.setProperty('--mu-wall-size', smaller ? (Math.round(w) + 'px ' + Math.round(h) + 'px') : 'contain');
        };
        let drawn = false;

        window.dmsWallpaper = {
            name: picture ? 'custom' : (['painting', 'warm', 'lake'].indexOf(wall.name) !== -1 ? wall.name : 'painting'),
            url: picture ? wall.url : '',
            // Draw the wallpaper on this page.
            apply: function () {
                root.dataset.ccWall = this.name;
                if (!picture) return;
                root.style.setProperty('--mu-wall-image', 'url("' + wall.url.replace(/["\\\n\r]/g, '') + '")');
                fit();
                if (!drawn) { drawn = true; window.addEventListener('resize', fit); }
            },
            // Stop drawing it (the classic view).
            clear: function () {
                root.style.removeProperty('--mu-wall-image');
                root.style.removeProperty('--mu-wall-size');
            },
        };
    })();
</script>
