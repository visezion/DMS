{{--
    Your own wallpaper picture (Command Center "Your own picture…", also drawn by every modern page).
    The file is kept exactly as chosen, never re-saved or shrunk, in this browser's IndexedDB, so it keeps its full quality;
    only a picture wider or taller than 7680 px (8K) is scaled down to 7680 px. Nothing is sent to the server.
    It is drawn whole and never enlarged: --mu-wall-size is "contain" when the picture is larger than the screen, and the
    picture's own size (one picture pixel per screen pixel) when it is smaller. A small blurred preview in localStorage
    paints at once while the full picture is read.
--}}
<script>
    (function () {
        if (window.dmsWallpaper) return;
        const root = document.documentElement;
        const MAX_BYTES = 25 * 1024 * 1024;
        const MAX_SIDE = 7680;
        const ls = {
            get: function (k) { try { return window.localStorage.getItem(k); } catch (error) { return null; } },
            set: function (k, v) { try { window.localStorage.setItem(k, v); return true; } catch (error) { return false; } },
            del: function (k) { try { window.localStorage.removeItem(k); } catch (error) { /* nothing kept */ } },
        };
        const isData = function (v) { return typeof v === 'string' && v.indexOf('data:image/') === 0; };
        const cssUrl = function (v) { return 'url("' + String(v).replace(/["\\\n\r]/g, '') + '")'; };
        const openDb = function () {
            return new Promise(function (resolve, reject) {
                if (!window.indexedDB) { reject(new Error('storage')); return; }
                const req = window.indexedDB.open('dms-wallpaper', 1);
                req.onupgradeneeded = function () { req.result.createObjectStore('pictures'); };
                req.onsuccess = function () { resolve(req.result); };
                req.onerror = function () { reject(new Error('storage')); };
            });
        };
        const run = function (mode, work) {
            return openDb().then(function (db) {
                return new Promise(function (resolve, reject) {
                    const tx = db.transaction('pictures', mode);
                    const req = work(tx.objectStore('pictures'));
                    tx.oncomplete = function () { db.close(); resolve(req ? req.result : undefined); };
                    tx.onerror = tx.onabort = function () { db.close(); reject(new Error('storage')); };
                });
            });
        };
        let size = null;
        let url = null;

        // Whole picture, never enlarged.
        const fit = function () {
            if (!size) { root.style.removeProperty('--mu-wall-size'); return; }
            const dpr = window.devicePixelRatio || 1;
            const w = size.w / dpr;
            const h = size.h / dpr;
            const smaller = w <= window.innerWidth && h <= window.innerHeight;
            root.style.setProperty('--mu-wall-size', smaller ? (Math.round(w) + 'px ' + Math.round(h) + 'px') : 'contain');
        };
        window.addEventListener('resize', fit);

        const show = function (blob, w, h) {
            const old = url;
            url = URL.createObjectURL(blob);
            size = { w: w, h: h };
            root.style.setProperty('--mu-wall-image', cssUrl(url));
            fit();
            if (old) setTimeout(function () { URL.revokeObjectURL(old); }, 2000);
        };

        const decode = function (src) {
            return new Promise(function (resolve, reject) {
                const img = new Image();
                img.onload = function () { img.naturalWidth && img.naturalHeight ? resolve(img) : reject(new Error('type')); };
                img.onerror = function () { reject(new Error('type')); };
                img.src = src;
            });
        };
        const canvasOf = function (img, w, h) {
            const c = document.createElement('canvas');
            c.width = w; c.height = h;
            const g = c.getContext('2d');
            g.imageSmoothingEnabled = true;
            g.imageSmoothingQuality = 'high';
            g.drawImage(img, 0, 0, w, h);
            return c;
        };

        window.dmsWallpaper = {
            maxBytes: MAX_BYTES,
            // Is a picture of your own kept in this browser (or an older copy from before full-quality pictures)?
            has: function () { return isData(ls.get('dms.cc.wallpaper.preview')) || isData(ls.get('dms.cc.wallpaper.image')); },

            // Paint the picture on this page: the preview at once, then the full picture.
            restore: function () {
                const legacy = ls.get('dms.cc.wallpaper.image');
                const preview = ls.get('dms.cc.wallpaper.preview');
                const dims = (ls.get('dms.cc.wallpaper.size') || '').split('x').map(Number);
                if (dims.length === 2 && dims[0] > 0 && dims[1] > 0) { size = { w: dims[0], h: dims[1] }; fit(); }
                if (isData(preview)) {
                    if (!url) root.style.setProperty('--mu-wall-image', cssUrl(preview));
                    return run('readonly', function (store) { return store.get('custom'); }).then(function (rec) {
                        if (rec && rec.blob) { show(rec.blob, rec.w, rec.h); return true; }
                        throw new Error('missing');
                    }).catch(function () {
                        // The browser cleared its storage: forget the picture rather than keep a blurred preview.
                        ls.del('dms.cc.wallpaper.preview'); ls.del('dms.cc.wallpaper.size');
                        if (ls.get('dms.cc.wallpaper') === 'custom') ls.set('dms.cc.wallpaper', 'painting');
                        if (root.dataset.ccWall === 'custom') root.dataset.ccWall = root.dataset.ui === 'modern' ? 'painting' : 'warm';
                        return false;
                    });
                }
                if (isData(legacy)) {
                    root.style.setProperty('--mu-wall-image', cssUrl(legacy));
                    return decode(legacy).then(function (img) { size = { w: img.naturalWidth, h: img.naturalHeight }; fit(); return true; }, function () { return false; });
                }
                return Promise.resolve(false);
            },

            // Keep a new picture. Rejects with Error('type') for a file that is not a usable PNG/JPEG/WebP of at most 25 MB,
            // and Error('storage') when this browser cannot keep it.
            save: function (file) {
                if (!file || !/^image\/(png|jpeg|webp)$/.test(file.type) || file.size > MAX_BYTES) return Promise.reject(new Error('type'));
                const src = URL.createObjectURL(file);
                return decode(src).then(function (img) {
                    let w = img.naturalWidth;
                    let h = img.naturalHeight;
                    let keep = Promise.resolve(file);
                    if (Math.max(w, h) > MAX_SIDE) {
                        const s = MAX_SIDE / Math.max(w, h);
                        w = Math.round(w * s); h = Math.round(h * s);
                        const big = canvasOf(img, w, h);
                        keep = new Promise(function (resolve, reject) {
                            big.toBlob(function (b) { b ? resolve(b) : reject(new Error('type')); }, file.type, 0.95);
                        });
                    }
                    const ps = 48 / Math.max(w, h);
                    const preview = canvasOf(img, Math.max(1, Math.round(w * ps)), Math.max(1, Math.round(h * ps))).toDataURL('image/jpeg', 0.7);
                    return keep.then(function (blob) {
                        return run('readwrite', function (store) { return store.put({ blob: blob, w: w, h: h }, 'custom'); }).then(function () {
                            if (!ls.set('dms.cc.wallpaper.preview', preview)) throw new Error('storage');
                            ls.set('dms.cc.wallpaper.size', w + 'x' + h);
                            ls.del('dms.cc.wallpaper.image');
                            show(blob, w, h);
                        });
                    });
                }).finally(function () { URL.revokeObjectURL(src); });
            },

            remove: function () {
                ls.del('dms.cc.wallpaper.preview'); ls.del('dms.cc.wallpaper.size'); ls.del('dms.cc.wallpaper.image');
                this.clear();
                return run('readwrite', function (store) { return store.delete('custom'); }).catch(function () { return undefined; });
            },

            // Stop drawing the picture on this page (the picture stays kept).
            clear: function () {
                root.style.removeProperty('--mu-wall-image');
                root.style.removeProperty('--mu-wall-size');
                if (url) { URL.revokeObjectURL(url); url = null; }
                size = null;
            },
        };
    })();
</script>
