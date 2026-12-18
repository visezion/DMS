@include('partials.wallpaper-picture')
<script>
    (function () {
        const root = document.documentElement;
        const read = function (k) { try { return window.localStorage.getItem(k); } catch (error) { return null; } };

        // View: "classic" (default) or "modern" (dark glass over a wallpaper, partials/modern-ui). Kept in this browser only.
        // Modern always draws the dark theme; the light/dark preference is kept for when the classic view comes back.
        window.dmsApplyUi = function (ui) {
            const allowed = ['system', 'light', 'dark'];
            const stored = read('dms-theme-preference');
            const preference = allowed.includes(stored) ? stored : 'system';
            const prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
            const modern = ui === 'modern';
            const resolved = modern ? 'dark' : (preference === 'system' ? (prefersDark ? 'dark' : 'light') : preference);

            root.dataset.themePreference = preference;
            root.dataset.theme = resolved;
            root.style.colorScheme = resolved;
            root.dataset.ui = modern ? 'modern' : 'classic';

            let transitions = document.getElementById('mu-view-transitions');
            if (modern) {
                // The modern view opens on the painting unless this browser chose another Command Center wallpaper.
                let wall = read('dms.cc.wallpaper') || 'painting';
                if (!['painting', 'warm', 'lake', 'custom'].includes(wall)) wall = 'painting';
                // Your own picture is kept at full quality by partials/wallpaper-picture (IndexedDB) and drawn whole, never enlarged.
                const pictures = window.dmsWallpaper;
                if (wall === 'custom' && !(pictures && pictures.has())) wall = 'painting';
                root.dataset.ccWall = wall;
                if (wall === 'custom') pictures.restore();
                else if (pictures) pictures.clear();
                // The Command Center's Glass slider (0 clear .. 100 frosted) is shared with every modern page.
                const frost = parseInt(read('dms.cc.frost') || '0', 10);
                root.style.setProperty('--mu-frost', String(frost >= 0 && frost <= 100 ? frost / 100 : 0));
                // Window controls: text size and full width.
                const zoom = parseFloat(read('dms.mu.zoom') || '1');
                root.style.setProperty('--mu-zoom', String(zoom >= 0.85 && zoom <= 1.25 ? zoom : 1));
                if (read('dms.mu.wide') === '1') root.dataset.muWide = '1'; else delete root.dataset.muWide;
                // The window opens with an animation once per browser tab, not on every page.
                try { if (!window.sessionStorage.getItem('dms.mu.opened')) { root.dataset.muFirst = '1'; window.sessionStorage.setItem('dms.mu.opened', '1'); } } catch (error) { /* no animation then */ }
                // Animated page changes between modern pages (cross-document view transitions; other browsers just load).
                if (!transitions) {
                    transitions = document.createElement('style');
                    transitions.id = 'mu-view-transitions';
                    transitions.textContent = '@view-transition { navigation: auto; }';
                    document.head.appendChild(transitions);
                }
                // Pages are fetched when the pointer rests on a link, so the next window is ready when it is clicked.
                // Only menu links (dock, app sidebar, tabs, breadcrumb), which open plain list pages; never downloads, exports,
                // sign-in redirects or links that open elsewhere.
                if (!document.getElementById('mu-prefetch') && window.HTMLScriptElement && HTMLScriptElement.supports && HTMLScriptElement.supports('speculationrules')) {
                    const rules = document.createElement('script');
                    rules.type = 'speculationrules';
                    rules.id = 'mu-prefetch';
                    rules.textContent = JSON.stringify({ prefetch: [{ where: { and: [
                        { href_matches: '/admin/*' },
                        { selector_matches: '.ds-sidebar a, .mu-appnav a, .ds-tabs a, .ds-crumb a' },
                        { not: { href_matches: '/admin/getting-started/go/*' } },
                        { not: { href_matches: '/admin/sso/*' } },
                        { not: { href_matches: '/admin/*download*' } },
                        { not: { href_matches: '/admin/*export*' } },
                        { not: { href_matches: '/admin/*logout*' } },
                        { not: { href_matches: '/admin/*.*' } },
                        { not: { selector_matches: '[download], [target], [data-no-prefetch], [rel~="nofollow"]' } },
                    ] }, eagerness: 'moderate' }] });
                    document.head.appendChild(rules);
                }
            } else {
                delete root.dataset.ccWall;
                if (window.dmsWallpaper) window.dmsWallpaper.clear();
                root.style.removeProperty('--mu-frost');
                root.style.removeProperty('--mu-zoom');
                delete root.dataset.muWide;
                if (transitions) transitions.remove();
                const rules = document.getElementById('mu-prefetch');
                if (rules) rules.remove();
            }
        };

        window.dmsApplyUi(read('dms-ui') === 'modern' ? 'modern' : 'classic');
    })();
</script>
