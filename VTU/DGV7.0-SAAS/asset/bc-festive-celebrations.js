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

    function createParticleEngine(stage) {
        var slug = stage.getAttribute('data-bc-festive') || '';
        var design = stage.getAttribute('data-bc-design') || 'design_1';
        if (slug === 'christmas') {
            var xmasEngine = createChristmasSnowEngine(stage, design);
            bindChristmasControls(stage, xmasEngine);
            return xmasEngine;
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
            if (slug === 'christmas' && xmasPreviews[design]) {
                mount.innerHTML = xmasPreviews[design];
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
