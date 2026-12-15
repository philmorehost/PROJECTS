/**
 * BLOCKPAYNE — Cinematic Thunder & Lightning Preloader
 * Simulates electrical plasma arcs striking the central 3D brand logo,
 * with authentic thunder flashes and smooth cinematic transition upon load.
 */
(function () {
  'use strict';

  var preloader = document.getElementById('bp-preloader');
  if (!preloader) return;

  // Fast bypass for dashboard, headless tests, reduced motion, or repeat navigation in same session
  if (typeof window !== 'undefined') {
    if (window.BP_SPA_STATE || document.querySelector('.bp-app-shell') || document.getElementById('bp-sidebar-drawer') || (window.location && window.location.pathname.indexOf('dashboard') !== -1)) {
      preloader.style.display = 'none';
      preloader.remove();
      return;
    }
    if (window.__BP_DISABLE_PRELOADER || (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches)) {
      preloader.style.display = 'none';
      preloader.remove();
      return;
    }
    try {
      if (sessionStorage.getItem('bp_preloaded')) {
        preloader.style.display = 'none';
        preloader.remove();
        return;
      }
      sessionStorage.setItem('bp_preloaded', '1');
    } catch (_) {}
  }

  var canvas = document.getElementById('bp-lightning-canvas');
  var ctx = canvas && canvas.getContext ? canvas.getContext('2d') : null;
  var bar = document.getElementById('bp-preloader-bar');
  var statusEl = document.getElementById('bp-preloader-status');
  var logoImg = document.getElementById('bp-preloader-logo-img');

  var width = 0;
  var height = 0;
  var bolts = [];
  var isDone = false;
  var startTime = Date.now();
  var minDuration = 120; // Blazing fast 120ms duration for instant responsiveness
  var animFrameId = null;

  function resize() {
    if (!canvas) return;
    width = canvas.width = window.innerWidth;
    height = canvas.height = window.innerHeight;
  }

  if (canvas) {
    resize();
    window.addEventListener('resize', resize);
  }

  // Create a procedural branching lightning bolt
  function createLightningBolt(startX, startY, endX, endY, branchDepth) {
    var segments = [];
    var currentX = startX;
    var currentY = startY;
    var dx = endX - startX;
    var dy = endY - startY;
    var dist = Math.sqrt(dx * dx + dy * dy);
    var steps = Math.max(8, Math.floor(dist / 22));

    segments.push({ x: currentX, y: currentY });

    for (var i = 1; i <= steps; i++) {
      var progress = i / steps;
      var targetX = startX + dx * progress;
      var targetY = startY + dy * progress;
      var sway = (1 - Math.abs(progress - 0.5) * 1.5) * 36;
      var randX = (Math.random() - 0.5) * sway;
      var randY = (Math.random() - 0.5) * sway;

      if (i === steps) {
        currentX = endX;
        currentY = endY;
      } else {
        currentX = targetX + randX;
        currentY = targetY + randY;
      }
      segments.push({ x: currentX, y: currentY });

      // Secondary branches
      if (branchDepth > 0 && Math.random() < 0.22 && i > 2 && i < steps - 2) {
        var bAngle = Math.atan2(dy, dx) + (Math.random() - 0.5) * 1.2;
        var bDist = dist * (0.2 + Math.random() * 0.25);
        var bEndX = currentX + Math.cos(bAngle) * bDist;
        var bEndY = currentY + Math.sin(bAngle) * bDist;
        bolts.push({
          segments: createBranch(currentX, currentY, bEndX, bEndY),
          alpha: 1.0,
          color: Math.random() < 0.6 ? '#38bdf8' : '#f59e0b',
          width: 1.5
        });
      }
    }

    return segments;
  }

  function createBranch(startX, startY, endX, endY) {
    var segs = [{ x: startX, y: startY }];
    var steps = 5;
    for (var i = 1; i <= steps; i++) {
      var p = i / steps;
      var tx = startX + (endX - startX) * p + (Math.random() - 0.5) * 16;
      var ty = startY + (endY - startY) * p + (Math.random() - 0.5) * 16;
      segs.push({ x: tx, y: ty });
    }
    return segs;
  }

  function spawnStrike() {
    if (!canvas || isDone) return;
    var targetX = width / 2 + (Math.random() - 0.5) * 40;
    var targetY = height / 2 + (Math.random() - 0.5) * 40;

    var startX, startY;
    var side = Math.floor(Math.random() * 3);
    if (side === 0) {
      // From top
      startX = width * (0.2 + Math.random() * 0.6);
      startY = -20;
    } else if (side === 1) {
      // From left
      startX = -20;
      startY = height * (0.1 + Math.random() * 0.5);
    } else {
      // From right
      startX = width + 20;
      startY = height * (0.1 + Math.random() * 0.5);
    }

    bolts.push({
      segments: createLightningBolt(startX, startY, targetX, targetY, 2),
      alpha: 1.0,
      color: Math.random() < 0.5 ? '#ffffff' : '#38bdf8',
      width: 2.5 + Math.random() * 1.5
    });

    // Thunder flash illumination
    if (logoImg) {
      logoImg.style.filter = 'drop-shadow(0 0 35px #38bdf8) drop-shadow(0 0 70px #ffffff) brightness(1.6)';
      setTimeout(function () {
        if (logoImg) logoImg.style.filter = '';
      }, 90);
    }
  }

  // Animate lightning frame
  function loop() {
    if (!ctx || isDone) return;
    ctx.clearRect(0, 0, width, height);

    for (var i = bolts.length - 1; i >= 0; i--) {
      var b = bolts[i];
      if (b.segments.length < 2) continue;

      ctx.save();
      ctx.beginPath();
      ctx.moveTo(b.segments[0].x, b.segments[0].y);
      for (var j = 1; j < b.segments.length; j++) {
        ctx.lineTo(b.segments[j].x, b.segments[j].y);
      }
      ctx.strokeStyle = b.color;
      ctx.globalAlpha = Math.max(0, b.alpha);
      ctx.lineWidth = b.width;
      ctx.shadowColor = b.color;
      ctx.shadowBlur = 15;
      ctx.stroke();
      ctx.restore();

      b.alpha -= 0.08;
      if (b.alpha <= 0) {
        bolts.splice(i, 1);
      }
    }

    // Periodically spawn thunder strikes
    if (Math.random() < 0.12 && bolts.length < 4) {
      spawnStrike();
    }

    animFrameId = requestAnimationFrame(loop);
  }

  if (ctx) {
    spawnStrike();
    loop();
  }

  // Rapid progress bar updater
  var progress = 25;
  var progInterval = setInterval(function () {
    if (isDone) {
      clearInterval(progInterval);
      return;
    }
    if (progress < 90) {
      progress += Math.floor(Math.random() * 22) + 12;
      if (progress > 90) progress = 90;
      if (bar) bar.style.width = progress + '%';
      if (statusEl) {
        if (progress > 60) statusEl.textContent = 'Verifying cryptographic rails...';
        else if (progress > 30) statusEl.textContent = 'Loading secure vault assets...';
      }
    }
  }, 40);

  function finish() {
    if (isDone) return;
    isDone = true;
    clearInterval(progInterval);

    if (bar) bar.style.width = '100%';
    if (statusEl) statusEl.textContent = 'Decentralized rails ready';

    // Quick thunder surge
    if (ctx) {
      spawnStrike();
    }

    setTimeout(function () {
      preloader.classList.add('bp-preloader-done');
      setTimeout(function () {
        if (animFrameId) cancelAnimationFrame(animFrameId);
        preloader.remove();
      }, 220);
    }, 60);
  }

  // Handle completion on interactive / DOMContentLoaded / load with minimal delay
  function scheduleFinish() {
    var elapsed = Date.now() - startTime;
    var remaining = Math.max(0, minDuration - elapsed);
    setTimeout(finish, remaining);
  }

  if (document.readyState === 'complete' || document.readyState === 'interactive') {
    scheduleFinish();
  } else {
    document.addEventListener('DOMContentLoaded', scheduleFinish);
    window.addEventListener('load', scheduleFinish);
  }

  // Safety fallback timeout & click-to-skip
  setTimeout(finish, 320);
  preloader.addEventListener('click', finish);
})();
