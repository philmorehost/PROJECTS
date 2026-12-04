/**
 * PayHub Instant Navigation Engine (0-Second SPA-Like Router & Prefetch Cache)
 *
 * Makes every internal menu item and page link across the PayHub Public Website,
 * Merchant Dashboard, and Admin Hub render instantaneously (0s) from an in-memory
 * prefetch cache without reloading the browser, while preserving full PHP session
 * security, CSRF tokens, Step-Up PIN+2FA verification, Alpine.js state, Chart.js,
 * and Lucide icons.
 */
(function () {
    'use strict';

    if (window.__PayHubInstantNavLoaded) {
        return;
    }
    window.__PayHubInstantNavLoaded = true;

    var CACHE_TTL_MS = 45000;
    var STALE_REVALIDATE_MS = 8000;
    var MAX_CACHE_ENTRIES = 45;
    var PREFETCH_CONCURRENCY = 2;

    var pageCache = new Map();       // normalizedUrl -> { html, finalUrl, timestamp }
    var inflightFetches = new Map(); // normalizedUrl -> Promise<{ html, finalUrl } | null>
    var scrollPositions = new Map(); // normalizedUrl -> { x, y }
    var prefetchQueue = [];
    var activePrefetches = 0;
    var activeNavController = null;
    var navSequence = 0;

    // Track page-scoped intervals so navigating away cleans up dashboard polling cleanly
    var trackedIntervals = new Set();
    var nativeSetInterval = window.setInterval.bind(window);
    var nativeClearInterval = window.clearInterval.bind(window);
    var trackingIntervals = false;

    window.setInterval = function (fn, delay) {
        var args = Array.prototype.slice.call(arguments);
        var id = nativeSetInterval.apply(window, args);
        if (trackingIntervals) {
            trackedIntervals.add(id);
        }
        return id;
    };
    window.clearInterval = function (id) {
        trackedIntervals.delete(id);
        return nativeClearInterval(id);
    };

    function clearTrackedIntervals() {
        trackedIntervals.forEach(function (id) {
            nativeClearInterval(id);
        });
        trackedIntervals.clear();
    }

    // Track loaded external script URLs so head sync never double-loads CDN bundles
    var loadedScriptUrls = new Set();
    function indexExistingHeadScripts() {
        document.querySelectorAll('script[src]').forEach(function (s) {
            try {
                loadedScriptUrls.add(new URL(s.getAttribute('src'), window.location.href).href);
            } catch (e) {}
        });
    }
    indexExistingHeadScripts();

    // Subtle top progress bar (only visible if an uncached link takes > 70ms)
    var progressEl = null;
    var progressTimer = null;

    function ensureProgressBar() {
        if (progressEl && document.documentElement.contains(progressEl)) {
            return progressEl;
        }
        progressEl = document.createElement('div');
        progressEl.id = 'ph-instant-progress';
        progressEl.setAttribute('aria-hidden', 'true');
        progressEl.style.cssText = 'position:fixed;top:0;left:0;height:2.5px;width:0%;background:linear-gradient(90deg,#4f46e5,#818cf8,#10b981);z-index:99999;opacity:0;pointer-events:none;transition:width .22s ease,opacity .18s ease;box-shadow:0 0 8px rgba(79,70,229,.45);';
        document.documentElement.appendChild(progressEl);
        return progressEl;
    }

    function startProgressDelayed() {
        clearTimeout(progressTimer);
        progressTimer = setTimeout(function () {
            var bar = ensureProgressBar();
            bar.style.opacity = '1';
            bar.style.width = '72%';
        }, 70);
    }

    function finishProgress() {
        clearTimeout(progressTimer);
        if (!progressEl) return;
        if (progressEl.style.opacity === '1') {
            progressEl.style.width = '100%';
            setTimeout(function () {
                if (progressEl) {
                    progressEl.style.opacity = '0';
                    progressEl.style.width = '0%';
                }
            }, 150);
        } else {
            progressEl.style.width = '0%';
        }
    }

    function normalizeUrl(rawHref) {
        try {
            var u = new URL(rawHref, window.location.href);
            u.hash = '';
            return u.href;
        } catch (e) {
            return null;
        }
    }

    function isDeniedPath(urlObj) {
        var p = urlObj.pathname.toLowerCase();
        var q = urlObj.search.toLowerCase();
        if (
            p.indexOf('/logout.php') !== -1 ||
            p.endsWith('logout.php') ||
            p.indexOf('/checkout.php') !== -1 ||
            p.endsWith('checkout.php') ||
            p.indexOf('/verify.php') !== -1 ||
            p.endsWith('verify.php') ||
            p.indexOf('/export-') !== -1 ||
            p.indexOf('webhook-paystack.php') !== -1 ||
            p.indexOf('device-gate.php') !== -1 ||
            p.indexOf('/api/') !== -1 ||
            p.indexOf('/install/') !== -1 ||
            p.indexOf('/uploads/') !== -1 ||
            p.indexOf('/downloads/') !== -1 ||
            /\.(pdf|csv|zip|png|jpe?g|webp|gif|svg|xml|json|txt)$/i.test(p)
        ) {
            return true;
        }
        if (
            q.indexOf('format=csv') !== -1 ||
            q.indexOf('format=pdf') !== -1 ||
            q.indexOf('action=logout') !== -1 ||
            q.indexOf('action=delete') !== -1 ||
            q.indexOf('download=') !== -1
        ) {
            return true;
        }
        return false;
    }

    function isEligibleAnchor(anchor) {
        if (!anchor || !anchor.hasAttribute('href')) return false;
        if (anchor.hasAttribute('download') || anchor.hasAttribute('data-no-instant')) return false;
        var target = (anchor.getAttribute('target') || '').toLowerCase();
        if (target && target !== '_self') return false;

        var rawHref = (anchor.getAttribute('href') || '').trim();
        if (
            rawHref === '' ||
            rawHref.charAt(0) === '#' ||
            rawHref.indexOf('javascript:') === 0 ||
            rawHref.indexOf('mailto:') === 0 ||
            rawHref.indexOf('tel:') === 0
        ) {
            return false;
        }

        var urlObj;
        try {
            urlObj = new URL(rawHref, window.location.href);
        } catch (e) {
            return false;
        }

        if (urlObj.origin !== window.location.origin) {
            return false;
        }
        if (isDeniedPath(urlObj)) {
            return false;
        }
        // Pure hash jump on the exact same page/query -> let browser scroll natively
        if (urlObj.pathname === window.location.pathname && urlObj.search === window.location.search && urlObj.hash !== '') {
            return false;
        }
        return true;
    }

    function putCache(normUrl, html, finalUrl) {
        if (!normUrl || !html) return;
        if (pageCache.has(normUrl)) {
            pageCache.delete(normUrl);
        }
        pageCache.set(normUrl, {
            html: html,
            finalUrl: finalUrl || normUrl,
            timestamp: Date.now()
        });
        while (pageCache.size > MAX_CACHE_ENTRIES) {
            var oldestKey = pageCache.keys().next().value;
            pageCache.delete(oldestKey);
        }
    }

    function clearCache() {
        pageCache.clear();
    }

    // Intercept global POST fetches so mutating AJAX calls also invalidate stale GET cache
    var nativeFetch = window.fetch ? window.fetch.bind(window) : null;
    if (nativeFetch) {
        window.fetch = function (input, init) {
            var method = (init && init.method ? String(init.method) : '').toUpperCase();
            if (method === 'POST' || method === 'PUT' || method === 'DELETE') {
                clearCache();
            }
            return nativeFetch.apply(window, arguments);
        };
    }

    function fetchPageHtml(normUrl, signal) {
        if (inflightFetches.has(normUrl) && !signal) {
            return inflightFetches.get(normUrl);
        }

        var promise = nativeFetch(normUrl, {
            method: 'GET',
            credentials: 'same-origin',
            headers: {
                'Accept': 'text/html,application/xhtml+xml',
                'X-PayHub-Instant': '1'
            },
            signal: signal
        }).then(function (resp) {
            var ct = (resp.headers.get('content-type') || '').toLowerCase();
            if (!resp.ok && resp.status !== 200) {
                return null;
            }
            if (ct.indexOf('text/html') === -1) {
                return null;
            }
            var finalUrl = resp.url || normUrl;
            try {
                var finalObj = new URL(finalUrl, window.location.href);
                if (finalObj.origin !== window.location.origin || isDeniedPath(finalObj)) {
                    return null;
                }
            } catch (e) {
                return null;
            }
            return resp.text().then(function (html) {
                if (!html || html.indexOf('<body') === -1) {
                    return null;
                }
                var finalNorm = normalizeUrl(finalUrl) || normUrl;
                putCache(normUrl, html, finalUrl);
                if (finalNorm !== normUrl) {
                    putCache(finalNorm, html, finalUrl);
                }
                return { html: html, finalUrl: finalUrl };
            });
        }).catch(function () {
            return null;
        }).finally(function () {
            if (!signal) {
                inflightFetches.delete(normUrl);
            }
        });

        if (!signal) {
            inflightFetches.set(normUrl, promise);
        }
        return promise;
    }

    function pumpPrefetchQueue() {
        while (activePrefetches < PREFETCH_CONCURRENCY && prefetchQueue.length > 0) {
            var nextUrl = prefetchQueue.shift();
            var existing = pageCache.get(nextUrl);
            if (existing && (Date.now() - existing.timestamp) < CACHE_TTL_MS) {
                continue;
            }
            if (inflightFetches.has(nextUrl)) {
                continue;
            }
            activePrefetches++;
            fetchPageHtml(nextUrl).finally(function () {
                activePrefetches = Math.max(0, activePrefetches - 1);
                pumpPrefetchQueue();
            });
        }
    }

    function enqueuePrefetch(rawHref, highPriority) {
        var norm = normalizeUrl(rawHref);
        if (!norm || norm === normalizeUrl(window.location.href)) {
            return;
        }
        var cached = pageCache.get(norm);
        if (cached && (Date.now() - cached.timestamp) < CACHE_TTL_MS) {
            return;
        }
        var idx = prefetchQueue.indexOf(norm);
        if (highPriority) {
            if (idx !== -1) prefetchQueue.splice(idx, 1);
            prefetchQueue.unshift(norm);
        } else if (idx === -1) {
            prefetchQueue.push(norm);
        }
        pumpPrefetchQueue();
    }

    function warmMenuLinks() {
        var selectors = 'aside a[href], header a[href], nav a[href], footer a[href], [data-instant-prefetch]';
        var links = document.querySelectorAll(selectors);
        links.forEach(function (a) {
            if (isEligibleAnchor(a)) {
                enqueuePrefetch(a.href, false);
            }
        });
    }

    function destroyActiveCharts() {
        if (!window.Chart) return;
        document.querySelectorAll('canvas').forEach(function (cv) {
            try {
                if (typeof window.Chart.getChart === 'function') {
                    var inst = window.Chart.getChart(cv);
                    if (inst) inst.destroy();
                }
            } catch (e) {}
        });
    }

    function syncHeadAssets(newDoc) {
        if (newDoc.title) {
            document.title = newDoc.title;
        }

        // Sync missing stylesheets
        var existingLinks = new Set();
        document.head.querySelectorAll('link[rel="stylesheet"][href]').forEach(function (lnk) {
            try {
                existingLinks.add(new URL(lnk.getAttribute('href'), window.location.href).href);
            } catch (e) {}
        });
        newDoc.head.querySelectorAll('link[rel="stylesheet"][href]').forEach(function (lnk) {
            try {
                var absHref = new URL(lnk.getAttribute('href'), window.location.href).href;
                if (!existingLinks.has(absHref)) {
                    var cloneLink = document.createElement('link');
                    cloneLink.rel = 'stylesheet';
                    cloneLink.href = absHref;
                    document.head.appendChild(cloneLink);
                }
            } catch (e) {}
        });

        // Replace page-scoped inline styles in head cleanly (skip transient pre-paint device cloak)
        document.head.querySelectorAll('style[data-ph-dynamic-style], style#ph-dev-cloak').forEach(function (st) {
            st.remove();
        });
        newDoc.head.querySelectorAll('style').forEach(function (st) {
            if (st.id === 'ph-dev-cloak' || st.hasAttribute('data-ph-no-sync')) {
                return;
            }
            var cloneStyle = document.createElement('style');
            cloneStyle.setAttribute('data-ph-dynamic-style', '1');
            cloneStyle.textContent = st.textContent;
            document.head.appendChild(cloneStyle);
        });

        // Load any missing external <script src="..."> in <head> (e.g. Chart.js when moving from public site into dashboard)
        var loadPromises = [];
        newDoc.head.querySelectorAll('script[src]').forEach(function (scr) {
            var rawSrc = scr.getAttribute('src') || '';
            var absSrc;
            try {
                absSrc = new URL(rawSrc, window.location.href).href;
            } catch (e) {
                return;
            }
            if (loadedScriptUrls.has(absSrc)) {
                return;
            }
            // Skip duplicate CDN versions if global already present
            if (absSrc.indexOf('alpinejs') !== -1 && window.Alpine) {
                loadedScriptUrls.add(absSrc);
                return;
            }
            if (absSrc.indexOf('lucide') !== -1 && window.lucide) {
                loadedScriptUrls.add(absSrc);
                return;
            }
            if (absSrc.indexOf('chart.js') !== -1 && window.Chart) {
                loadedScriptUrls.add(absSrc);
                return;
            }
            if (absSrc.indexOf('tailwindcss') !== -1) {
                loadedScriptUrls.add(absSrc);
                return;
            }

            loadedScriptUrls.add(absSrc);
            loadPromises.push(new Promise(function (resolve) {
                var el = document.createElement('script');
                el.src = absSrc;
                el.onload = function () { resolve(); };
                el.onerror = function () { resolve(); };
                document.head.appendChild(el);
            }));
        });

        return loadPromises.length ? Promise.all(loadPromises) : Promise.resolve();
    }

    /**
     * Wraps inline page scripts inside a fresh IIFE so top-level `const`/`let` declarations
     * never collide across repeated visits, while hoisting named top-level functions (such as
     * Alpine x-data factories like `transactionReport` or `merchantDirectoryController`) onto `window`.
     */
    function buildSafeInlineScriptCode(rawCode) {
        var fnNames = [];
        var fnRegex = /(?:^|\n)[ \t]*(?:async\s+)?function\s+([A-Za-z_$][A-Za-z0-9_$]*)\s*\(/g;
        var match;
        while ((match = fnRegex.exec(rawCode)) !== null) {
            var name = match[1];
            if (fnNames.indexOf(name) === -1) {
                fnNames.push(name);
            }
        }
        var exportsTail = fnNames.map(function (fn) {
            return 'if (typeof ' + fn + ' === "function") { window[' + JSON.stringify(fn) + '] = ' + fn + '; }';
        }).join('\n');

        return '(function(){\n' + rawCode + '\n' + exportsTail + '\n})();';
    }

    function executeBodyScripts(scriptSnapshots, pendingDomReadyCallbacks) {
        var origDocAddListener = document.addEventListener.bind(document);
        var origWinAddListener = window.addEventListener.bind(window);

        // Intercept alpine:init (run immediately so Alpine.data factories register before initTree)
        // and DOMContentLoaded (queue until right after Alpine.initTree finishes rendering canvases/templates)
        document.addEventListener = function (type, listener, options) {
            if (type === 'alpine:init' && typeof listener === 'function' && window.Alpine) {
                try { listener(); } catch (err) { console.error('[PayHub InstantNav alpine:init]', err); }
                return;
            }
            if (type === 'DOMContentLoaded' && typeof listener === 'function') {
                pendingDomReadyCallbacks.push(listener);
                return;
            }
            return origDocAddListener(type, listener, options);
        };

        window.addEventListener = function (type, listener, options) {
            if (type === 'load' && typeof listener === 'function') {
                pendingDomReadyCallbacks.push(listener);
                return;
            }
            return origWinAddListener(type, listener, options);
        };

        trackingIntervals = true;
        var chain = Promise.resolve();
        scriptSnapshots.forEach(function (snap) {
            chain = chain.then(function () {
                if (snap.src) {
                    var absSrc;
                    try { absSrc = new URL(snap.src, window.location.href).href; } catch (e) { return; }
                    if (
                        (absSrc.indexOf('lucide') !== -1 && window.lucide) ||
                        (absSrc.indexOf('alpinejs') !== -1 && window.Alpine) ||
                        (absSrc.indexOf('instant-nav.js') !== -1) ||
                        (absSrc.indexOf('upload-shield.js') !== -1)
                    ) {
                        return;
                    }
                    return new Promise(function (resolve) {
                        var s = document.createElement('script');
                        s.src = absSrc;
                        s.onload = function () { resolve(); };
                        s.onerror = function () { resolve(); };
                        document.body.appendChild(s);
                    });
                } else if (snap.code && snap.code.trim() !== '') {
                    var inlineEl = document.createElement('script');
                    inlineEl.textContent = buildSafeInlineScriptCode(snap.code);
                    document.body.appendChild(inlineEl);
                    inlineEl.remove();
                }
            });
        });

        return chain.finally(function () {
            document.addEventListener = origDocAddListener;
            window.addEventListener = origWinAddListener;
        });
    }

    function ensureNavStoreUnified() {
        if (!window.Alpine || typeof window.Alpine.store !== 'function') return;
        var nav = window.Alpine.store('nav');
        if (!nav) {
            window.Alpine.store('nav', {
                mobileMenuOpen: false,
                desktopCollapsed: false,
                open: function () {
                    if (window.innerWidth < 768) this.mobileMenuOpen = true;
                    else this.desktopCollapsed = false;
                },
                close: function () {
                    if (window.innerWidth < 768) this.mobileMenuOpen = false;
                    else this.desktopCollapsed = true;
                },
                toggle: function () {
                    if (window.innerWidth < 768) this.mobileMenuOpen = !this.mobileMenuOpen;
                    else this.desktopCollapsed = !this.desktopCollapsed;
                }
            });
        } else {
            nav.mobileMenuOpen = false;
            if (typeof nav.desktopCollapsed === 'undefined') nav.desktopCollapsed = false;
            if (typeof nav.open !== 'function') {
                nav.open = function () {
                    if (window.innerWidth < 768) this.mobileMenuOpen = true;
                    else this.desktopCollapsed = false;
                };
            }
            if (typeof nav.close !== 'function') {
                nav.close = function () {
                    if (window.innerWidth < 768) this.mobileMenuOpen = false;
                    else this.desktopCollapsed = true;
                };
            }
        }
    }

    function swapDocument(htmlText, targetUrl, pushHistory, restoreScrollPos) {
        var parser = new DOMParser();
        var newDoc = parser.parseFromString(htmlText, 'text/html');
        if (!newDoc || !newDoc.body) {
            window.location.href = targetUrl;
            return Promise.resolve();
        }

        // Save current scroll position before leaving
        var prevNorm = normalizeUrl(window.location.href);
        if (prevNorm) {
            var mainScroller = document.querySelector('main > div.overflow-y-auto');
            scrollPositions.set(prevNorm, {
                x: window.scrollX || 0,
                y: mainScroller ? mainScroller.scrollTop : (window.scrollY || 0),
                innerScroller: !!mainScroller
            });
        }

        // Extract body scripts before adopting body so browser doesn't skip or mis-order them
        var scriptSnapshots = [];
        newDoc.body.querySelectorAll('script').forEach(function (scr) {
            var typeAttr = (scr.getAttribute('type') || '').toLowerCase();
            if (typeAttr && typeAttr !== 'text/javascript' && typeAttr !== 'application/javascript') {
                return; // Keep JSON data blocks untouched in DOM
            }
            scriptSnapshots.push({
                src: scr.getAttribute('src') || '',
                code: scr.textContent || ''
            });
            scr.remove();
        });

        var hadAlpineBefore = !!window.Alpine;

        // Update URL BEFORE script execution so relative fetch('./ajax-...') resolves against new directory
        if (pushHistory) {
            window.history.pushState({ phInstant: true, url: targetUrl }, '', targetUrl);
        } else {
            window.history.replaceState({ phInstant: true, url: targetUrl }, '', targetUrl);
        }

        return syncHeadAssets(newDoc).then(function () {
            clearTrackedIntervals();
            destroyActiveCharts();

            var adoptedBody = document.adoptNode(newDoc.body);

            if (hadAlpineBefore && window.Alpine) {
                try {
                    if (typeof window.Alpine.destroyTree === 'function') {
                        window.Alpine.destroyTree(document.body);
                    }
                } catch (e) {}

                ensureNavStoreUnified();

                if (typeof window.Alpine.mutateDom === 'function') {
                    window.Alpine.mutateDom(function () {
                        document.body.replaceWith(adoptedBody);
                    });
                } else {
                    document.body.replaceWith(adoptedBody);
                }
            } else {
                document.body.replaceWith(adoptedBody);
                ensureNavStoreUnified();
            }

            var pendingDomReady = [];
            return executeBodyScripts(scriptSnapshots, pendingDomReady).then(function () {
                if (hadAlpineBefore && window.Alpine && typeof window.Alpine.initTree === 'function') {
                    try {
                        window.Alpine.initTree(document.body);
                    } catch (err) {
                        console.error('[PayHub InstantNav initTree]', err);
                    }
                }

                pendingDomReady.forEach(function (fn) {
                    try { fn(); } catch (err) { console.error('[PayHub InstantNav DOMReady]', err); }
                });
                trackingIntervals = false;

                if (window.lucide && typeof window.lucide.createIcons === 'function') {
                    try { window.lucide.createIcons(); } catch (e) {}
                }

                // Restore scroll or jump to hash / top
                var newMainScroller = document.querySelector('main > div.overflow-y-auto');
                var hash = '';
                try { hash = new URL(targetUrl, window.location.href).hash; } catch (e) {}

                if (restoreScrollPos) {
                    if (restoreScrollPos.innerScroller && newMainScroller) {
                        newMainScroller.scrollTop = restoreScrollPos.y || 0;
                    } else {
                        window.scrollTo(restoreScrollPos.x || 0, restoreScrollPos.y || 0);
                    }
                } else if (hash && hash.length > 1) {
                    var hashTarget = document.getElementById(hash.slice(1)) || document.querySelector(hash);
                    if (hashTarget) {
                        hashTarget.scrollIntoView();
                    }
                } else {
                    if (newMainScroller) newMainScroller.scrollTop = 0;
                    window.scrollTo(0, 0);
                }

                document.dispatchEvent(new CustomEvent('payhub:page-load', { detail: { url: targetUrl } }));

                // Warm up newly visible navigation links in idle background
                setTimeout(warmMenuLinks, 80);
            });
        });
    }

    function navigateTo(rawHref, options) {
        options = options || {};
        var pushHistory = options.pushHistory !== false;
        var targetObj;
        try {
            targetObj = new URL(rawHref, window.location.href);
        } catch (e) {
            window.location.href = rawHref;
            return;
        }

        if (targetObj.origin !== window.location.origin || isDeniedPath(targetObj)) {
            window.location.href = targetObj.href;
            return;
        }

        var normTarget = normalizeUrl(targetObj.href);
        var mySeq = ++navSequence;

        if (activeNavController) {
            try { activeNavController.abort(); } catch (e) {}
            activeNavController = null;
        }

        var cached = normTarget ? pageCache.get(normTarget) : null;
        var now = Date.now();

        // FAST PATH (0ms): Serve immediately from memory cache!
        if (cached && (now - cached.timestamp) < CACHE_TTL_MS) {
            finishProgress();
            var resolvedUrl = targetObj.hash ? (normalizeUrl(cached.finalUrl) + targetObj.hash) : cached.finalUrl;
            swapDocument(cached.html, resolvedUrl, pushHistory, options.restoreScroll || null);

            // Quietly refresh cache entry in background if older than STALE_REVALIDATE_MS
            if ((now - cached.timestamp) > STALE_REVALIDATE_MS) {
                fetchPageHtml(normTarget);
            }
            return;
        }

        // UN-PREFETCHED PATH: Fetch immediately with abort controller and swap without reload
        var controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
        activeNavController = controller;
        startProgressDelayed();

        fetchPageHtml(normTarget, controller ? controller.signal : undefined).then(function (result) {
            if (mySeq !== navSequence) {
                return;
            }
            finishProgress();
            activeNavController = null;

            if (!result || !result.html) {
                window.location.href = targetObj.href;
                return;
            }

            var resolvedUrl = targetObj.hash ? (normalizeUrl(result.finalUrl) + targetObj.hash) : result.finalUrl;
            return swapDocument(result.html, resolvedUrl, pushHistory, options.restoreScroll || null);
        });
    }

    // Warm current page's pristine server HTML in idle background so clicking Back to the initial page is also 0ms instant without DOM duplication
    function warmInitialPageHtml() {
        var curNorm = normalizeUrl(window.location.href);
        if (!curNorm) return;
        try {
            var curObj = new URL(curNorm);
            if (!isDeniedPath(curObj) && !pageCache.has(curNorm)) {
                prefetchQueue.push(curNorm);
                pumpPrefetchQueue();
            }
        } catch (e) {}
    }

    // Bind hover / touch / focus instant prefetch
    function handlePrefetchHint(e) {
        if (!e.target || typeof e.target.closest !== 'function') return;
        var a = e.target.closest('a[href]');
        if (a && isEligibleAnchor(a)) {
            enqueuePrefetch(a.href, true);
        }
    }

    document.addEventListener('pointerenter', handlePrefetchHint, true);
    document.addEventListener('touchstart', handlePrefetchHint, { capture: true, passive: true });
    document.addEventListener('focusin', handlePrefetchHint, true);

    // Intercept eligible link clicks for 0-second navigation
    document.addEventListener('click', function (e) {
        if (e.defaultPrevented) return;
        if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        if (!e.target || typeof e.target.closest !== 'function') return;

        var anchor = e.target.closest('a[href]');
        if (!anchor || !isEligibleAnchor(anchor)) {
            return;
        }

        e.preventDefault();
        navigateTo(anchor.href, { pushHistory: true });
    });

    // Clear cache on POST form submissions; intercept eligible GET filter forms seamlessly
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || form.tagName !== 'FORM') return;
        var method = (form.getAttribute('method') || 'GET').toUpperCase();

        if (method !== 'GET') {
            clearCache();
            return;
        }

        if (e.defaultPrevented || form.hasAttribute('data-no-instant')) return;
        var target = (form.getAttribute('target') || '').toLowerCase();
        if (target && target !== '_self') return;

        try {
            var actionHref = form.getAttribute('action') || window.location.pathname;
            var actionUrl = new URL(actionHref, window.location.href);
            if (actionUrl.origin !== window.location.origin || isDeniedPath(actionUrl)) {
                return;
            }
            var fd = new FormData(form);
            var params = new URLSearchParams();
            fd.forEach(function (val, key) {
                if (typeof val === 'string') {
                    params.append(key, val);
                }
            });
            actionUrl.search = params.toString();
            e.preventDefault();
            navigateTo(actionUrl.href, { pushHistory: true });
        } catch (err) {
            // Fall back to standard browser GET submit
        }
    });

    // Browser Back / Forward instant restoration
    window.addEventListener('popstate', function () {
        var norm = normalizeUrl(window.location.href);
        var savedPos = norm ? scrollPositions.get(norm) : null;
        navigateTo(window.location.href, {
            pushHistory: false,
            restoreScroll: savedPos || null
        });
    });

    function boot() {
        trackingIntervals = true;
        var runWarmup = function () {
            warmMenuLinks();
            warmInitialPageHtml();
        };
        if (typeof window.requestIdleCallback === 'function') {
            window.requestIdleCallback(runWarmup, { timeout: 400 });
        } else {
            setTimeout(runWarmup, 120);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }

    window.PayHubInstantNav = {
        navigate: navigateTo,
        prefetch: function (href) { enqueuePrefetch(href, true); },
        clearCache: clearCache
    };
})();
