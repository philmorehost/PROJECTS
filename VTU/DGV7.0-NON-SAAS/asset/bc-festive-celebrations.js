/* ============================================================================
   Automated Worldwide Festive Celebrations — Kinetic Canvas & Preview Runtime
   ============================================================================ */
(function () {
    'use strict';

    var prefersReduced = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);

    function createChristmasSnowEngine(stage, design) {
        var canvas = stage.querySelector('.bc-festive-canvas');
        if (!canvas || !canvas.getContext) return null;
        var ctx = canvas.getContext('2d');
        if (!ctx) return null;

        var isOverlay = stage.classList.contains('bc-festive-mode--overlay');
        var width = 0;
        var height = 0;
        var flakes = [];
        var rafId = 0;
        var timerId = 0;
        var destroyed = false;
        var targetWind = 0;
        var currentWind = 0;
        var gustBoost = 0;
        var resizeObserver = null;

        function resize() {
            var rect = stage.getBoundingClientRect();
            var nextW = isOverlay
                ? Math.max(220, Math.floor(window.innerWidth || document.documentElement.clientWidth || rect.width || 1000))
                : Math.max(220, Math.floor(rect.width || window.innerWidth || 1000));
            var nextH = isOverlay
                ? Math.max(240, Math.floor(window.innerHeight || document.documentElement.clientHeight || rect.height || 640))
                : Math.max(180, Math.floor(rect.height || window.innerHeight || 600));
            var grew = (nextW > width + 40) || (nextH > height + 40);
            width = nextW;
            height = nextH;
            var dpr = Math.min(window.devicePixelRatio || 1, 2);
            canvas.width = width * dpr;
            canvas.height = height * dpr;
            ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
            if (grew && flakes.length) {
                initFlakes();
            }
        }

        function spawnFlake(randomY) {
            if (design === 'design_1') {
                return {
                    x: Math.random() * width,
                    y: randomY ? Math.random() * height : -12,
                    r: Math.random() * 2.8 + 1.3,
                    vy: Math.random() * 0.85 + 0.4,
                    vx: (Math.random() - 0.5) * 0.45,
                    o: Math.random() * 0.48 + 0.34,
                    phase: Math.random() * Math.PI * 2,
                    layer: 1,
                    isWarmOrb: false
                };
            }
            var r = Math.random();
            var layer = r < 0.55 ? 0 : (r < 0.88 ? 1 : 2);
            var isWarmOrb = layer === 2 && Math.random() < 0.45;
            return {
                x: Math.random() * width,
                y: randomY ? Math.random() * height : -20,
                r: layer === 0 ? Math.random() * 1.5 + 0.9 : (layer === 1 ? Math.random() * 2.4 + 1.5 : Math.random() * 11 + 5.5),
                vy: layer === 0 ? Math.random() * 0.48 + 0.28 : (layer === 1 ? Math.random() * 0.9 + 0.52 : Math.random() * 1.15 + 0.68),
                vx: 0,
                o: layer === 0 ? Math.random() * 0.4 + 0.28 : (layer === 1 ? Math.random() * 0.48 + 0.36 : Math.random() * 0.2 + 0.1),
                phase: Math.random() * Math.PI * 2,
                spin: Math.random() * 0.016 + 0.005,
                layer: layer,
                isWarmOrb: isWarmOrb
            };
        }

        function initFlakes() {
            flakes = [];
            var count = design === 'design_1'
                ? (width < 768 ? 52 : 90)
                : (width < 768 ? 60 : 112);
            for (var i = 0; i < count; i++) {
                flakes.push(spawnFlake(true));
            }
        }

        function drawCrispFlake(x, y, r, alpha) {
            ctx.beginPath();
            ctx.arc(x, y, r, 0, Math.PI * 2);
            if (isOverlay) {
                ctx.fillStyle = 'rgba(255, 255, 255, ' + Math.min(0.95, alpha + 0.18) + ')';
                ctx.fill();
                ctx.lineWidth = 0.75;
                ctx.strokeStyle = 'rgba(79, 70, 229, ' + (alpha * 0.36) + ')';
                ctx.stroke();
            } else {
                ctx.fillStyle = 'rgba(255, 250, 238, ' + alpha + ')';
                ctx.fill();
            }
        }

        function scheduleNext() {
            if (destroyed) return;
            if (window.requestAnimationFrame) {
                rafId = window.requestAnimationFrame(step);
            } else {
                timerId = window.setTimeout(step, 16);
            }
        }

        function step() {
            if (destroyed) return;
            ctx.clearRect(0, 0, width, height);

            if (design === 'design_1') {
                for (var i = 0; i < flakes.length; i++) {
                    var f = flakes[i];
                    f.phase += 0.014;
                    f.x += f.vx + Math.sin(f.phase) * 0.28 + gustBoost * 0.5;
                    f.y += f.vy;

                    if (f.y > height + 12) flakes[i] = spawnFlake(false);
                    if (f.x > width + 12) f.x = -10;
                    if (f.x < -12) f.x = width + 10;

                    drawCrispFlake(f.x, f.y, f.r, f.o);
                }
                gustBoost *= 0.95;
            } else {
                currentWind += (targetWind + gustBoost - currentWind) * 0.035;
                gustBoost *= 0.96;

                for (var j = 0; j < flakes.length; j++) {
                    var d = flakes[j];
                    d.phase += d.spin || 0.01;
                    var parallax = d.layer === 0 ? 0.4 : (d.layer === 1 ? 1.0 : 1.7);
                    d.x += Math.sin(d.phase) * (0.4 * parallax) + currentWind * parallax;
                    d.y += d.vy + Math.abs(gustBoost) * 0.28 * parallax;

                    if (d.y > height + 25) flakes[j] = spawnFlake(false);
                    if (d.x > width + 25) d.x = -20;
                    if (d.x < -25) d.x = width + 20;

                    if (d.layer === 2) {
                        ctx.beginPath();
                        var grad = ctx.createRadialGradient(d.x, d.y, 0, d.x, d.y, d.r);
                        if (d.isWarmOrb) {
                            var rgb = isOverlay
                                ? '245, 158, 11'
                                : (design === 'design_2' ? '254, 243, 199' : '253, 224, 71');
                            grad.addColorStop(0, 'rgba(' + rgb + ', ' + (d.o * (isOverlay ? 1.65 : 1.45)) + ')');
                            grad.addColorStop(1, 'rgba(' + rgb + ', 0)');
                        } else {
                            var orbRgb = isOverlay ? '129, 140, 248' : '255, 255, 255';
                            grad.addColorStop(0, 'rgba(' + orbRgb + ', ' + (d.o * (isOverlay ? 1.45 : 1.3)) + ')');
                            grad.addColorStop(1, 'rgba(' + orbRgb + ', 0)');
                        }
                        ctx.fillStyle = grad;
                        ctx.arc(d.x, d.y, d.r, 0, Math.PI * 2);
                        ctx.fill();
                    } else {
                        drawCrispFlake(d.x, d.y, d.r, d.o);
                    }
                }
            }

            scheduleNext();
        }

        var onMouseMove = function (e) {
            if (width > 0) {
                targetWind = ((e.clientX / width) - 0.5) * 1.3;
            }
        };

        resize();
        initFlakes();
        step();

        window.addEventListener('resize', resize);
        window.addEventListener('load', resize);
        if (window.ResizeObserver && !isOverlay) {
            try {
                resizeObserver = new window.ResizeObserver(resize);
                resizeObserver.observe(stage);
            } catch (e) {}
        }
        if (design !== 'design_1') {
            window.addEventListener('mousemove', onMouseMove);
        }

        return {
            burst: function () { gustBoost = 3.2; },
            gust: function () { gustBoost = (Math.random() > 0.4 ? 1 : -1) * 4.5; },
            destroy: function () {
                destroyed = true;
                if (rafId && window.cancelAnimationFrame) window.cancelAnimationFrame(rafId);
                if (timerId) window.clearTimeout(timerId);
                if (resizeObserver) resizeObserver.disconnect();
                window.removeEventListener('resize', resize);
                window.removeEventListener('load', resize);
                window.removeEventListener('mousemove', onMouseMove);
            }
        };
    }

    function bindMobileAwarePropToggle(stage, propEl, closeBtn, toggleBtn, showLabel, hideLabel) {
        if (!propEl) return;
        function isMobileOverlay() {
            return window.innerWidth < 768 && stage.classList.contains('bc-festive-mode--overlay');
        }
        function syncLabel() {
            if (!toggleBtn) return;
            var dismissed = propEl.classList.contains('is-dismissed');
            var shownMobile = propEl.classList.contains('force-mobile-show');
            toggleBtn.textContent = (dismissed || (isMobileOverlay() && !shownMobile)) ? showLabel : hideLabel;
        }
        if (closeBtn) {
            closeBtn.addEventListener('click', function () {
                propEl.classList.add('is-dismissed');
                propEl.classList.remove('force-mobile-show');
                syncLabel();
            });
        }
        if (toggleBtn) {
            toggleBtn.addEventListener('click', function () {
                var mobile = isMobileOverlay();
                if (propEl.classList.contains('is-dismissed')) {
                    propEl.classList.remove('is-dismissed');
                    if (mobile) propEl.classList.add('force-mobile-show');
                } else if (mobile) {
                    propEl.classList.toggle('force-mobile-show');
                } else {
                    propEl.classList.add('is-dismissed');
                }
                syncLabel();
            });
            window.addEventListener('resize', syncLabel);
            syncLabel();
        }
    }

    function bindChristmasControls(stage, engine) {
        var design = stage.getAttribute('data-bc-design') || 'design_1';

        if (design === 'design_1') {
            var santa = stage.querySelector('[data-bcx-santa]');
            var closeSanta = stage.querySelector('[data-bcx-close-santa]');
            var toggleSanta = stage.querySelector('[data-bcx-toggle-santa]');
            var toggleGifts = stage.querySelector('[data-bcx-toggle-gifts]');
            var toggleDim = stage.querySelector('[data-bcx-toggle-dim]');

            bindMobileAwarePropToggle(stage, santa, closeSanta, toggleSanta, 'Show Santa', 'Hide Santa');
            if (toggleGifts) {
                toggleGifts.addEventListener('click', function () {
                    var bright = stage.classList.toggle('bright-gifts');
                    toggleGifts.textContent = bright ? 'Gifts: Bright Pulse' : 'Gifts: Glow Wave';
                });
            }
            if (toggleDim) {
                toggleDim.addEventListener('click', function () {
                    var dim = stage.classList.toggle('dim-ambience');
                    toggleDim.textContent = dim ? 'Candlelight: Dim' : 'Candlelight Dim';
                });
            }
            return;
        }

        // Design 2 & Design 3 shared dimmer & snow gust + wave cycles
        var waveBtn2 = stage.querySelector('[data-bcx-cycle-wave]');
        var waveBtn3 = stage.querySelector('[data-bcx-cycle-wave3]');
        var waveBtn = waveBtn2 || waveBtn3;
        var waveNames = waveBtn2
            ? ['Lights: Gentle Twinkle', 'Lights: Cascade Chase', 'Lights: Warm Pulse']
            : ['Wave: Gentle Twinkle', 'Wave: Festive Chase', 'Wave: Midnight Pulse'];
        var waveMode = 0;

        if (waveBtn) {
            waveBtn.addEventListener('click', function () {
                waveMode = (waveMode + 1) % waveNames.length;
                waveBtn.textContent = waveNames[waveMode];
                var nodes = stage.querySelectorAll('.ornament-node');
                for (var i = 0; i < nodes.length; i++) {
                    var n = nodes[i];
                    var idx = parseInt(n.getAttribute('data-bcx-idx') || String(i), 10);
                    if (waveMode === 0) {
                        n.style.setProperty('--cycle-dur', '4.2s');
                        n.style.setProperty('--cycle-delay', (-(idx * 0.36)).toFixed(2) + 's');
                    } else if (waveMode === 1) {
                        n.style.setProperty('--cycle-dur', '2.2s');
                        n.style.setProperty('--cycle-delay', waveBtn2 ? (-(idx * 0.22)).toFixed(2) + 's' : ((idx % 2 === 0 ? 0 : -1.1) + 's'));
                    } else {
                        n.style.setProperty('--cycle-dur', '5.5s');
                        n.style.setProperty('--cycle-delay', waveBtn2 ? ((idx % 2 === 0 ? 0 : -2.75) + 's') : (-(idx * 0.15)).toFixed(2) + 's');
                    }
                }
            });
        }

        var dimBtn = stage.querySelector('[data-bcx-toggle-dim]');
        if (dimBtn) {
            dimBtn.addEventListener('click', function () {
                var dimmed = stage.classList.toggle('lights-dim-mode');
                dimBtn.textContent = dimmed ? 'Bright' : 'Dim';
            });
        }

        var gustBtn = stage.querySelector('[data-bcx-gust]');
        if (gustBtn && engine && engine.gust) {
            gustBtn.addEventListener('click', function () {
                engine.gust();
            });
        }

        var tree = stage.querySelector('[data-bcx-tree]');
        var closeTree = stage.querySelector('[data-bcx-close-tree]');
        var toggleTree = stage.querySelector('[data-bcx-toggle-tree]');
        bindMobileAwarePropToggle(stage, tree, closeTree, toggleTree, 'Show Tree', 'Hide Tree');

        var mascot = stage.querySelector('[data-bcx-mascot]');
        var closeMascot = stage.querySelector('[data-bcx-close-mascot]');
        var toggleMascot = stage.querySelector('[data-bcx-toggle-mascot]');
        bindMobileAwarePropToggle(stage, mascot, closeMascot, toggleMascot, 'Show Spark', 'Hide Spark');
    }

    function getNewYearPair(stage) {
        var outAttr = parseInt(stage.getAttribute('data-bc-ny-outgoing') || '', 10);
        var inAttr = parseInt(stage.getAttribute('data-bc-ny-incoming') || '', 10);
        if (outAttr > 1900 && inAttr === outAttr + 1) {
            return { outgoing: outAttr, incoming: inAttr };
        }
        var now = new Date();
        var y = now.getFullYear();
        var m = now.getMonth() + 1;
        var d = now.getDate();
        if (m === 1 && d <= 15) {
            return { outgoing: y - 1, incoming: y };
        }
        return { outgoing: y, incoming: y + 1 };
    }

    function bindNewYearSharedControls(stage, engine) {
        var waveBtn = stage.querySelector('[data-bcny-cycle-wave]');
        var waveNames = ['Flags: Twinkle Wave', 'Flags: Festive Chase', 'Flags: Midnight Pulse'];
        var waveMode = 0;

        if (waveBtn) {
            waveBtn.addEventListener('click', function () {
                waveMode = (waveMode + 1) % waveNames.length;
                waveBtn.textContent = waveNames[waveMode];
                var nodes = stage.querySelectorAll('.ornament-node');
                for (var i = 0; i < nodes.length; i++) {
                    var n = nodes[i];
                    var idx = parseInt(n.getAttribute('data-bcny-idx') || String(i), 10);
                    if (waveMode === 0) {
                        n.style.setProperty('--cycle-dur', '4.2s');
                        n.style.setProperty('--cycle-delay', (-(idx * 0.36)).toFixed(2) + 's');
                    } else if (waveMode === 1) {
                        n.style.setProperty('--cycle-dur', '2.1s');
                        n.style.setProperty('--cycle-delay', ((idx % 2 === 0 ? 0 : -1.05) + 's'));
                    } else {
                        n.style.setProperty('--cycle-dur', '5.4s');
                        n.style.setProperty('--cycle-delay', (-(idx * 0.14)).toFixed(2) + 's');
                    }
                }
            });
        }

        var dimBtn = stage.querySelector('[data-bcny-toggle-dim]');
        var garland = stage.querySelector('.bc-ny-garland');
        if (dimBtn && garland) {
            dimBtn.addEventListener('click', function () {
                var dimmed = garland.classList.toggle('is-dimmed');
                dimBtn.textContent = dimmed ? 'Bright Glow' : 'Dim Glow';
            });
        }

        var mascot = stage.querySelector('[data-bcny-mascot]');
        var closeMascot = stage.querySelector('[data-bcny-close-mascot]');
        var toggleMascot = stage.querySelector('[data-bcny-toggle-mascot]');
        bindMobileAwarePropToggle(stage, mascot, closeMascot, toggleMascot, 'Show Spark', 'Hide Spark');

        var fwBtn = stage.querySelector('[data-bcny-fireworks]');
        if (fwBtn && engine && engine.launchBarrage) {
            fwBtn.addEventListener('click', function () {
                engine.launchBarrage(4);
            });
        }
    }

    function createNewYearEngine(stage, design) {
        var canvas = stage.querySelector('.bc-festive-canvas');
        if (!canvas || !canvas.getContext) return null;
        var ctx = canvas.getContext('2d');
        if (!ctx) return null;

        var years = getNewYearPair(stage);
        var outgoingYear = String(years.outgoing);
        var incomingYear = String(years.incoming);
        var isOverlay = stage.classList.contains('bc-festive-mode--overlay');

        var width = 0;
        var height = 0;
        var rafId = 0;
        var timerId = 0;
        var destroyed = false;
        var resizeObserver = null;
        var rockets = [];
        var sparks = [];
        var embers = [];
        var shards = [];
        var stars = [];
        var fwPalettes = [
            ['#ffd875', '#fef08a', '#ffffff'],
            ['#ff7eb3', '#fda4af', '#fef9c3'],
            ['#c084fc', '#e9d5ff', '#fde047'],
            ['#67e8f9', '#bfdbfe', '#ffffff'],
            ['#6ee7b7', '#fde68a', '#ffffff']
        ];

        function resize() {
            var rect = stage.getBoundingClientRect();
            var nextW = isOverlay
                ? Math.max(220, Math.floor(window.innerWidth || document.documentElement.clientWidth || rect.width || 1000))
                : Math.max(220, Math.floor(rect.width || window.innerWidth || 1000));
            var nextH = isOverlay
                ? Math.max(240, Math.floor(window.innerHeight || document.documentElement.clientHeight || rect.height || 640))
                : Math.max(240, Math.floor(rect.height || window.innerHeight || 420));
            var grew = (nextW > width + 40) || (nextH > height + 40);
            width = nextW;
            height = nextH;
            var dpr = Math.min(window.devicePixelRatio || 1, 2);
            canvas.width = width * dpr;
            canvas.height = height * dpr;
            ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
            if (grew || !stars.length) {
                initBackdropParticles();
            }
        }

        function initBackdropParticles() {
            stars = [];
            embers = [];
            var starCount = isOverlay ? 0 : (width < 768 ? 42 : 85);
            for (var s = 0; s < starCount; s++) {
                stars.push({
                    x: Math.random() * width,
                    y: Math.random() * height * 0.56,
                    r: 0.7 + Math.random() * 1.6,
                    phase: Math.random() * Math.PI * 2,
                    speed: 0.018 + Math.random() * 0.03
                });
            }
            var emberCount = width < 768 ? 24 : 46;
            for (var e = 0; e < emberCount; e++) {
                embers.push({
                    x: Math.random() * width,
                    y: Math.random() * height,
                    r: design === 'design_1' ? (1.2 + Math.random() * 2.4) : (2.2 + Math.random() * 5.2),
                    vy: -(0.35 + Math.random() * 0.9),
                    vx: (Math.random() - 0.5) * 0.4,
                    alpha: 0.28 + Math.random() * 0.52,
                    phase: Math.random() * Math.PI * 2,
                    hue: e % 3
                });
            }
        }

        function launchRocket(targetX, targetY) {
            var tx = (typeof targetX === 'number') ? targetX : width * (0.14 + Math.random() * 0.72);
            var ty = (typeof targetY === 'number') ? targetY : height * (0.14 + Math.random() * 0.34);
            var sx = tx + (Math.random() - 0.5) * 70;
            var sy = height + 10;
            var pal = fwPalettes[Math.floor(Math.random() * fwPalettes.length)];
            var frames = 28 + Math.floor(Math.random() * 14);
            rockets.push({
                x: sx,
                y: sy,
                vx: (tx - sx) / frames,
                vy: (ty - sy) / frames,
                framesLeft: frames,
                pal: pal
            });
        }

        function explodeFirework(cx, cy, pal) {
            var count = width < 768 ? 28 : 44;
            for (var i = 0; i < count; i++) {
                var angle = (Math.PI * 2 * i) / count + (Math.random() - 0.5) * 0.16;
                var speed = 1.6 + Math.random() * 3.8;
                sparks.push({
                    x: cx,
                    y: cy,
                    px: cx,
                    py: cy,
                    vx: Math.cos(angle) * speed,
                    vy: Math.sin(angle) * speed,
                    alpha: 1,
                    decay: 0.015 + Math.random() * 0.014,
                    size: 1.8 + Math.random() * 2.1,
                    color: pal[i % pal.length]
                });
            }
        }

        function launchBarrage(n) {
            var total = n || 3;
            for (var i = 0; i < total; i++) {
                (function (delayIdx) {
                    window.setTimeout(function () {
                        if (!destroyed) launchRocket();
                    }, delayIdx * 170);
                })(i);
            }
        }

        function updateAndDrawEmbers() {
            for (var i = 0; i < embers.length; i++) {
                var e = embers[i];
                e.phase += 0.025;
                e.x += e.vx + Math.sin(e.phase) * 0.3;
                e.y += e.vy;
                if (e.y < -18) {
                    e.y = height + 14;
                    e.x = Math.random() * width;
                }
                if (e.x < -20) e.x = width + 18;
                if (e.x > width + 20) e.x = -18;

                var color = e.hue === 0
                    ? 'rgba(254, 240, 138, ' + e.alpha + ')'
                    : (e.hue === 1
                        ? 'rgba(196, 181, 253, ' + (e.alpha * 0.85) + ')'
                        : 'rgba(248, 250, 252, ' + (e.alpha * 0.78) + ')');

                ctx.beginPath();
                ctx.arc(e.x, e.y, e.r, 0, Math.PI * 2);
                ctx.fillStyle = color;
                ctx.fill();
                if (isOverlay) {
                    ctx.lineWidth = 0.75;
                    ctx.strokeStyle = 'rgba(124, 58, 237, ' + (e.alpha * 0.35) + ')';
                    ctx.stroke();
                }
            }
        }

        function updateAndDrawFireworks() {
            for (var r = rockets.length - 1; r >= 0; r--) {
                var rk = rockets[r];
                rk.x += rk.vx;
                rk.y += rk.vy;
                rk.framesLeft--;
                ctx.beginPath();
                ctx.arc(rk.x, rk.y, 2.4, 0, Math.PI * 2);
                ctx.fillStyle = rk.pal[0];
                ctx.fill();
                if (rk.framesLeft <= 0) {
                    explodeFirework(rk.x, rk.y, rk.pal);
                    rockets.splice(r, 1);
                }
            }
            for (var s = sparks.length - 1; s >= 0; s--) {
                var sp = sparks[s];
                sp.px = sp.x;
                sp.py = sp.y;
                sp.x += sp.vx;
                sp.y += sp.vy;
                sp.vx *= 0.975;
                sp.vy = sp.vy * 0.975 + 0.048;
                sp.alpha -= sp.decay;
                if (sp.alpha <= 0.02) {
                    sparks.splice(s, 1);
                    continue;
                }
                ctx.save();
                ctx.globalAlpha = sp.alpha;
                ctx.strokeStyle = sp.color;
                ctx.lineWidth = sp.size;
                ctx.lineCap = 'round';
                ctx.beginPath();
                ctx.moveTo(sp.px, sp.py);
                ctx.lineTo(sp.x, sp.y);
                ctx.stroke();
                if (isOverlay) {
                    ctx.strokeStyle = 'rgba(49, 27, 158, 0.32)';
                    ctx.lineWidth = sp.size + 1.4;
                    ctx.stroke();
                }
                ctx.restore();
            }
        }

        function scheduleNext() {
            if (destroyed) return;
            if (window.requestAnimationFrame) {
                rafId = window.requestAnimationFrame(step);
            } else {
                timerId = window.setTimeout(step, 16);
            }
        }

        // Design-specific state & loop timers
        var tick = 0;
        var cycleStart = Date.now();
        var arrivedFlag = false;
        var lastLoopIdx = -1;

        var arrivalBanner = stage.querySelector('[data-bcny-arrival]');
        var hudStatus = stage.querySelector('[data-bcny-hud-status]');
        var bubbleEl = stage.querySelector('[data-bcny-bubble]');
        var garlandEl = stage.querySelector('.bc-ny-garland');

        // Design 1: Horizon Highway Walker
        function drawDesign1Scene(now) {
            var elapsed = (now - cycleStart) % 9800;
            var loopIdx = Math.floor((now - cycleStart) / 9800);
            if (loopIdx !== lastLoopIdx) {
                lastLoopIdx = loopIdx;
                arrivedFlag = false;
                if (arrivalBanner) arrivalBanner.classList.remove('is-visible');
                if (garlandEl) garlandEl.classList.remove('is-celebrating');
            }

            // Walk progress 0 -> 1 over first 5200ms, celebrate incoming until 9800ms, then loop back to outgoing
            var walkP = Math.min(1, elapsed / 5200);
            var isArrived = walkP >= 0.86;
            if (isArrived && !arrivedFlag) {
                arrivedFlag = true;
                if (arrivalBanner) arrivalBanner.classList.add('is-visible');
                if (garlandEl) garlandEl.classList.add('is-celebrating');
                launchBarrage(4);
            }
            if (hudStatus) {
                hudStatus.textContent = isArrived
                    ? ('Happy New Year ' + incomingYear + '! Celebration active')
                    : ('Walking from ' + outgoingYear + ' toward ' + incomingYear + '…');
            }
            if (bubbleEl) {
                bubbleEl.innerHTML = isArrived
                    ? ('<strong>Happy New Year ' + incomingYear + '!</strong> Stepping boldly ahead!')
                    : ('<strong>Hi, I’m Spark!</strong> Walking from ' + outgoingYear + ' into <span class="bc-ny-gold-txt">' + incomingYear + '</span>!');
            }

            // Twinkling stars in preview/inline
            for (var s = 0; s < stars.length; s++) {
                var st = stars[s];
                st.phase += st.speed;
                var sa = 0.25 + 0.65 * (0.5 + 0.5 * Math.sin(st.phase));
                ctx.beginPath();
                ctx.arc(st.x, st.y, st.r, 0, Math.PI * 2);
                ctx.fillStyle = 'rgba(255, 250, 232, ' + sa + ')';
                ctx.fill();
            }

            var cx = width * 0.5;
            var isCompact = width < 768;
            var hy = isOverlay
                ? (isCompact ? height * 0.54 : height * 0.64)
                : (isCompact ? height * 0.44 : height * 0.56);
            var by = height;
            var halfTop = Math.max(16, width * 0.022);
            var halfBot = Math.min(width * 0.36, 340);

            // Distant glowing horizon beacon ring
            var ringR = Math.max(22, Math.min(width, height) * 0.055) * (isArrived ? 1.15 : 1);
            var hGlow = ctx.createRadialGradient(cx, hy, 2, cx, hy, ringR * 2.6);
            hGlow.addColorStop(0, isArrived ? 'rgba(254, 240, 138, 0.72)' : 'rgba(253, 224, 71, 0.45)');
            hGlow.addColorStop(1, 'rgba(253, 224, 71, 0)');
            ctx.fillStyle = hGlow;
            ctx.beginPath();
            ctx.arc(cx, hy, ringR * 2.6, 0, Math.PI * 2);
            ctx.fill();

            ctx.beginPath();
            ctx.arc(cx, hy, ringR, Math.PI, 0);
            ctx.strokeStyle = 'rgba(254, 240, 138, 0.85)';
            ctx.lineWidth = 2.5;
            ctx.stroke();

            // Perspective highway surface
            ctx.save();
            ctx.beginPath();
            ctx.moveTo(cx - halfTop, hy);
            ctx.lineTo(cx + halfTop, hy);
            ctx.lineTo(cx + halfBot, by);
            ctx.lineTo(cx - halfBot, by);
            ctx.closePath();
            var roadGrad = ctx.createLinearGradient(0, hy, 0, by);
            roadGrad.addColorStop(0, isOverlay ? 'rgba(22, 16, 62, 0.76)' : 'rgba(20, 26, 56, 0.88)');
            roadGrad.addColorStop(1, isOverlay ? 'rgba(12, 9, 38, 0.86)' : 'rgba(8, 11, 24, 0.96)');
            ctx.fillStyle = roadGrad;
            ctx.fill();

            // Golden highway side rails
            ctx.strokeStyle = 'rgba(253, 224, 71, 0.78)';
            ctx.lineWidth = 2;
            ctx.beginPath();
            ctx.moveTo(cx - halfTop, hy);
            ctx.lineTo(cx - halfBot, by);
            ctx.moveTo(cx + halfTop, hy);
            ctx.lineTo(cx + halfBot, by);
            ctx.stroke();

            // Scrolling center dashes
            var dashOffset = (tick * 0.018) % 1;
            for (var d = 0; d < 8; d++) {
                var t0 = ((d + dashOffset) / 8);
                var t1 = Math.min(1, t0 + 0.055);
                var p0 = t0 * t0;
                var p1 = t1 * t1;
                var y0 = hy + (by - hy) * p0;
                var y1 = hy + (by - hy) * p1;
                ctx.strokeStyle = 'rgba(254, 240, 138, ' + (0.25 + 0.65 * p0) + ')';
                ctx.lineWidth = 1.5 + 3.5 * p0;
                ctx.beginPath();
                ctx.moveTo(cx, y0);
                ctx.lineTo(cx, y1);
                ctx.stroke();
            }

            // Sweeping golden wave ribbon
            ctx.beginPath();
            for (var rx = cx - halfBot * 0.9; rx <= cx + halfBot * 0.9; rx += 10) {
                var norm = (rx - cx) / (halfBot * 0.9);
                var ry = hy + (by - hy) * 0.58 + Math.sin(norm * 3.5 + tick * 0.05) * 10;
                if (rx === cx - halfBot * 0.9) ctx.moveTo(rx, ry);
                else ctx.lineTo(rx, ry);
            }
            ctx.strokeStyle = 'rgba(251, 191, 36, 0.45)';
            ctx.lineWidth = 2.4;
            ctx.stroke();

            // Perspective road year text transitioning outgoing <-> incoming
            var showYear = isArrived ? incomingYear : outgoingYear;
            var yearY = hy + (by - hy) * (isCompact ? 0.42 : 0.72);
            ctx.font = '900 ' + Math.round(Math.min(34, Math.max(18, width * 0.026))) + 'px Georgia, serif';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillStyle = isArrived ? '#fef08a' : '#e2e8f0';
            ctx.fillText(showYear, cx, yearY);

            // Animated silhouette walker striding toward the horizon
            var walkerProgress = walkP;
            var wDepth = 1 - walkerProgress * 0.72;
            var wy = hy + (by - hy) * (0.86 - walkerProgress * 0.74);
            var wScale = Math.max(0.28, wDepth * (isOverlay ? 0.68 : 0.85));
            var stride = Math.sin(tick * 0.16) * 8 * wScale;

            ctx.save();
            ctx.translate(cx, wy);
            ctx.fillStyle = '#0f0a2a';
            ctx.strokeStyle = '#fde047';
            ctx.lineWidth = 1.4;
            // Head
            ctx.beginPath();
            ctx.arc(0, -34 * wScale, 6 * wScale, 0, Math.PI * 2);
            ctx.fill();
            ctx.stroke();
            // Torso
            ctx.beginPath();
            ctx.moveTo(0, -28 * wScale);
            ctx.lineTo(0, -10 * wScale);
            // Legs
            ctx.moveTo(0, -10 * wScale);
            ctx.lineTo(-stride, 4 * wScale);
            ctx.moveTo(0, -10 * wScale);
            ctx.lineTo(stride, 4 * wScale);
            // Arms
            ctx.moveTo(0, -24 * wScale);
            ctx.lineTo(stride * 0.75, -14 * wScale);
            ctx.moveTo(0, -24 * wScale);
            ctx.lineTo(-stride * 0.75, -14 * wScale);
            ctx.lineWidth = Math.max(2, 3.2 * wScale);
            ctx.lineCap = 'round';
            ctx.stroke();
            ctx.restore();
            ctx.restore();

            if (isArrived && tick % 46 === 0) {
                launchRocket();
            }
        }

        // Design 2: Egg Hatch Evolution
        var eggStage = stage.querySelector('[data-bcny-egg-stage]');
        var eggPhaseText = stage.querySelector('[data-bcny-phase-text]');
        var watermarkEl = stage.querySelector('[data-bcny-watermark]');
        var eggPhase = 'wobble';

        function spawnEggShards() {
            var cx = width * 0.5;
            var cy = isOverlay ? height - 180 : height * 0.54;
            var shardColors = ['#e9d5ff', '#a78bfa', '#fde047', '#f59e0b', '#ffffff'];
            for (var i = 0; i < 24; i++) {
                var ang = Math.random() * Math.PI * 2;
                var spd = 2.4 + Math.random() * 5.2;
                shards.push({
                    x: cx,
                    y: cy,
                    vx: Math.cos(ang) * spd,
                    vy: Math.sin(ang) * spd - 2.2,
                    rot: Math.random() * Math.PI * 2,
                    vrot: (Math.random() - 0.5) * 0.25,
                    size: 5 + Math.random() * 8,
                    alpha: 1,
                    color: shardColors[i % shardColors.length]
                });
            }
        }

        function setEggPhase(nextPhase) {
            if (eggPhase === nextPhase) return;
            eggPhase = nextPhase;
            if (!eggStage) return;
            eggStage.classList.remove('phase-wobble', 'phase-crack', 'phase-shatter');
            eggStage.classList.add('phase-' + nextPhase);

            if (nextPhase === 'wobble') {
                if (eggPhaseText) eggPhaseText.textContent = outgoingYear + ' Ready to Evolve…';
                if (hudStatus) hudStatus.textContent = 'Incubating ' + outgoingYear + ' → ' + incomingYear;
                if (watermarkEl) watermarkEl.classList.remove('is-revealed');
                if (garlandEl) garlandEl.classList.remove('is-celebrating');
            } else if (nextPhase === 'crack') {
                if (eggPhaseText) eggPhaseText.textContent = outgoingYear + ' Shell Cracking…';
                if (hudStatus) hudStatus.textContent = 'Golden energy fracturing ' + outgoingYear + ' shell…';
            } else {
                if (eggPhaseText) eggPhaseText.textContent = '✦ ' + incomingYear + ' Liberated! ✦';
                if (hudStatus) hudStatus.textContent = 'Happy New Year ' + incomingYear + '!';
                if (watermarkEl) watermarkEl.classList.add('is-revealed');
                if (garlandEl) garlandEl.classList.add('is-celebrating');
                spawnEggShards();
                launchBarrage(5);
            }
        }

        function drawDesign2Scene(now) {
            var elapsed = (now - cycleStart) % 9000;
            if (elapsed < 1700) {
                setEggPhase('wobble');
            } else if (elapsed < 3200) {
                setEggPhase('crack');
            } else {
                setEggPhase('shatter');
                if (tick % 42 === 0) launchRocket();
            }

            // Draw tumbling porcelain & gold eggshell shards
            for (var i = shards.length - 1; i >= 0; i--) {
                var sh = shards[i];
                sh.x += sh.vx;
                sh.y += sh.vy;
                sh.vy += 0.14;
                sh.rot += sh.vrot;
                sh.alpha -= 0.014;
                if (sh.alpha <= 0.02) {
                    shards.splice(i, 1);
                    continue;
                }
                ctx.save();
                ctx.globalAlpha = sh.alpha;
                ctx.translate(sh.x, sh.y);
                ctx.rotate(sh.rot);
                ctx.fillStyle = sh.color;
                ctx.beginPath();
                ctx.moveTo(0, -sh.size);
                ctx.lineTo(sh.size * 0.75, sh.size * 0.5);
                ctx.lineTo(-sh.size * 0.65, sh.size * 0.7);
                ctx.closePath();
                ctx.fill();
                ctx.restore();
            }
        }

        // Design 3: Midnight Fireworks, Bokeh & Monumental Outgoing <-> Incoming Cycle
        var skyStage = stage.querySelector('.bc-ny3-sky-stage');
        var skyYearEl = stage.querySelector('[data-bcny-sky-year]');
        var skySubEl = stage.querySelector('[data-bcny-sky-sub]');
        var midnightActive = false;

        function drawDesign3Scene(now) {
            var elapsed = (now - cycleStart) % 9500;
            var isIncoming = elapsed >= 3000;
            if (skyYearEl) {
                var desired = isIncoming ? incomingYear : outgoingYear;
                if (skyYearEl.textContent !== desired) skyYearEl.textContent = desired;
            }
            if (skySubEl) {
                skySubEl.textContent = isIncoming
                    ? ('HAPPY NEW YEAR ' + incomingYear + ' · ' + outgoingYear + ' → ' + incomingYear)
                    : ('FAREWELL ' + outgoingYear + ' · COUNTDOWN TO ' + incomingYear);
            }
            if (skyStage) {
                if (isIncoming || midnightActive) skyStage.classList.add('is-midnight');
                else skyStage.classList.remove('is-midnight');
            }
            if (garlandEl) {
                if (isIncoming || midnightActive) garlandEl.classList.add('is-celebrating');
                else garlandEl.classList.remove('is-celebrating');
            }
            if (hudStatus) {
                hudStatus.textContent = isIncoming
                    ? ('Midnight Celebration · Happy New Year ' + incomingYear + '!')
                    : ('Stepping out of ' + outgoingYear + ' into ' + incomingYear + '…');
            }
            if (tick % (isIncoming || midnightActive ? 28 : 54) === 0) {
                launchRocket();
            }
        }

        function step() {
            if (destroyed) return;
            tick++;
            ctx.clearRect(0, 0, width, height);
            var now = Date.now();

            if (design === 'design_1') {
                drawDesign1Scene(now);
            } else if (design === 'design_2') {
                drawDesign2Scene(now);
            } else {
                drawDesign3Scene(now);
            }

            updateAndDrawEmbers();
            updateAndDrawFireworks();
            scheduleNext();
        }

        // Bind design-specific interactive controls
        var replayWalkBtn = stage.querySelector('[data-bcny-replay]');
        if (replayWalkBtn) {
            replayWalkBtn.addEventListener('click', function () {
                cycleStart = Date.now();
                arrivedFlag = false;
                if (arrivalBanner) arrivalBanner.classList.remove('is-visible');
            });
        }
        var celebrateBtn = stage.querySelector('[data-bcny-celebrate]');
        if (celebrateBtn) {
            celebrateBtn.addEventListener('click', function () {
                cycleStart = Date.now() - 5200;
                arrivedFlag = true;
                if (arrivalBanner) arrivalBanner.classList.add('is-visible');
                if (garlandEl) garlandEl.classList.add('is-celebrating');
                launchBarrage(5);
            });
        }

        var crackBtn = stage.querySelector('[data-bcny-crack]');
        var eggTrigger = stage.querySelector('[data-bcny-egg-trigger]');
        var triggerCrack = function () {
            cycleStart = Date.now() - 3200;
            eggPhase = '';
            setEggPhase('shatter');
        };
        if (crackBtn) crackBtn.addEventListener('click', triggerCrack);
        if (eggTrigger) {
            eggTrigger.addEventListener('click', triggerCrack);
            eggTrigger.addEventListener('keydown', function (ev) {
                if (ev.key === 'Enter' || ev.key === ' ') {
                    ev.preventDefault();
                    triggerCrack();
                }
            });
        }
        var replayHatchBtn = stage.querySelector('[data-bcny-replay-hatch]');
        if (replayHatchBtn) {
            replayHatchBtn.addEventListener('click', function () {
                cycleStart = Date.now();
                eggPhase = '';
                setEggPhase('wobble');
            });
        }
        var closeEggBtn = stage.querySelector('[data-bcny-close-egg]');
        var toggleEggBtn = stage.querySelector('[data-bcny-toggle-egg]');
        if (closeEggBtn && eggStage) {
            closeEggBtn.addEventListener('click', function () {
                eggStage.classList.add('is-dismissed');
                if (toggleEggBtn) toggleEggBtn.textContent = 'Show Egg';
            });
        }
        if (toggleEggBtn && eggStage) {
            toggleEggBtn.addEventListener('click', function () {
                var hidden = eggStage.classList.toggle('is-dismissed');
                toggleEggBtn.textContent = hidden ? 'Show Egg' : 'Hide Egg';
            });
        }

        var midnightBtn = stage.querySelector('[data-bcny-midnight]');
        if (midnightBtn) {
            midnightBtn.addEventListener('click', function () {
                midnightActive = !midnightActive;
                if (midnightActive) {
                    cycleStart = Date.now() - 3000;
                    if (skyStage) skyStage.classList.add('is-midnight');
                    if (garlandEl) garlandEl.classList.add('is-celebrating');
                    midnightBtn.textContent = 'Midnight ' + incomingYear + ': On';
                    launchBarrage(6);
                } else {
                    if (skyStage) skyStage.classList.remove('is-midnight');
                    if (garlandEl) garlandEl.classList.remove('is-celebrating');
                    midnightBtn.textContent = 'Midnight ' + incomingYear;
                }
            });
        }

        resize();
        if (typeof window.ResizeObserver === 'function') {
            resizeObserver = new window.ResizeObserver(resize);
            resizeObserver.observe(stage);
        }
        window.addEventListener('resize', resize);
        window.addEventListener('load', resize);

        var api = {
            burst: function () { launchBarrage(3); },
            launchBarrage: launchBarrage,
            destroy: function () {
                destroyed = true;
                if (rafId && window.cancelAnimationFrame) window.cancelAnimationFrame(rafId);
                if (timerId) window.clearTimeout(timerId);
                if (resizeObserver) resizeObserver.disconnect();
                window.removeEventListener('resize', resize);
                window.removeEventListener('load', resize);
            }
        };

        bindNewYearSharedControls(stage, api);
        launchBarrage(2);
        step();
        return api;
    }

    function createValentineEngine(stage, design) {
        var canvas = stage.querySelector('.bc-festive-canvas');
        var isPreview = stage.classList.contains('bc-festive-mode--preview');
        var isTakeover = !isPreview && stage.getAttribute('data-bc-hero-takeover') === '1';
        var restoredHero = null;

        // Hero Section Takeover for Valentine Design 2 (Love Gift Hamper) & Design 3 (Live Split Vault)
        if (isTakeover) {
            var targetHero = document.querySelector('section.t1-hero, section.hero#hero, section.t2-hero, section.t3-hero, section.pk-hero, section.hero-section#who');
            if (targetHero && targetHero.parentNode) {
                restoredHero = targetHero;
                targetHero.parentNode.insertBefore(stage, targetHero);
                stage.classList.remove('bc-festive-mode--overlay');
                stage.classList.add('bc-valentine-hero-takeover');
                targetHero.classList.add('bc-valentine-hero-replaced');
                var navEl = document.querySelector('header, .pc-header, .t2-header, .t3-header, nav');
                if (navEl && window.getComputedStyle) {
                    var navPos = window.getComputedStyle(navEl).position;
                    if (navPos === 'fixed') {
                        stage.classList.add('bc-valentine-has-fixed-nav');
                    }
                }
            }
        }

        var ctx = (canvas && canvas.getContext) ? canvas.getContext('2d') : null;
        var width = 0;
        var height = 0;
        var petals = [];
        var heartSparkles = [];
        var risingBalloons = [];
        var gustX = 0;
        var rafId = 0;
        var timerId = 0;
        var destroyed = false;
        var resizeObserver = null;
        var glowModes = [
            { label: 'Gentle Pulse', cls: '' },
            { label: 'Radiant Love', cls: 'is-glow-radiant' },
            { label: 'Soft Whisper', cls: 'is-glow-whisper' }
        ];
        var glowIdx = 0;

        function isOverlayFixed() {
            return stage.classList.contains('bc-festive-mode--overlay') && !stage.classList.contains('bc-valentine-hero-takeover');
        }

        function resize() {
            if (!canvas || !ctx) return;
            var rect = stage.getBoundingClientRect();
            var nextW = isOverlayFixed()
                ? Math.max(220, Math.floor(window.innerWidth || document.documentElement.clientWidth || rect.width || 1000))
                : Math.max(220, Math.floor(rect.width || window.innerWidth || 1000));
            var nextH = isOverlayFixed()
                ? Math.max(240, Math.floor(window.innerHeight || document.documentElement.clientHeight || rect.height || 640))
                : Math.max(220, Math.floor(rect.height || window.innerHeight || 620));
            width = nextW;
            height = nextH;
            var dpr = Math.min(window.devicePixelRatio || 1, 2);
            canvas.width = width * dpr;
            canvas.height = height * dpr;
            ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        }

        function spawnPetal(randomY) {
            var colors = ['#fb7185', '#f43f5e', '#ec4899', '#fda4af', '#fde68a'];
            return {
                x: Math.random() * Math.max(width, 320),
                y: randomY ? Math.random() * Math.max(height, 260) : (height + 16),
                vy: -(0.35 + Math.random() * 0.75),
                vx: (Math.random() - 0.5) * 0.45,
                size: 2.6 + Math.random() * 4.2,
                phase: Math.random() * Math.PI * 2,
                rot: Math.random() * Math.PI * 2,
                vrot: (Math.random() - 0.5) * 0.025,
                alpha: 0.35 + Math.random() * 0.45,
                isHeart: Math.random() < 0.38,
                color: colors[Math.floor(Math.random() * colors.length)]
            };
        }

        function initPetals() {
            petals = [];
            var count = isPreview ? 28 : (width < 768 ? 34 : 58);
            for (var i = 0; i < count; i++) {
                petals.push(spawnPetal(true));
            }
        }

        function drawMiniHeart(cx, cy, size) {
            ctx.beginPath();
            ctx.moveTo(cx, cy + size * 0.35);
            ctx.bezierCurveTo(cx - size * 0.75, cy - size * 0.25, cx - size * 0.42, cy - size * 0.9, cx, cy - size * 0.38);
            ctx.bezierCurveTo(cx + size * 0.42, cy - size * 0.9, cx + size * 0.75, cy - size * 0.25, cx, cy + size * 0.35);
            ctx.closePath();
            ctx.fill();
        }

        function spawnHeartSparkleBurst(clientX, clientY, spawnRing) {
            if (!ctx || !canvas) return;
            var rect = canvas.getBoundingClientRect();
            var cx = (typeof clientX === 'number') ? (clientX - rect.left) : (width * 0.5);
            var cy = (typeof clientY === 'number') ? (clientY - rect.top) : (height * 0.45);
            var palette = ['#fb7185', '#f43f5e', '#ec4899', '#fde68a', '#ffffff'];
            var total = 18;
            for (var i = 0; i < total; i++) {
                var ang = (Math.PI * 2 * i) / total + (Math.random() - 0.5) * 0.35;
                var spd = 1.6 + Math.random() * 3.8;
                heartSparkles.push({
                    x: cx,
                    y: cy,
                    vx: Math.cos(ang) * spd,
                    vy: Math.sin(ang) * spd - 0.9,
                    size: 4 + Math.random() * 5.5,
                    life: 1.0,
                    decay: 0.018 + Math.random() * 0.015,
                    isHeart: i % 3 !== 0,
                    color: palette[i % palette.length]
                });
            }
            if (spawnRing && !isPreview && typeof clientX === 'number' && typeof clientY === 'number' && document.body) {
                var ring = document.createElement('span');
                ring.className = 'bc-val-click-ring';
                ring.style.left = clientX + 'px';
                ring.style.top = clientY + 'px';
                document.body.appendChild(ring);
                window.setTimeout(function () {
                    if (ring && ring.parentNode) ring.parentNode.removeChild(ring);
                }, 680);
            }
        }

        function launchBalloons() {
            var colors = ['#e11d48', '#ec4899', '#fb7185', '#f59e0b'];
            for (var i = 0; i < 9; i++) {
                risingBalloons.push({
                    x: width * (0.12 + Math.random() * 0.76),
                    y: height + 30 + Math.random() * 60,
                    vy: -(1.4 + Math.random() * 1.4),
                    phase: Math.random() * Math.PI * 2,
                    size: 16 + Math.random() * 12,
                    color: colors[i % colors.length],
                    alpha: 0.92
                });
            }
        }

        function scheduleNext() {
            if (destroyed) return;
            if (window.requestAnimationFrame) {
                rafId = window.requestAnimationFrame(step);
            } else {
                timerId = window.setTimeout(step, 16);
            }
        }

        function step() {
            if (destroyed || !ctx) return;
            ctx.clearRect(0, 0, width, height);
            gustX *= 0.96;

            for (var i = 0; i < petals.length; i++) {
                var p = petals[i];
                p.phase += 0.025;
                p.x += p.vx + Math.sin(p.phase) * 0.45 + gustX * 0.35;
                p.y += p.vy;
                p.rot += p.vrot;
                if (p.y < -20 || p.x < -30 || p.x > width + 30) {
                    petals[i] = spawnPetal(false);
                    continue;
                }
                ctx.save();
                ctx.globalAlpha = p.alpha * (0.72 + 0.28 * Math.sin(p.phase));
                ctx.fillStyle = p.color;
                ctx.translate(p.x, p.y);
                ctx.rotate(p.rot);
                if (p.isHeart) {
                    drawMiniHeart(0, 0, p.size * 1.6);
                } else {
                    ctx.beginPath();
                    ctx.ellipse(0, 0, p.size * 1.25, p.size * 0.68, 0, 0, Math.PI * 2);
                    ctx.fill();
                }
                ctx.restore();
            }

            for (var b = risingBalloons.length - 1; b >= 0; b--) {
                var bl = risingBalloons[b];
                bl.phase += 0.04;
                bl.y += bl.vy;
                bl.x += Math.sin(bl.phase) * 0.75 + gustX * 0.25;
                if (bl.y < -60) {
                    risingBalloons.splice(b, 1);
                    continue;
                }
                ctx.save();
                ctx.globalAlpha = bl.alpha;
                ctx.strokeStyle = 'rgba(254, 205, 211, 0.65)';
                ctx.lineWidth = 1.3;
                ctx.beginPath();
                ctx.moveTo(bl.x, bl.y + bl.size * 0.4);
                ctx.quadraticCurveTo(bl.x - 5, bl.y + bl.size * 1.1, bl.x + 2, bl.y + bl.size * 1.8);
                ctx.stroke();
                ctx.fillStyle = bl.color;
                drawMiniHeart(bl.x, bl.y, bl.size);
                ctx.restore();
            }

            for (var s = heartSparkles.length - 1; s >= 0; s--) {
                var sp = heartSparkles[s];
                sp.x += sp.vx;
                sp.y += sp.vy;
                sp.vy += 0.045;
                sp.life -= sp.decay;
                if (sp.life <= 0) {
                    heartSparkles.splice(s, 1);
                    continue;
                }
                ctx.save();
                ctx.globalAlpha = Math.max(0, sp.life);
                ctx.fillStyle = sp.color;
                ctx.shadowColor = sp.color;
                ctx.shadowBlur = 8;
                if (sp.isHeart) {
                    drawMiniHeart(sp.x, sp.y, sp.size);
                } else {
                    ctx.beginPath();
                    ctx.arc(sp.x, sp.y, sp.size * 0.38, 0, Math.PI * 2);
                    ctx.fill();
                }
                ctx.restore();
            }

            scheduleNext();
        }

        // Click anywhere or on any button for Love Sparkles (Design 1 global + Design 2/3 stage)
        function onGlobalSparkleClick(ev) {
            if (destroyed) return;
            var cx = (typeof ev.clientX === 'number' && ev.clientX > 0) ? ev.clientX : null;
            var cy = (typeof ev.clientY === 'number' && ev.clientY > 0) ? ev.clientY : null;
            if (cx === null && ev.target && ev.target.getBoundingClientRect) {
                var r = ev.target.getBoundingClientRect();
                cx = r.left + r.width * 0.5;
                cy = r.top + r.height * 0.5;
            }
            spawnHeartSparkleBurst(cx, cy, true);
        }

        var sparkleTarget = (design === 'design_1' && !isPreview) ? document : stage;
        sparkleTarget.addEventListener('pointerdown', onGlobalSparkleClick, true);

        // Foil balloon click-to-burst & HUD actions
        stage.querySelectorAll('[data-bc-val-balloon]').forEach(function (balloon) {
            balloon.addEventListener('click', function (ev) {
                ev.stopPropagation();
                var r = balloon.getBoundingClientRect();
                spawnHeartSparkleBurst(r.left + r.width * 0.5, r.top + r.height * 0.45, true);
                balloon.classList.add('is-bursting');
                window.setTimeout(function () {
                    balloon.classList.remove('is-bursting');
                }, 2600);
            });
        });

        var glowLabelEl = stage.querySelector('[data-bc-val-glow-label]');
        var dimLabelEl = stage.querySelector('[data-bc-val-dim-label]');
        stage.querySelectorAll('[data-bc-val-action]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var act = btn.getAttribute('data-bc-val-action');
                if (act === 'glow') {
                    glowIdx = (glowIdx + 1) % glowModes.length;
                    stage.classList.remove('is-glow-radiant', 'is-glow-whisper');
                    if (glowModes[glowIdx].cls) stage.classList.add(glowModes[glowIdx].cls);
                    if (glowLabelEl) glowLabelEl.textContent = glowModes[glowIdx].label;
                } else if (act === 'release') {
                    launchBalloons();
                    spawnHeartSparkleBurst(width * 0.5, height * 0.6, false);
                } else if (act === 'dim') {
                    var dimmed = stage.classList.toggle('is-dimmed');
                    if (dimLabelEl) dimLabelEl.textContent = dimmed ? 'Brighten' : 'Dim';
                } else if (act === 'gust') {
                    gustX = 6.5;
                    spawnHeartSparkleBurst(width * 0.25, height * 0.45, false);
                }
            });
        });

        // DESIGN 2: Love Gift Hamper Tier Switcher & Modal
        if (design === 'design_2') {
            var val2Shell = stage.querySelector('[data-bc-val2-tiers]');
            var tiersData = null;
            if (val2Shell) {
                try {
                    tiersData = JSON.parse(val2Shell.getAttribute('data-bc-val2-tiers') || '{}');
                } catch (e) { tiersData = null; }
            }
            var currentTierKey = 'luxury';
            var tierBtns = stage.querySelectorAll('[data-bc-val2-tier]');
            var itemsMount = stage.querySelector('[data-bc-val2-items]');
            var peeksMount = stage.querySelector('[data-bc-val2-peeks]');
            var priceEl = stage.querySelector('[data-bc-val2-price]');
            var wasEl = stage.querySelector('[data-bc-val2-was]');
            var saveEl = stage.querySelector('[data-bc-val2-save]');
            var pctEl = stage.querySelector('[data-bc-val2-pct]');
            var pctBadgeEl = stage.querySelector('[data-bc-val2-pct-badge]');
            var packNameEl = stage.querySelector('[data-bc-val2-packname]');

            function escH(s) {
                return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
            }

            function selectTier(key) {
                if (!tiersData || !tiersData[key]) return;
                currentTierKey = key;
                var t = tiersData[key];
                tierBtns.forEach(function (b) {
                    var active = b.getAttribute('data-bc-val2-tier') === key;
                    b.classList.toggle('is-active', active);
                    b.setAttribute('aria-selected', active ? 'true' : 'false');
                });
                if (priceEl) priceEl.textContent = t.price;
                if (wasEl) wasEl.textContent = t.was;
                if (saveEl) saveEl.textContent = t.save;
                if (pctEl) pctEl.textContent = t.pct;
                if (pctBadgeEl) pctBadgeEl.textContent = t.pct;
                if (packNameEl) packNameEl.textContent = t.name;
                if (itemsMount && Array.isArray(t.items)) {
                    itemsMount.innerHTML = t.items.map(function (it) {
                        return '<div class="bc-val2-item">' +
                            '<span class="bc-val2-item-ico" aria-hidden="true">' + escH(it.icon) + '</span>' +
                            '<div class="bc-val2-item-copy">' +
                            '<div class="bc-val2-item-title">' + escH(it.title) + '</div>' +
                            '<div class="bc-val2-item-sub">' + escH(it.sub) + '</div>' +
                            '</div>' +
                            '<div class="bc-val2-item-nums"><strong>' + escH(it.price) + '</strong><span>' + escH(it.was) + '</span></div>' +
                            '</div>';
                    }).join('');
                }
                if (peeksMount && Array.isArray(t.peeks)) {
                    peeksMount.innerHTML = t.peeks.map(function (pk, idx) {
                        return '<div class="bc-val2-peek bc-val2-peek--' + (idx + 1) + ' bc-val2-peek-tone--' + escH(pk.tone) + '">' +
                            '<div class="bc-val2-peek-top"><span>' + escH(pk.tag) + '</span><em>' + escH(pk.off) + '</em></div>' +
                            '<strong>' + escH(pk.title) + '</strong>' +
                            '<small>' + escH(pk.sub) + '</small>' +
                            '</div>';
                    }).join('');
                }
            }

            tierBtns.forEach(function (btn) {
                btn.addEventListener('click', function () {
                    selectTier(btn.getAttribute('data-bc-val2-tier'));
                    var r = btn.getBoundingClientRect();
                    spawnHeartSparkleBurst(r.left + r.width * 0.5, r.top + r.height * 0.5, true);
                });
            });

            var modal2 = stage.querySelector('[data-bc-val2-modal]');
            var modal2Title = stage.querySelector('[data-bc-val2-modal-title]');
            var modal2Pct = stage.querySelector('[data-bc-val2-modal-pct]');
            stage.querySelectorAll('[data-bc-val2-open-modal]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var t = (tiersData && tiersData[currentTierKey]) || null;
                    if (t && modal2Title) modal2Title.textContent = 'Claim ' + t.name;
                    if (t && modal2Pct) modal2Pct.textContent = t.pct + ' OFF';
                    if (modal2) modal2.hidden = false;
                });
            });
            stage.querySelectorAll('[data-bc-val2-close-modal]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    if (modal2) modal2.hidden = true;
                });
            });
        }

        // DESIGN 3: Live Split Vault & Couple Pot Interactive Wiring
        if (design === 'design_3') {
            var contrib = 50000;
            var splitMode = '50_50';
            var goalAmt = 120000;
            var slider = stage.querySelector('[data-bc-val3-slider]');
            var presetBtns = stage.querySelectorAll('[data-bc-val3-preset]');
            var modeBtns = stage.querySelectorAll('[data-bc-val3-mode]');
            var tabBtns = stage.querySelectorAll('[data-bc-val3-switch]');

            function fmtNaira(n) {
                return '₦' + Math.round(n).toLocaleString('en-US');
            }

            function updateVaultUI() {
                var hostRatio = splitMode === '70_30' ? 0.7 : (splitMode === 'surprise' ? 0.8 : 0.5);
                var partnerRatio = 1 - hostRatio;
                var totalBase = splitMode === 'surprise' ? Math.round(contrib * 1.25) : Math.round(contrib / hostRatio);
                var hostAmt = contrib;
                var partnerAmt = Math.max(0, totalBase - hostAmt);
                var matchAmt = Math.round(totalBase * 0.05);
                var pooled = totalBase + matchAmt;
                var pct = Math.min(100, Math.round((pooled / goalAmt) * 100));

                var userAmtEl = stage.querySelector('[data-bc-val3-user-amt]');
                var totalEl = stage.querySelector('[data-bc-val3-total]');
                var goalEl = stage.querySelector('[data-bc-val3-goal]');
                var barEl = stage.querySelector('[data-bc-val3-bar]');
                var matchLabelEl = stage.querySelector('[data-bc-val3-match-label]');
                var perkMatchEl = stage.querySelector('[data-bc-val3-perk-match]');
                var hostShareEl = stage.querySelector('[data-bc-val3-host-share]');
                var partnerShareEl = stage.querySelector('[data-bc-val3-partner-share]');
                var c1RuleEl = stage.querySelector('[data-bc-val3-card1-rule]');
                var c2RuleEl = stage.querySelector('[data-bc-val3-card2-rule]');
                var modalTotalEl = stage.querySelector('[data-bc-val3-modal-total]');

                if (userAmtEl) userAmtEl.textContent = fmtNaira(hostAmt);
                if (totalEl) totalEl.textContent = fmtNaira(pooled);
                if (goalEl) goalEl.textContent = fmtNaira(goalAmt) + ' (' + pct + '%)';
                if (barEl) barEl.style.width = pct + '%';
                if (matchLabelEl) matchLabelEl.textContent = '+' + fmtNaira(matchAmt) + ' Auto-Match (+5%)';
                if (perkMatchEl) perkMatchEl.textContent = '+' + fmtNaira(matchAmt);
                if (hostShareEl) hostShareEl.textContent = fmtNaira(hostAmt) + ' (' + Math.round(hostRatio * 100) + '%)';
                if (partnerShareEl) partnerShareEl.textContent = fmtNaira(partnerAmt) + ' (' + Math.round(partnerRatio * 100) + '%)';
                if (c1RuleEl) c1RuleEl.textContent = Math.round(hostRatio * 100) + '% Split Limit';
                if (c2RuleEl) c2RuleEl.textContent = Math.round(partnerRatio * 100) + '% Split Limit';
                if (modalTotalEl) modalTotalEl.textContent = fmtNaira(pooled);

                presetBtns.forEach(function (b) {
                    b.classList.toggle('is-active', Number(b.getAttribute('data-bc-val3-preset')) === contrib);
                });
                if (slider && Number(slider.value) !== contrib) {
                    slider.value = String(Math.min(250000, Math.max(5000, contrib)));
                }
            }

            presetBtns.forEach(function (btn) {
                btn.addEventListener('click', function () {
                    contrib = Number(btn.getAttribute('data-bc-val3-preset')) || 50000;
                    updateVaultUI();
                    var r = btn.getBoundingClientRect();
                    spawnHeartSparkleBurst(r.left + r.width * 0.5, r.top + r.height * 0.5, true);
                });
            });

            if (slider) {
                slider.addEventListener('input', function () {
                    contrib = Number(slider.value) || 50000;
                    updateVaultUI();
                });
            }

            modeBtns.forEach(function (btn) {
                btn.addEventListener('click', function () {
                    splitMode = btn.getAttribute('data-bc-val3-mode') || '50_50';
                    modeBtns.forEach(function (b) { b.classList.toggle('is-active', b === btn); });
                    updateVaultUI();
                });
            });

            function switchPanel(target) {
                stage.querySelectorAll('[data-bc-val3-panel]').forEach(function (p) {
                    p.hidden = (p.getAttribute('data-bc-val3-panel') !== target);
                });
                stage.querySelectorAll('.bc-val3-tab').forEach(function (t) {
                    t.classList.toggle('is-active', t.getAttribute('data-bc-val3-switch') === target);
                });
            }

            tabBtns.forEach(function (btn) {
                btn.addEventListener('click', function () {
                    switchPanel(btn.getAttribute('data-bc-val3-switch') || 'pot');
                });
            });

            var topupBtn = stage.querySelector('[data-bc-val3-topup]');
            if (topupBtn) {
                topupBtn.addEventListener('click', function () {
                    contrib = Math.min(250000, contrib + 5000);
                    updateVaultUI();
                    var r = topupBtn.getBoundingClientRect();
                    spawnHeartSparkleBurst(r.left + r.width * 0.5, r.top + r.height * 0.3, true);
                });
            }

            var modal3 = stage.querySelector('[data-bc-val3-modal]');
            var openModal3 = stage.querySelector('[data-bc-val3-open-modal]');
            if (openModal3 && modal3) {
                openModal3.addEventListener('click', function () {
                    modal3.hidden = false;
                });
            }
            stage.querySelectorAll('[data-bc-val3-close-modal]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    if (modal3) modal3.hidden = true;
                });
            });

            updateVaultUI();
        }

        resize();
        initPetals();
        if (typeof window.ResizeObserver === 'function') {
            resizeObserver = new window.ResizeObserver(resize);
            resizeObserver.observe(stage);
        }
        window.addEventListener('resize', resize);
        window.addEventListener('load', resize);
        step();

        return {
            burst: function () {
                spawnHeartSparkleBurst(null, null, false);
            },
            restoreHero: function () {
                if (restoredHero) {
                    restoredHero.classList.remove('bc-valentine-hero-replaced');
                }
            },
            destroy: function () {
                destroyed = true;
                if (rafId && window.cancelAnimationFrame) window.cancelAnimationFrame(rafId);
                if (timerId) window.clearTimeout(timerId);
                if (resizeObserver) resizeObserver.disconnect();
                sparkleTarget.removeEventListener('pointerdown', onGlobalSparkleClick, true);
                window.removeEventListener('resize', resize);
                window.removeEventListener('load', resize);
            }
        };
    }

    var BESPOKE_FESTIVE_SLUGS = {
        nigeria_independence: true,
        ramadan: true,
        eid_fitr: true,
        easter: true,
        africa_day: true,
        eid_adha: true,
        independence_midyear: true,
        diwali: true,
        thanksgiving: true,
        hanukkah: true
    };

    function createBespokeFestivalEngine(stage, slug, design) {
        var canvas = stage.querySelector('.bc-festive-canvas');
        var isPreview = stage.classList.contains('bc-festive-mode--preview');
        var isTakeover = !isPreview && stage.getAttribute('data-bc-hero-takeover') === '1';
        var restoredHero = null;

        if (isTakeover) {
            var targetHero = document.querySelector('section.t1-hero, section.hero#hero, section.t2-hero, section.t3-hero, section.pk-hero, section.hero-section#who');
            if (targetHero && targetHero.parentNode) {
                restoredHero = targetHero;
                targetHero.parentNode.insertBefore(stage, targetHero);
                stage.classList.remove('bc-festive-mode--overlay');
                stage.classList.add('bc-valentine-hero-takeover', 'bcfx-hero-takeover');
                targetHero.classList.add('bc-valentine-hero-replaced');
                var navEl = document.querySelector('header, .pc-header, .t2-header, .t3-header, nav');
                if (navEl && window.getComputedStyle) {
                    var navPos = window.getComputedStyle(navEl).position;
                    if (navPos === 'fixed') {
                        stage.classList.add('bc-valentine-has-fixed-nav');
                    }
                }
            }
        }

        var ctx = (canvas && canvas.getContext) ? canvas.getContext('2d') : null;
        var mode = stage.getAttribute('data-bc-particle') || 'stardust';
        var c1 = stage.getAttribute('data-bc-c1') || '#10B981';
        var c2 = stage.getAttribute('data-bc-c2') || '#FFFFFF';
        var c3 = stage.getAttribute('data-bc-c3') || '#FBBF24';
        var palette = (slug === 'nigeria_independence')
            ? ['#008751', '#10B981', '#FFFFFF', '#FBBF24']
            : [c1, c2, c3, '#FFFFFF'];

        var width = 0;
        var height = 0;
        var particles = [];
        var bursts = [];
        var rafId = 0;
        var destroyed = false;
        var resizeObserver = null;

        var hudEl = stage.querySelector('.bcfx-hud');
        var glowNames = ['Radiant Sheen', 'Festive Pulse', 'Soft Calm'];
        if (hudEl && hudEl.getAttribute('data-bcfx-glow-names')) {
            try {
                var parsedGlow = JSON.parse(hudEl.getAttribute('data-bcfx-glow-names'));
                if (Array.isArray(parsedGlow) && parsedGlow.length) glowNames = parsedGlow;
            } catch (e) {}
        }
        var glowClasses = ['', 'is-glow-radiant', 'is-glow-whisper'];
        var glowIdx = 0;

        function isOverlayFixed() {
            return stage.classList.contains('bc-festive-mode--overlay') && !stage.classList.contains('bc-valentine-hero-takeover');
        }

        function resize() {
            if (!canvas || !ctx) return;
            var rect = stage.getBoundingClientRect();
            width = Math.max(240, Math.floor(rect.width || window.innerWidth || 1000));
            if (isOverlayFixed()) {
                height = Math.max(300, Math.floor(window.innerHeight || 640));
            } else {
                height = Math.max(180, Math.floor(rect.height || 520));
            }
            var dpr = Math.min(window.devicePixelRatio || 1, 2);
            canvas.width = width * dpr;
            canvas.height = height * dpr;
            ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        }

        function spawnParticle(initial) {
            var color = palette[Math.floor(Math.random() * palette.length)];
            var rising = (mode === 'embers' || mode === 'fireworks');
            var x = Math.random() * width;
            var y = initial ? Math.random() * height : (rising ? height + 10 : -10);
            var vx = (Math.random() - 0.5) * (mode === 'petals' ? 1.1 : 0.7);
            var vy = rising ? -(0.45 + Math.random() * 1.1) : (0.38 + Math.random() * 0.9);
            var size = 1.6 + Math.random() * 3.0;
            return {
                x: x,
                y: y,
                vx: vx,
                vy: vy,
                size: size,
                alpha: 0.42 + Math.random() * 0.5,
                phase: Math.random() * Math.PI * 2,
                rot: Math.random() * Math.PI * 2,
                vrot: (Math.random() - 0.5) * 0.07,
                color: color
            };
        }

        function initParticles() {
            particles = [];
            var count = isPreview ? 26 : Math.min(54, Math.max(24, Math.floor(width / 28)));
            for (var i = 0; i < count; i++) {
                particles.push(spawnParticle(true));
            }
        }

        function spawnBurst(cx, cy, forceCenter) {
            var bx = (typeof cx === 'number') ? cx : (width * (0.25 + Math.random() * 0.5));
            var by = (typeof cy === 'number') ? cy : (height * (forceCenter ? 0.45 : (0.22 + Math.random() * 0.45)));
            var total = 22;
            for (var i = 0; i < total; i++) {
                var ang = (Math.PI * 2 * i) / total + Math.random() * 0.25;
                var spd = 1.4 + Math.random() * 3.2;
                bursts.push({
                    x: bx,
                    y: by,
                    vx: Math.cos(ang) * spd,
                    vy: Math.sin(ang) * spd - 0.4,
                    life: 1.0,
                    size: 2.0 + Math.random() * 2.5,
                    color: palette[i % palette.length]
                });
            }
        }

        function step() {
            if (destroyed || !ctx) return;
            ctx.clearRect(0, 0, width, height);

            for (var i = 0; i < particles.length; i++) {
                var p = particles[i];
                p.phase += 0.03;
                p.x += p.vx + Math.sin(p.phase) * (mode === 'petals' ? 0.55 : 0.28);
                p.y += p.vy;
                p.rot += p.vrot;

                if (p.y < -16 || p.y > height + 16 || p.x < -22 || p.x > width + 22) {
                    particles[i] = spawnParticle(false);
                    continue;
                }

                ctx.save();
                ctx.globalAlpha = p.alpha * (0.7 + 0.3 * Math.sin(p.phase * 1.4));
                ctx.fillStyle = p.color;
                ctx.translate(p.x, p.y);
                ctx.rotate(p.rot);
                if (mode === 'goldconfetti' || mode === 'fireworks') {
                    ctx.fillRect(-p.size, -p.size * 0.5, p.size * 2, p.size);
                } else if (mode === 'petals') {
                    ctx.beginPath();
                    ctx.ellipse(0, 0, p.size * 1.35, p.size * 0.72, 0, 0, Math.PI * 2);
                    ctx.fill();
                } else {
                    ctx.beginPath();
                    ctx.arc(0, 0, p.size * 0.78, 0, Math.PI * 2);
                    ctx.fill();
                }
                ctx.restore();
            }

            for (var j = bursts.length - 1; j >= 0; j--) {
                var b = bursts[j];
                b.x += b.vx;
                b.y += b.vy;
                b.vy += 0.04;
                b.life -= 0.022;
                if (b.life <= 0) {
                    bursts.splice(j, 1);
                    continue;
                }
                ctx.save();
                ctx.globalAlpha = Math.max(0, b.life);
                ctx.fillStyle = b.color;
                ctx.beginPath();
                ctx.arc(b.x, b.y, b.size * b.life, 0, Math.PI * 2);
                ctx.fill();
                ctx.restore();
            }

            rafId = window.requestAnimationFrame(step);
        }

        function escHtml(s) {
            return String(s || '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        }

        // HUD controls (Design 1 & Design 2)
        var glowBtn = stage.querySelector('[data-bcfx-action="glow"]');
        var glowLabel = stage.querySelector('[data-bcfx-glow-label]');
        if (glowBtn) {
            glowBtn.addEventListener('click', function () {
                glowIdx = (glowIdx + 1) % glowClasses.length;
                for (var gc = 0; gc < glowClasses.length; gc++) {
                    if (glowClasses[gc]) stage.classList.remove(glowClasses[gc]);
                }
                if (glowClasses[glowIdx]) stage.classList.add(glowClasses[glowIdx]);
                if (glowLabel) glowLabel.textContent = glowNames[glowIdx] || glowNames[0];
            });
        }

        var burstBtn = stage.querySelector('[data-bcfx-action="burst"]');
        if (burstBtn) {
            burstBtn.addEventListener('click', function () {
                spawnBurst(null, null, true);
            });
        }

        var dimBtn = stage.querySelector('[data-bcfx-action="dim"]');
        if (dimBtn) {
            dimBtn.addEventListener('click', function () {
                var dimmed = stage.classList.toggle('is-dimmed');
                dimBtn.textContent = dimmed ? 'Bright' : 'Dim';
            });
        }

        // Design 2 interactive Gift Pack Tier Selector + Modal
        var d2Shell = stage.querySelector('.bcfx-d2-shell');
        if (d2Shell) {
            var tiersData = {};
            try {
                tiersData = JSON.parse(d2Shell.getAttribute('data-bcfx-tiers') || '{}');
            } catch (e) {}

            var itemsEl = d2Shell.querySelector('[data-bcfx-items]');
            var peeksEl = d2Shell.querySelector('[data-bcfx-peeks]');
            var saveEl = d2Shell.querySelector('[data-bcfx-save]');
            var priceEl = d2Shell.querySelector('[data-bcfx-price]');
            var wasEl = d2Shell.querySelector('[data-bcfx-was]');
            var pctEl = d2Shell.querySelector('[data-bcfx-pct]');
            var pctBadgeEl = d2Shell.querySelector('[data-bcfx-pct-badge]');
            var packNameEl = d2Shell.querySelector('[data-bcfx-packname]');
            var modalTitleEl = d2Shell.querySelector('[data-bcfx-modal-title]');
            var modalPctEl = d2Shell.querySelector('[data-bcfx-modal-pct]');
            var activeTier = null;

            function applyTier(key) {
                var tier = tiersData[key];
                if (!tier) return;
                activeTier = tier;

                var tierBtns = d2Shell.querySelectorAll('[data-bcfx-tier]');
                for (var i = 0; i < tierBtns.length; i++) {
                    var on = tierBtns[i].getAttribute('data-bcfx-tier') === key;
                    tierBtns[i].classList.toggle('is-active', on);
                    tierBtns[i].setAttribute('aria-selected', on ? 'true' : 'false');
                }
                if (saveEl) saveEl.textContent = tier.save || '';
                if (priceEl) priceEl.textContent = tier.price || '';
                if (wasEl) wasEl.textContent = tier.was || '';
                if (pctEl) pctEl.textContent = tier.pct || '';
                if (pctBadgeEl) pctBadgeEl.textContent = tier.pct || '';
                if (packNameEl) packNameEl.textContent = tier.name || '';
                if (modalPctEl) modalPctEl.textContent = (tier.pct || '') + ' OFF';

                if (itemsEl && Array.isArray(tier.items)) {
                    var html = '';
                    for (var j = 0; j < tier.items.length; j++) {
                        var it = tier.items[j];
                        html += '<div class="bc-val2-item bcfx-item">' +
                            '<span class="bc-val2-item-ico" aria-hidden="true">' + (it.icon || '🎁') + '</span>' +
                            '<div class="bc-val2-item-copy">' +
                            '<div class="bc-val2-item-title">' + escHtml(it.title) + '</div>' +
                            '<div class="bc-val2-item-sub">' + escHtml(it.sub) + '</div>' +
                            '</div>' +
                            '<div class="bc-val2-item-nums"><strong>' + escHtml(it.price) + '</strong><span>' + escHtml(it.was) + '</span></div>' +
                            '</div>';
                    }
                    itemsEl.innerHTML = html;
                }

                if (peeksEl && Array.isArray(tier.peeks)) {
                    var phtml = '';
                    for (var k = 0; k < tier.peeks.length; k++) {
                        var pk = tier.peeks[k];
                        phtml += '<div class="bcfx-peek-card bcfx-peek-tone--' + escHtml(pk.tone || 'primary') + '">' +
                            '<div class="bc-val2-peek-top"><span>' + escHtml(pk.tag) + '</span><em>' + escHtml(pk.off) + '</em></div>' +
                            '<strong>' + escHtml(pk.title) + '</strong>' +
                            '<small>' + escHtml(pk.sub) + '</small>' +
                            '</div>';
                    }
                    peeksEl.innerHTML = phtml;
                }
            }

            var tierBtnsInit = d2Shell.querySelectorAll('[data-bcfx-tier]');
            for (var tb = 0; tb < tierBtnsInit.length; tb++) {
                tierBtnsInit[tb].addEventListener('click', function () {
                    applyTier(this.getAttribute('data-bcfx-tier'));
                    spawnBurst(null, null, true);
                });
            }

            var d2Modal = d2Shell.querySelector('[data-bcfx-modal]');
            var openD2ModalBtns = d2Shell.querySelectorAll('[data-bcfx-open-modal]');
            for (var om = 0; om < openD2ModalBtns.length; om++) {
                openD2ModalBtns[om].addEventListener('click', function () {
                    if (!d2Modal) return;
                    var modeKind = this.getAttribute('data-bcfx-open-modal');
                    var label = activeTier ? activeTier.name : (packNameEl ? packNameEl.textContent : 'Gift Pack');
                    if (modalTitleEl) {
                        modalTitleEl.textContent = (modeKind === 'customize' ? 'Customize ' : 'Claim ') + label;
                    }
                    d2Modal.hidden = false;
                });
            }
            var closeD2ModalBtns = d2Shell.querySelectorAll('[data-bcfx-close-modal]');
            for (var cm = 0; cm < closeD2ModalBtns.length; cm++) {
                closeD2ModalBtns[cm].addEventListener('click', function () {
                    if (d2Modal) d2Modal.hidden = true;
                });
            }
        }

        // Design 3 interactive Celebration Vault, Slider, Split Modes & Dual Cards
        var d3Shell = stage.querySelector('.bcfx-d3-shell');
        if (d3Shell) {
            var d3Goal = parseInt(d3Shell.getAttribute('data-bcfx-d3-goal') || '120000', 10) || 120000;
            var d3MatchPct = parseFloat(d3Shell.getAttribute('data-bcfx-d3-match') || '0.05') || 0.05;
            var d3Amt = 50000;
            var d3Ratio = 0.5;
            var d3BonusExtra = 0;

            var d3Slider = d3Shell.querySelector('[data-bcfx-d3-slider]');
            var d3AmtEl = d3Shell.querySelector('[data-bcfx-d3-amt]');
            var d3TotalEl = d3Shell.querySelector('[data-bcfx-d3-total]');
            var d3GoalEl = d3Shell.querySelector('[data-bcfx-d3-goal-label]');
            var d3BarEl = d3Shell.querySelector('[data-bcfx-d3-bar]');
            var d3MatchEl = d3Shell.querySelector('[data-bcfx-d3-match-label]');
            var d3HostEl = d3Shell.querySelector('[data-bcfx-d3-host]');
            var d3PartnerEl = d3Shell.querySelector('[data-bcfx-d3-partner]');
            var d3C1El = d3Shell.querySelector('[data-bcfx-d3-c1]');
            var d3C2El = d3Shell.querySelector('[data-bcfx-d3-c2]');
            var d3ModalTotalEl = d3Shell.querySelector('[data-bcfx-d3-modal-total]');

            function fmtN(n) {
                return '₦' + Math.round(n).toLocaleString('en-US');
            }

            function renderD3() {
                var hostAmt = d3Amt + d3BonusExtra;
                var partnerAmt = (d3Ratio >= 0.99) ? 0 : Math.round(hostAmt * ((1 - d3Ratio) / d3Ratio));
                var matchAmt = Math.round((hostAmt + partnerAmt) * d3MatchPct);
                var total = hostAmt + partnerAmt + matchAmt;
                var pct = Math.min(100, Math.round((total / Math.max(1, d3Goal)) * 100));
                var hostPct = Math.round(d3Ratio * 100);
                var partnerPct = Math.max(0, 100 - hostPct);

                if (d3AmtEl) d3AmtEl.textContent = fmtN(d3Amt);
                if (d3TotalEl) d3TotalEl.textContent = fmtN(total);
                if (d3GoalEl) d3GoalEl.textContent = fmtN(d3Goal) + ' (' + pct + '%)';
                if (d3BarEl) d3BarEl.style.width = pct + '%';
                if (d3MatchEl) d3MatchEl.textContent = '+' + fmtN(matchAmt) + ' Celebration Match (+' + Math.round(d3MatchPct * 100) + '%)';
                if (d3HostEl) d3HostEl.textContent = fmtN(hostAmt) + ' (' + hostPct + '%)';
                if (d3PartnerEl) d3PartnerEl.textContent = fmtN(partnerAmt) + ' (' + partnerPct + '%)';
                if (d3C1El) d3C1El.textContent = hostPct + '% Split Limit';
                if (d3C2El) d3C2El.textContent = partnerPct + '% Split Limit';
                if (d3ModalTotalEl) d3ModalTotalEl.textContent = fmtN(total);
            }

            if (d3Slider) {
                d3Slider.addEventListener('input', function () {
                    d3Amt = parseInt(this.value || '50000', 10) || 50000;
                    var pre = d3Shell.querySelectorAll('[data-bcfx-d3-preset]');
                    for (var i = 0; i < pre.length; i++) {
                        pre[i].classList.toggle('is-active', parseInt(pre[i].getAttribute('data-bcfx-d3-preset'), 10) === d3Amt);
                    }
                    renderD3();
                });
            }

            var presetBtns = d3Shell.querySelectorAll('[data-bcfx-d3-preset]');
            for (var pb = 0; pb < presetBtns.length; pb++) {
                presetBtns[pb].addEventListener('click', function () {
                    d3Amt = parseInt(this.getAttribute('data-bcfx-d3-preset') || '50000', 10) || 50000;
                    if (d3Slider) d3Slider.value = String(d3Amt);
                    for (var j = 0; j < presetBtns.length; j++) {
                        presetBtns[j].classList.toggle('is-active', presetBtns[j] === this);
                    }
                    renderD3();
                });
            }

            var modeBtns = d3Shell.querySelectorAll('[data-bcfx-d3-mode]');
            for (var mb = 0; mb < modeBtns.length; mb++) {
                modeBtns[mb].addEventListener('click', function () {
                    d3Ratio = parseFloat(this.getAttribute('data-bcfx-d3-ratio') || '0.5') || 0.5;
                    for (var j = 0; j < modeBtns.length; j++) {
                        modeBtns[j].classList.toggle('is-active', modeBtns[j] === this);
                    }
                    renderD3();
                });
            }

            var switchBtns = d3Shell.querySelectorAll('[data-bcfx-d3-switch]');
            var panels = d3Shell.querySelectorAll('[data-bcfx-d3-panel]');
            var tabs = d3Shell.querySelectorAll('.bc-val3-tab[data-bcfx-d3-switch]');
            for (var sb = 0; sb < switchBtns.length; sb++) {
                switchBtns[sb].addEventListener('click', function () {
                    var target = this.getAttribute('data-bcfx-d3-switch');
                    for (var p = 0; p < panels.length; p++) {
                        panels[p].hidden = panels[p].getAttribute('data-bcfx-d3-panel') !== target;
                    }
                    for (var t = 0; t < tabs.length; t++) {
                        tabs[t].classList.toggle('is-active', tabs[t].getAttribute('data-bcfx-d3-switch') === target);
                    }
                });
            }

            var topupBtn = d3Shell.querySelector('[data-bcfx-d3-topup]');
            if (topupBtn) {
                topupBtn.addEventListener('click', function () {
                    d3BonusExtra += 5000;
                    renderD3();
                    spawnBurst(null, null, true);
                });
            }

            var d3Modal = d3Shell.querySelector('[data-bcfx-d3-modal]');
            var d3OpenBtn = d3Shell.querySelector('[data-bcfx-d3-open]');
            if (d3OpenBtn && d3Modal) {
                d3OpenBtn.addEventListener('click', function () {
                    d3Modal.hidden = false;
                });
            }
            var d3CloseBtns = d3Shell.querySelectorAll('[data-bcfx-d3-close]');
            for (var dc = 0; dc < d3CloseBtns.length; dc++) {
                d3CloseBtns[dc].addEventListener('click', function () {
                    if (d3Modal) d3Modal.hidden = true;
                });
            }
            renderD3();
        }

        function onPointerSparkle(e) {
            if (!canvas || !ctx || isPreview || prefersReduced) return;
            var rect = canvas.getBoundingClientRect();
            if (!rect.width || !rect.height) return;
            var x = e.clientX - rect.left;
            var y = e.clientY - rect.top;
            if (x >= 0 && y >= 0 && x <= rect.width && y <= rect.height) {
                spawnBurst(x, y, false);
            }
        }

        if (!prefersReduced && canvas && ctx) {
            resize();
            initParticles();
            if (window.ResizeObserver) {
                resizeObserver = new window.ResizeObserver(resize);
                resizeObserver.observe(stage);
            }
            window.addEventListener('resize', resize);
            window.addEventListener('load', resize);
            stage.addEventListener('pointerdown', onPointerSparkle, true);
            step();
        }

        return {
            burst: function () {
                spawnBurst(null, null, true);
            },
            restoreHero: function () {
                if (restoredHero) {
                    restoredHero.classList.remove('bc-valentine-hero-replaced');
                }
            },
            destroy: function () {
                destroyed = true;
                if (rafId && window.cancelAnimationFrame) window.cancelAnimationFrame(rafId);
                if (resizeObserver) resizeObserver.disconnect();
                stage.removeEventListener('pointerdown', onPointerSparkle, true);
                window.removeEventListener('resize', resize);
                window.removeEventListener('load', resize);
            }
        };
    }

    function createParticleEngine(stage) {
        var slug = stage.getAttribute('data-bc-festive') || '';
        var design = stage.getAttribute('data-bc-design') || 'design_1';
        if (slug === 'christmas') {
            var xmasEngine = createChristmasSnowEngine(stage, design);
            bindChristmasControls(stage, xmasEngine);
            return xmasEngine;
        }
        if (slug === 'new_year') {
            return createNewYearEngine(stage, design);
        }
        if (slug === 'valentine') {
            return createValentineEngine(stage, design);
        }
        if (BESPOKE_FESTIVE_SLUGS[slug]) {
            return createBespokeFestivalEngine(stage, slug, design);
        }
        var canvas = stage.querySelector('.bc-festive-canvas');
        if (!canvas || !canvas.getContext || prefersReduced) return null;
        var ctx = canvas.getContext('2d');
        if (!ctx) return null;

        var mode = stage.getAttribute('data-bc-particle') || 'stardust';
        var c1 = stage.getAttribute('data-bc-c1') || '#287BFF';
        var c2 = stage.getAttribute('data-bc-c2') || '#10B981';
        var c3 = stage.getAttribute('data-bc-c3') || '#FBBF24';
        var palette = [c1, c2, c3, '#FFFFFF'];

        var particles = [];
        var bursts = [];
        var width = 0;
        var height = 0;
        var rafId = 0;
        var destroyed = false;

        function resize() {
            var rect = stage.getBoundingClientRect();
            width = Math.max(220, Math.floor(rect.width || window.innerWidth || 1000));
            height = Math.max(76, Math.floor(rect.height || 90));
            var dpr = Math.min(window.devicePixelRatio || 1, 2);
            canvas.width = width * dpr;
            canvas.height = height * dpr;
            ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        }

        function spawnParticle(initial) {
            var color = palette[Math.floor(Math.random() * palette.length)];
            var rising = (mode === 'embers' || mode === 'fireworks');
            var x = Math.random() * width;
            var y = initial ? Math.random() * height : (rising ? height + 8 : -8);
            var vx = (Math.random() - 0.5) * (mode === 'petals' ? 1.1 : 0.65);
            var vy = rising ? -(0.45 + Math.random() * 1.1) : (0.35 + Math.random() * 0.95);
            var size = mode === 'snowfall' ? (1.8 + Math.random() * 2.8) : (1.5 + Math.random() * 3.0);
            return {
                x: x,
                y: y,
                vx: vx,
                vy: vy,
                size: size,
                alpha: 0.4 + Math.random() * 0.55,
                phase: Math.random() * Math.PI * 2,
                rot: Math.random() * Math.PI * 2,
                vrot: (Math.random() - 0.5) * 0.08,
                color: color
            };
        }

        function initParticles() {
            particles = [];
            var count = Math.min(44, Math.max(18, Math.floor(width / 32)));
            for (var i = 0; i < count; i++) {
                particles.push(spawnParticle(true));
            }
        }

        function emitBurst(cx, cy) {
            for (var i = 0; i < 16; i++) {
                var angle = (Math.PI * 2 * i) / 16 + Math.random() * 0.25;
                var speed = 1.2 + Math.random() * 2.4;
                bursts.push({
                    x: cx,
                    y: cy,
                    vx: Math.cos(angle) * speed,
                    vy: Math.sin(angle) * speed,
                    life: 1.0,
                    size: 1.8 + Math.random() * 2.2,
                    color: palette[i % palette.length]
                });
            }
        }

        function step() {
            if (destroyed) return;
            ctx.clearRect(0, 0, width, height);

            for (var i = 0; i < particles.length; i++) {
                var p = particles[i];
                p.phase += 0.03;
                p.x += p.vx + Math.sin(p.phase) * (mode === 'petals' ? 0.55 : 0.25);
                p.y += p.vy;
                p.rot += p.vrot;

                if (p.y < -14 || p.y > height + 14 || p.x < -20 || p.x > width + 20) {
                    particles[i] = spawnParticle(false);
                    continue;
                }

                ctx.save();
                ctx.globalAlpha = p.alpha * (0.72 + 0.28 * Math.sin(p.phase * 1.4));
                ctx.fillStyle = p.color;
                ctx.translate(p.x, p.y);
                ctx.rotate(p.rot);

                if (mode === 'goldconfetti' || mode === 'fireworks') {
                    ctx.fillRect(-p.size, -p.size * 0.5, p.size * 2, p.size);
                } else if (mode === 'petals') {
                    ctx.beginPath();
                    ctx.ellipse(0, 0, p.size * 1.35, p.size * 0.72, 0, 0, Math.PI * 2);
                    ctx.fill();
                } else {
                    ctx.beginPath();
                    ctx.arc(0, 0, p.size * 0.75, 0, Math.PI * 2);
                    ctx.fill();
                }
                ctx.restore();
            }

            for (var j = bursts.length - 1; j >= 0; j--) {
                var b = bursts[j];
                b.x += b.vx;
                b.y += b.vy;
                b.vy += 0.04;
                b.life -= 0.028;
                if (b.life <= 0) {
                    bursts.splice(j, 1);
                    continue;
                }
                ctx.save();
                ctx.globalAlpha = Math.max(0, b.life);
                ctx.fillStyle = b.color;
                ctx.beginPath();
                ctx.arc(b.x, b.y, b.size, 0, Math.PI * 2);
                ctx.fill();
                ctx.restore();
            }

            rafId = window.requestAnimationFrame(step);
        }

        resize();
        initParticles();
        step();

        var pill = stage.querySelector('.bc-festive-pill');
        var onPillHover = function () {
            emitBurst(width * 0.5, height * 0.5);
        };
        if (pill) {
            pill.addEventListener('mouseenter', onPillHover);
        }

        window.addEventListener('resize', resize);

        return {
            burst: function () { emitBurst(width * 0.5, height * 0.5); },
            destroy: function () {
                destroyed = true;
                if (rafId) window.cancelAnimationFrame(rafId);
                window.removeEventListener('resize', resize);
                if (pill) pill.removeEventListener('mouseenter', onPillHover);
            }
        };
    }

    function bindStage(stage) {
        if (!stage) return null;
        if (stage.getAttribute('data-bc-bound') === '1') return null;
        stage.setAttribute('data-bc-bound', '1');
        var slug = stage.getAttribute('data-bc-festive') || '';
        var isPreview = stage.classList.contains('bc-festive-mode--preview');
        if (!isPreview && slug && window.sessionStorage) {
            try {
                if (window.sessionStorage.getItem('bc_festive_hide_' + slug) === '1') {
                    stage.classList.add('is-hidden');
                    return null;
                }
            } catch (e) {}
        }

        var engine = null;
        var closeBtn = stage.querySelector('[data-bc-festive-close]');
        if (closeBtn) {
            closeBtn.addEventListener('click', function () {
                stage.classList.add('is-hidden');
                if (engine && engine.restoreHero) {
                    engine.restoreHero();
                }
                if (slug && window.sessionStorage) {
                    try {
                        window.sessionStorage.setItem('bc_festive_hide_' + slug, '1');
                    } catch (e) {}
                }
            });
        }

        engine = createParticleEngine(stage);
        return engine;
    }

    function initAdminControlCenter() {
        var mount = document.getElementById('bcfLivePreviewMount');
        var catalog = window.BC_FESTIVE_ADMIN_CATALOG;
        var svgs = window.BC_FESTIVE_MOTIF_SVGS || {};
        if (!mount || !catalog) return;

        var activeEngine = null;
        var currentSlug = (mount.querySelector('.bc-festive-stage') || {}).getAttribute
            ? mount.querySelector('.bc-festive-stage').getAttribute('data-bc-festive')
            : 'christmas';
        var currentDesign = (mount.querySelector('.bc-festive-stage') || {}).getAttribute
            ? mount.querySelector('.bc-festive-stage').getAttribute('data-bc-design')
            : 'design_1';

        function esc(str) {
            return String(str || '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        }

        function motifSvg(key) {
            return svgs[key] || svgs.star || '';
        }

        function renderPreview(slug, design) {
            var fest = catalog[slug];
            if (!fest) return;
            currentSlug = slug;
            currentDesign = design;

            if (activeEngine && activeEngine.destroy) {
                activeEngine.destroy();
                activeEngine = null;
            }

            var xmasPreviews = window.BC_FESTIVE_CHRISTMAS_PREVIEWS || {};
            var nyPreviews = window.BC_FESTIVE_NEW_YEAR_PREVIEWS || {};
            var valPreviews = window.BC_FESTIVE_VALENTINE_PREVIEWS || {};
            var bespokePreviews = window.BC_FESTIVE_BESPOKE_PREVIEWS || {};
            if (slug === 'christmas' && xmasPreviews[design]) {
                mount.innerHTML = xmasPreviews[design];
            } else if (slug === 'new_year' && nyPreviews[design]) {
                mount.innerHTML = nyPreviews[design];
            } else if (slug === 'valentine' && valPreviews[design]) {
                mount.innerHTML = valPreviews[design];
            } else if (bespokePreviews[slug] && bespokePreviews[slug][design]) {
                mount.innerHTML = bespokePreviews[slug][design];
            } else {
                var c1 = (fest.palette && fest.palette[0]) || '#287BFF';
                var c2 = (fest.palette && fest.palette[1]) || '#10B981';
                var c3 = (fest.palette && fest.palette[2]) || '#FBBF24';
                var motifs = fest.motifs || ['star', 'diamond', 'sparkburst', 'ribbon'];

                var layerHtml = '';
                if (design === 'design_1') {
                    var meds = '';
                    for (var i = 0; i < 8; i++) {
                        meds += '<span class="bc-festive-medallion bc-festive-medallion--' + ((i % 3) + 1) + '" style="--idx:' + i + '"><span class="bc-festive-medallion-spin">' + motifSvg(motifs[i % motifs.length]) + '</span></span>';
                    }
                    layerHtml = '<div class="bc-festive-aurora" aria-hidden="true"><span class="bc-festive-aurora-wave bc-festive-aurora-wave--a"></span><span class="bc-festive-aurora-wave bc-festive-aurora-wave--b"></span></div><div class="bc-festive-orbit-track" aria-hidden="true">' + meds + '</div>';
                } else if (design === 'design_2') {
                    var lans = '';
                    for (var k = 0; k < 7; k++) {
                        lans += '<div class="bc-festive-lantern bc-festive-lantern--' + ((k % 3) + 1) + '" style="--idx:' + k + '"><span class="bc-festive-lantern-thread"></span><div class="bc-festive-lantern-glass"><span class="bc-festive-lantern-core"></span><span class="bc-festive-lantern-glyph">' + motifSvg(motifs[k % motifs.length]) + '</span></div></div>';
                    }
                    layerHtml = '<div class="bc-festive-lantern-sky" aria-hidden="true">' + lans + '</div>';
                } else {
                    var bars = '';
                    for (var b = 0; b < 24; b++) {
                        bars += '<span class="bc-festive-wave-bar" style="--b:' + b + '"></span>';
                    }
                    var seq = '';
                    for (var m = 0; m < motifs.length; m++) {
                        seq += '<span class="bc-festive-crest">' + motifSvg(motifs[m]) + '</span><span class="bc-festive-crest-sep">' + esc(fest.tagline) + '</span>';
                    }
                    layerHtml = '<div class="bc-festive-prism-wave" aria-hidden="true"><div class="bc-festive-wave-bars">' + bars + '</div><div class="bc-festive-carousel-track"><div class="bc-festive-carousel-seq">' + seq + '</div><div class="bc-festive-carousel-seq">' + seq + '</div></div></div>';
                }

                mount.innerHTML =
                    '<div class="bc-festive-stage bc-festive--' + esc(slug) + ' bc-festive--' + esc(design) + ' bc-festive-mode--preview"' +
                    ' data-bc-festive="' + esc(slug) + '"' +
                    ' data-bc-design="' + esc(design) + '"' +
                    ' data-bc-particle="' + esc(fest.particle) + '"' +
                    ' data-bc-c1="' + esc(c1) + '" data-bc-c2="' + esc(c2) + '" data-bc-c3="' + esc(c3) + '"' +
                    ' style="--bcf-c1:' + esc(c1) + ';--bcf-c2:' + esc(c2) + ';--bcf-c3:' + esc(c3) + ';">' +
                    '<canvas class="bc-festive-canvas" aria-hidden="true"></canvas>' +
                    layerHtml +
                    '<div class="bc-festive-hud"><div class="bc-festive-pill">' +
                    '<span class="bc-festive-pill-icon" aria-hidden="true">' + motifSvg(motifs[0]) + '</span>' +
                    '<span class="bc-festive-pill-copy"><strong class="bc-festive-pill-title">' + esc(fest.headline) + '</strong>' +
                    '<span class="bc-festive-pill-meta">' + esc(fest.region) + ' · ' + esc(fest.subline) + '</span></span>' +
                    '</div></div></div>';
            }

            var titleEl = document.getElementById('bcfPreviewTitle');
            var designEl = document.getElementById('bcfPreviewDesignLabel');
            if (titleEl) titleEl.textContent = fest.name;
            if (designEl && fest.designs && fest.designs[design]) {
                designEl.textContent = fest.designs[design].name;
            }

            var newStage = mount.querySelector('.bc-festive-stage');
            activeEngine = bindStage(newStage);
            if (activeEngine && activeEngine.burst) {
                activeEngine.burst();
            }
        }

        var initialStage = mount.querySelector('.bc-festive-stage');
        if (initialStage) {
            activeEngine = bindStage(initialStage);
        }

        document.querySelectorAll('[data-bcf-preview-slug]').forEach(function (btn) {
            btn.addEventListener('click', function (ev) {
                ev.preventDefault();
                var slug = btn.getAttribute('data-bcf-preview-slug');
                var design = btn.getAttribute('data-bcf-preview-design') || 'design_1';
                renderPreview(slug, design);
                mount.scrollIntoView({ behavior: prefersReduced ? 'auto' : 'smooth', block: 'center' });
            });
        });

        document.querySelectorAll('[data-bcf-stage-design]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                renderPreview(currentSlug, btn.getAttribute('data-bcf-stage-design'));
            });
        });

        document.querySelectorAll('#bcfFestiveForm input[type="radio"]').forEach(function (radio) {
            radio.addEventListener('change', function () {
                var card = radio.closest('.bcf-fest-card');
                if (card) {
                    card.querySelectorAll('.bcf-design-opt').forEach(function (opt) {
                        opt.classList.remove('is-selected');
                    });
                    var parentOpt = radio.closest('.bcf-design-opt');
                    if (parentOpt) parentOpt.classList.add('is-selected');
                }
                var m = String(radio.name || '').match(/^designs\[([^\]]+)\]$/);
                if (m && radio.value !== 'default') {
                    renderPreview(m[1], radio.value);
                }
            });
        });

        var toastTimer = 0;
        function showToggleToast(msg) {
            var toastEl = document.getElementById('bcfToggleToast');
            if (!toastEl || !msg) return;
            toastEl.textContent = msg;
            toastEl.classList.add('is-show');
            if (toastTimer) window.clearTimeout(toastTimer);
            toastTimer = window.setTimeout(function () {
                toastEl.classList.remove('is-show');
            }, 2600);
        }

        function applyCardToggleUI(slug, isOn) {
            var card = document.querySelector('[data-bcf-card-slug="' + slug + '"]');
            if (card) card.classList.toggle('is-disabled', !isOn);
            var labelEl = document.querySelector('[data-bcf-toggle-label="' + slug + '"]');
            if (labelEl) {
                labelEl.textContent = isOn ? 'ON' : 'OFF';
                labelEl.classList.toggle('text-success', isOn);
                labelEl.classList.toggle('text-secondary', !isOn);
            }
            var liveBadge = document.querySelector('[data-bcf-live-badge="' + slug + '"]');
            if (liveBadge) {
                liveBadge.textContent = isOn ? 'LIVE TODAY' : 'IN WINDOW · OFF';
                liveBadge.classList.toggle('bg-success', isOn);
                liveBadge.classList.toggle('bg-secondary', !isOn);
            }
        }

        document.querySelectorAll('[data-bcf-toggle-slug]').forEach(function (checkbox) {
            checkbox.addEventListener('change', function () {
                var slug = checkbox.getAttribute('data-bcf-toggle-slug') || '';
                var nextOn = !!checkbox.checked;
                applyCardToggleUI(slug, nextOn);

                if (typeof window.fetch !== 'function' || typeof window.FormData !== 'function') {
                    return;
                }
                checkbox.disabled = true;
                var fd = new window.FormData();
                fd.append('ajax_toggle_festival', '1');
                fd.append('festival_slug', slug);
                fd.append('festival_enabled', nextOn ? '1' : '0');

                window.fetch(window.location.href, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: fd
                })
                .then(function (resp) {
                    if (!resp.ok) throw new Error('HTTP ' + resp.status);
                    return resp.json();
                })
                .then(function (data) {
                    if (!data || !data.ok) {
                        throw new Error((data && data.message) || 'Save failed');
                    }
                    var counterEl = document.getElementById('bcfEnabledCounter');
                    if (counterEl && typeof data.enabled_count === 'number' && typeof data.total_count === 'number') {
                        counterEl.textContent = data.enabled_count + ' / ' + data.total_count + ' Enabled';
                    }
                    showToggleToast(data.message || ('Updated ' + slug));
                })
                .catch(function () {
                    checkbox.checked = !nextOn;
                    applyCardToggleUI(slug, !nextOn);
                    showToggleToast('Could not save toggle. Please try again or click Save.');
                })
                .finally(function () {
                    checkbox.disabled = false;
                });
            });
        });
    }

    function boot() {
        var stages = document.querySelectorAll('.bc-festive-stage:not(.bc-festive-mode--preview)');
        for (var i = 0; i < stages.length; i++) {
            bindStage(stages[i]);
        }
        initAdminControlCenter();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
