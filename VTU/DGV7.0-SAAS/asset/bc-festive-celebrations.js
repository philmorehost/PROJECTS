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
                ? Math.max(320, Math.floor(window.innerWidth || document.documentElement.clientWidth || rect.width || 1000))
                : Math.max(320, Math.floor(rect.width || window.innerWidth || 1000));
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

    function bindChristmasControls(stage, engine) {
        var design = stage.getAttribute('data-bc-design') || 'design_1';

        if (design === 'design_1') {
            var santa = stage.querySelector('[data-bcx-santa]');
            var closeSanta = stage.querySelector('[data-bcx-close-santa]');
            var toggleSanta = stage.querySelector('[data-bcx-toggle-santa]');
            var toggleGifts = stage.querySelector('[data-bcx-toggle-gifts]');
            var toggleDim = stage.querySelector('[data-bcx-toggle-dim]');

            function syncSantaLabel() {
                if (!santa || !toggleSanta) return;
                var isMobile = window.innerWidth < 768 && stage.classList.contains('bc-festive-mode--overlay');
                var dismissed = santa.classList.contains('is-dismissed');
                var shownMobile = santa.classList.contains('force-mobile-show');
                toggleSanta.textContent = (dismissed || (isMobile && !shownMobile)) ? 'Show Santa' : 'Hide Santa';
            }

            if (closeSanta && santa) {
                closeSanta.addEventListener('click', function () {
                    santa.classList.add('is-dismissed');
                    santa.classList.remove('force-mobile-show');
                    syncSantaLabel();
                });
            }
            if (toggleSanta && santa) {
                toggleSanta.addEventListener('click', function () {
                    var isMobile = window.innerWidth < 768 && stage.classList.contains('bc-festive-mode--overlay');
                    if (santa.classList.contains('is-dismissed')) {
                        santa.classList.remove('is-dismissed');
                        if (isMobile) santa.classList.add('force-mobile-show');
                    } else if (isMobile) {
                        santa.classList.toggle('force-mobile-show');
                    } else {
                        santa.classList.add('is-dismissed');
                    }
                    syncSantaLabel();
                });
                syncSantaLabel();
            }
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
        if (closeTree && tree) {
            closeTree.addEventListener('click', function () {
                tree.classList.add('is-dismissed');
                if (toggleTree) toggleTree.textContent = 'Show Tree';
            });
        }
        if (toggleTree && tree) {
            toggleTree.addEventListener('click', function () {
                var hidden = tree.classList.toggle('is-dismissed');
                if (!hidden) tree.classList.add('force-mobile-show');
                toggleTree.textContent = hidden ? 'Show Tree' : 'Hide Tree';
            });
        }

        var mascot = stage.querySelector('[data-bcx-mascot]');
        var closeMascot = stage.querySelector('[data-bcx-close-mascot]');
        var toggleMascot = stage.querySelector('[data-bcx-toggle-mascot]');
        if (closeMascot && mascot) {
            closeMascot.addEventListener('click', function () {
                mascot.classList.add('is-dismissed');
                if (toggleMascot) toggleMascot.textContent = 'Show Spark';
            });
        }
        if (toggleMascot && mascot) {
            toggleMascot.addEventListener('click', function () {
                var hidden = mascot.classList.toggle('is-dismissed');
                if (!hidden) mascot.classList.add('force-mobile-show');
                toggleMascot.textContent = hidden ? 'Show Spark' : 'Hide Spark';
            });
        }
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
        if (closeMascot && mascot) {
            closeMascot.addEventListener('click', function () {
                mascot.classList.add('is-dismissed');
                mascot.classList.remove('force-mobile-show');
                if (toggleMascot) toggleMascot.textContent = 'Show Spark';
            });
        }
        if (toggleMascot && mascot) {
            toggleMascot.addEventListener('click', function () {
                var hidden = mascot.classList.toggle('is-dismissed');
                if (!hidden) mascot.classList.add('force-mobile-show');
                toggleMascot.textContent = hidden ? 'Show Spark' : 'Hide Spark';
            });
        }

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
                ? Math.max(320, Math.floor(window.innerWidth || document.documentElement.clientWidth || rect.width || 1000))
                : Math.max(320, Math.floor(rect.width || window.innerWidth || 1000));
            var nextH = isOverlay
                ? Math.max(240, Math.floor(window.innerHeight || document.documentElement.clientHeight || rect.height || 640))
                : Math.max(260, Math.floor(rect.height || window.innerHeight || 420));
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
            var hy = isOverlay ? height * 0.64 : height * 0.56;
            var by = height;
            var halfTop = Math.max(18, width * 0.022);
            var halfBot = Math.min(width * 0.34, 340);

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
            var yearY = hy + (by - hy) * 0.72;
            ctx.font = '900 ' + Math.round(Math.min(34, Math.max(20, width * 0.026))) + 'px Georgia, serif';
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
            width = Math.max(320, Math.floor(rect.width || window.innerWidth || 1000));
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

        var closeBtn = stage.querySelector('[data-bc-festive-close]');
        if (closeBtn) {
            closeBtn.addEventListener('click', function () {
                stage.classList.add('is-hidden');
                if (slug && window.sessionStorage) {
                    try {
                        window.sessionStorage.setItem('bc_festive_hide_' + slug, '1');
                    } catch (e) {}
                }
            });
        }

        return createParticleEngine(stage);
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
            if (slug === 'christmas' && xmasPreviews[design]) {
                mount.innerHTML = xmasPreviews[design];
            } else if (slug === 'new_year' && nyPreviews[design]) {
                mount.innerHTML = nyPreviews[design];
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
