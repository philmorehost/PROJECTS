(function () {
  var cfg = window.MERIDIAN_CONFIG || {};
  var siteName = String(cfg.siteName || "FintechFlow");
  var appUrl = String(cfg.appUrl || "");
  var downloadPageUrl = String(cfg.downloadPageUrl || "/DownloadApp.php");
  var businessUrl = String(cfg.businessUrl || "/Business.php");
  var personalUrl = String(cfg.personalUrl || "/");
  var registerUrl = String(cfg.registerUrl || "/web/Register.php");
  var loginUrl = String(cfg.loginUrl || "/web/Login.php");

  function closeMenu() {
    var menu = document.getElementById("sheet");
    var menuButton = document.getElementById("menuBtn");
    if (menu) menu.hidden = true;
    if (menuButton) menuButton.setAttribute("aria-expanded", "false");
  }

  function openMenu() {
    var menu = document.getElementById("sheet");
    var menuButton = document.getElementById("menuBtn");
    if (menu) {
      menu.hidden = false;
      if (menuButton) menuButton.setAttribute("aria-expanded", "true");
    }
  }

  function closeGetSheet() {
    var sheet = document.getElementById("getSheet");
    if (sheet) sheet.hidden = true;
  }

  function openGetSheet() {
    var sheet = document.getElementById("getSheet");
    var body = document.getElementById("getBody");
    if (!sheet || !body) {
      window.location.href = appUrl || downloadPageUrl;
      return;
    }
    body.textContent = "";

    var topRow = document.createElement("div");
    topRow.style.cssText = "display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:14px";
    var title = document.createElement("h3");
    title.id = "getTitle";
    title.style.margin = "0";
    title.textContent = "Get the " + siteName + " app";
    var closeBtn = document.createElement("button");
    closeBtn.type = "button";
    closeBtn.className = "icon-btn";
    closeBtn.setAttribute("aria-label", "Close");
    closeBtn.textContent = "×";
    closeBtn.style.fontSize = "22px";
    closeBtn.addEventListener("click", closeGetSheet);
    topRow.appendChild(title);
    topRow.appendChild(closeBtn);
    body.appendChild(topRow);

    var desc = document.createElement("p");
    desc.className = "small";
    desc.style.margin = "0 0 18px";
    desc.textContent = appUrl
      ? "Download the official mobile app or continue directly in your browser."
      : "No app package URL is published yet. You can create an account or sign in on the web right away.";
    body.appendChild(desc);

    var actions = document.createElement("div");
    actions.style.cssText = "display:flex;flex-direction:column;gap:10px";

    if (appUrl) {
      var dl = document.createElement("a");
      dl.className = "btn primary";
      dl.href = appUrl;
      dl.rel = "noopener noreferrer";
      dl.textContent = "Download App";
      actions.appendChild(dl);
    }

    var dlInfo = document.createElement("a");
    dlInfo.className = appUrl ? "btn ghost" : "btn primary";
    dlInfo.href = downloadPageUrl;
    dlInfo.textContent = appUrl ? "App download page & details" : "Continue to App Info";
    actions.appendChild(dlInfo);

    var webBtn = document.createElement("a");
    webBtn.className = "btn ghost";
    webBtn.href = registerUrl;
    webBtn.textContent = "Create free web account";
    actions.appendChild(webBtn);

    var signBtn = document.createElement("a");
    signBtn.className = "btn ghost";
    signBtn.href = loginUrl;
    signBtn.textContent = "Log in to web";
    actions.appendChild(signBtn);

    body.appendChild(actions);
    sheet.hidden = false;
  }

  function handleWorld(button) {
    var world = button.getAttribute("data-w");
    if (world !== "personal" && world !== "business") return;
    window.location.href = world === "business" ? businessUrl : personalUrl;
  }

  var onReady = function (fn) {
    if (document.readyState === "loading") {
      document.addEventListener("DOMContentLoaded", fn);
    } else {
      fn();
    }
  };

  onReady(function () {
    var world = document.documentElement.dataset.world;
    document.querySelectorAll('#pswitch [role="radio"][data-w]').forEach(function (choice) {
      var selected = choice.dataset.w === world;
      choice.setAttribute("aria-checked", String(selected));
      choice.tabIndex = selected ? 0 : -1;
    });

    // Header compact pill on scroll
    var nav = document.getElementById("nav");
    if (nav) {
      var syncNav = function () {
        nav.classList.toggle("compact", window.scrollY > 18);
      };
      syncNav();
      window.addEventListener("scroll", syncNav, { passive: true });
    }

    // Reveal animations
    var rvNodes = document.querySelectorAll("[data-rv]");
    if (rvNodes.length) {
      if ("IntersectionObserver" in window) {
        var obs = new IntersectionObserver(function (entries) {
          entries.forEach(function (entry) {
            if (entry.isIntersecting) {
              entry.target.classList.add("in");
              obs.unobserve(entry.target);
            }
          });
        }, { threshold: 0.08 });
        rvNodes.forEach(function (n) { obs.observe(n); });
      } else {
        rvNodes.forEach(function (n) { n.classList.add("in"); });
      }
    }

    // Card 3D flip
    var flipBtn = document.getElementById("flipBtn");
    var card3d = document.getElementById("card3d");
    if (flipBtn && card3d) {
      flipBtn.addEventListener("click", function () {
        var flipped = card3d.classList.toggle("is-flipped");
        flipBtn.textContent = flipped ? "Show front" : "Flip the card";
      });
    }

    // Vault jar scroll-driven Goal progress (scroll down increases, scroll up decreases)
    var vaultSection = document.getElementById("vault-ch");
    var vaultJar = document.getElementById("jar");
    var vaultBal = document.getElementById("jarAmt");
    if (vaultSection && vaultJar && vaultBal) {
      var minSaved = 62000;
      var maxSaved = 400000;
      var minFill = 0.24;
      var maxFill = 0.92;

      var syncVaultProgress = function () {
        var rect = vaultSection.getBoundingClientRect();
        var vh = window.innerHeight || document.documentElement.clientHeight || 800;
        var startTop = vh * 0.9;
        var endTop = vh * 0.15;
        var span = Math.max(120, startTop - endTop);
        var progress = Math.max(0, Math.min(1, (startTop - rect.top) / span));
        var curAmt = minSaved + Math.round((progress * (maxSaved - minSaved)) / 1000) * 1000;
        var curFill = minFill + progress * (maxFill - minFill);
        vaultJar.style.setProperty("--fill", curFill.toFixed(3));
        vaultJar.dataset.progress = progress.toFixed(3);
        vaultBal.textContent = "₦" + curAmt.toLocaleString("en-NG");
      };

      syncVaultProgress();
      window.addEventListener("scroll", syncVaultProgress, { passive: true });
      document.addEventListener("scroll", syncVaultProgress, { passive: true });
      window.addEventListener("resize", syncVaultProgress, { passive: true });
      if ("IntersectionObserver" in window) {
        var vaultThresholds = [];
        for (var vt = 0; vt <= 20; vt++) vaultThresholds.push(vt / 20);
        var vaultObs = new IntersectionObserver(syncVaultProgress, { threshold: vaultThresholds });
        vaultObs.observe(vaultSection);
      }
    }

    // Business chapter rail switcher
    var bstory = document.getElementById("bstory");
    if (bstory) {
      var railBtns = Array.prototype.slice.call(bstory.querySelectorAll(".bs-rail button"));
      var chapters = Array.prototype.slice.call(bstory.querySelectorAll(".bs-ch"));
      var activateChapter = function (idx) {
        chapters.forEach(function (ch, i) {
          ch.classList.toggle("is-active", i === idx);
        });
        railBtns.forEach(function (btn, i) {
          if (i === idx) btn.setAttribute("aria-current", "step");
          else btn.removeAttribute("aria-current");
        });
      };
      if (chapters.length && railBtns.length) {
        activateChapter(0);
        railBtns.forEach(function (btn, idx) {
          btn.addEventListener("click", function () {
            activateChapter(idx);
          });
        });
      }
    }
  });

  document.addEventListener("click", function (event) {
    var target = event.target;
    if (!(target instanceof Element)) return;

    var worldButton = target.closest('[role="radio"][data-w]');
    if (worldButton) {
      event.preventDefault();
      handleWorld(worldButton);
      return;
    }

    var menuButton = target.closest("#menuBtn");
    if (menuButton) {
      event.preventDefault();
      var menu = document.getElementById("sheet");
      if (menu && menu.hidden) openMenu();
      else closeMenu();
      return;
    }

    if (target.closest("#menuClose") || (target.id === "sheet")) {
      closeMenu();
      return;
    }

    var openGet = target.closest("[data-open-get]");
    if (openGet) {
      event.preventDefault();
      openGetSheet();
      return;
    }

    if (target.id === "getSheet") {
      closeGetSheet();
      return;
    }

    var menuLink = target.closest("#sheet a[href]");
    if (menuLink) {
      closeMenu();
    }
  });

  document.addEventListener("keydown", function (event) {
    if (event.key === "Escape") {
      closeMenu();
      closeGetSheet();
    }
  });
})();

/* Dual-app interactive preview */
(function () {
  var section = document.getElementById("duo-ch");
  if (!section) return;

  var cfg = window.MERIDIAN_CONFIG || {};
  var brandName = String(cfg.siteName || "FintechFlow");

  var phoneCornerStyle = document.createElement("style");
  phoneCornerStyle.textContent =
    '.duo-dev[data-open="false"] .duo-r .duo-shell{border-radius:6cqi}';
  document.head.appendChild(phoneCornerStyle);

  var device = section.querySelector("#duoDev");
  var leftScreen = section.querySelector("#duoL");
  var rightScreen = section.querySelector("#duoR");
  var cover = section.querySelector("#duoCover");
  var toggle = section.querySelector("#duoToggle");
  var steps = Array.prototype.slice.call(section.querySelectorAll(".duo-steps button[data-app]"));
  var leftHalf = section.querySelector(".duo-l");
  if (!device || !leftScreen || !rightScreen || !cover || !toggle || !leftHalf) return;

  var state = { app: "personal", open: false, paid: false, receipt: false, busy: false };
  var formatMoney = function (amount) { return "₦" + amount.toLocaleString("en-NG"); };
  var brands = { personal: brandName, business: brandName + " Business" };
  var checkmark = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>';

  function esc(str) {
    return String(str).replace(/[&<>"']/g, function (c) {
      return ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[c];
    });
  }

  function actionButton(action, label, alternate) {
    return '<button type="button" class="dz-btn' + (alternate ? " alt" : "") + '" data-act="' + action + '"' + (state.busy ? " disabled" : "") + ">" + label + "</button>";
  }

  function screenBar(app) {
    return '<div class="dz-bar"><span>9:41</span><b>' + esc(brands[app]) + "</b></div>";
  }

  function renderPersonal() {
    return [
      screenBar("personal") +
        '<div class="dz-body"><span class="dz-lbl">Personal Wallet</span><span class="dz-small">Balance</span><b class="dz-big">' +
        formatMoney(state.paid ? 95000 : 120000) +
        '</b><div class="dz-list"><span class="dz-small">Recent</span>' +
        (state.paid ? '<div class="dz-row dz-new"><i>AT</i><span>Ada’s Tailoring</span><b>−' + formatMoney(25000) + "</b></div>" : "") +
        '<div class="dz-row"><i>MT</i><span>Data top-up</span><b>−' + formatMoney(2000) + "</b></div></div></div>",
      screenBar("personal") +
        '<div class="dz-body dz-c"><i class="dz-av">AT</i><b class="dz-name">Ada’s Tailoring</b><span class="dz-small">Invoice #0142</span><b class="dz-big">' +
        formatMoney(25000) + "</b>" +
        (state.paid
          ? '<div class="dz-done">' + checkmark + '<span>Paid</span></div>' + actionButton("go-business", "See it in Business →", true)
          : actionButton("pay", state.busy ? "Paying…" : "Pay " + formatMoney(25000))) +
        "</div>"
    ];
  }

  function renderBusiness() {
    return [
      screenBar("business") +
        '<div class="dz-body"><span class="dz-lbl">Ada’s Tailoring</span><span class="dz-small">Business balance</span><b class="dz-big">' +
        formatMoney(state.paid ? 505000 : 480000) +
        '</b><div class="dz-list"><span class="dz-small">Incoming</span>' +
        (state.paid ? '<div class="dz-row dz-new"><i>FA</i><span>Funmi A.</span><b class="dz-in">+' + formatMoney(25000) + "</b></div>" : '<div class="dz-row dz-wait"><span>Waiting for payment</span></div>') +
        "</div></div>",
      screenBar("business") +
        '<div class="dz-body dz-c"><span class="dz-small">Invoice #0142</span><b class="dz-name">Funmi A.</b><b class="dz-big">' +
        formatMoney(25000) + '</b><span class="dz-pill ' + (state.paid ? "ok" : "") + '">' + (state.paid ? "Paid" : "Unpaid") + "</span>" +
        (state.paid
          ? (state.receipt ? '<div class="dz-done">' + checkmark + '<span>Receipt sent</span></div>' + actionButton("restart", "Start again", true) : actionButton("receipt", state.busy ? "Sending…" : "Send receipt"))
          : actionButton("go-personal", "Pay in Personal →", true)) +
        "</div>"
    ];
  }

  function render() {
    var screens = (state.app === "business" ? renderBusiness : renderPersonal)();
    device.dataset.app = state.app;
    leftScreen.innerHTML = screens[0];
    rightScreen.innerHTML = screens[1];
    steps.forEach(function (step) {
      if (step.dataset.app === state.app) step.setAttribute("aria-current", "step");
      else step.removeAttribute("aria-current");
    });
  }

  function setOpen(open) {
    state.open = open;
    device.dataset.open = String(open);
    device.style.setProperty("--a", open ? "0deg" : "180deg");
    device.style.setProperty("--c", open ? "0" : "1");
    device.style.transition = "translate 800ms cubic-bezier(.2,.8,.2,1)";
    leftHalf.style.transition = "transform 800ms cubic-bezier(.2,.8,.2,1)";
    toggle.textContent = open ? "Close the phone" : "Open the phone";
    toggle.setAttribute("aria-expanded", String(open));
    leftScreen.inert = !open;
    rightScreen.inert = !open;
    cover.tabIndex = open ? -1 : 0;
  }

  function selectApp(app) {
    if (!brands[app]) return;
    state.app = app;
    if (!state.open) setOpen(true);
    render();
  }

  function runAction(action) {
    if (state.busy) return;
    var finish = function (update) {
      state.busy = true;
      render();
      window.setTimeout(function () {
        state.busy = false;
        update();
        render();
      }, 450);
    };
    if (action === "pay") finish(function () { state.paid = true; });
    else if (action === "receipt") finish(function () { state.receipt = true; });
    else if (action === "restart") { state.app = "personal"; state.paid = false; state.receipt = false; render(); }
    else if (action.indexOf("go-") === 0) selectApp(action.slice(3));
  }

  section.addEventListener("click", function (event) {
    var step = event.target.closest(".duo-steps button[data-app]");
    if (step) { selectApp(step.dataset.app); return; }
    if (event.target.closest("#duoToggle")) { setOpen(!state.open); return; }
    if (event.target.closest("#duoCover")) { setOpen(true); return; }
    var action = event.target.closest("[data-act]");
    if (action && !action.disabled) runAction(action.dataset.act);
  });

  render();
  setOpen(false);
})();

/* Interactive Globe Transfer Preview (BC-STYLE-TEMPLATE-1 3D dotted globe + Meridian corridor sync) */
(function () {
  var section = document.getElementById("send-ch");
  if (!section) return;

  var destinations = [
    { id: "london", city: "London", country: "United Kingdom", flag: "gb", hubIdx: 1, rot: -10 },
    { id: "new-york", city: "New York", country: "United States", flag: "us", hubIdx: 2, rot: 38 },
    { id: "toronto", city: "Toronto", country: "Canada", flag: "ca", hubIdx: 3, rot: 42 },
    { id: "paris", city: "Paris", country: "France", flag: "fr", hubIdx: 10, rot: -10 },
    { id: "johannesburg", city: "Johannesburg", country: "South Africa", flag: "za", hubIdx: 7, rot: -18 }
  ];
  var origin = { city: "Lagos", hubIdx: 0 };
  var chips = section.querySelector("#destChips");
  var globe = section.querySelector("#homeGlobe");
  var canvas = globe && globe.querySelector("canvas");
  var label = section.querySelector("#globeLabel");
  var sendButton = section.querySelector("#sendBtn");
  var status = section.querySelector("#sendStatus");
  var infoButton = section.querySelector("#transferInfoBtn");
  var info = section.querySelector("#transferInfo");
  if (!chips || !canvas || !label || !sendButton || !status || !infoButton || !info) return;

  var ctx = canvas.getContext("2d");
  if (!ctx) return;

  if (!canvas.hasAttribute("tabindex")) canvas.setAttribute("tabindex", "0");

  var MZ_LAND = (function () {
    var s = atob("AAAAAAAAA4AAAAAAAAAAAAAAAAAAAf4D//+AAAAAAAAAAAAAAAAAP//P//+AAAAAAAfwAAAAAAAAf/+Af/8AAAAAAP//8AAAAAAAf/+Af/8AAAAAD/////AAAf/////gf/8AAfgP////////A//////8f/wAB///////////B//////+P+HAD///////////A///////P4AAHj/////////wA/D/////AAAAPg////////8AAIA/////gAACHH///////wAAAAAP////gAAHE////////gAAAAAH////wAAPv////////wAAAAAD////gAAA/////////wAAAAAD///+AAAD/////////gAAAAAD///8AAAB//D//////gAAAAAD///wAAAPh+B/////+AAAAAAD///gAAAPAv//////8AAAAAAB///AAAAOAAf/////EAAAAAAA///AAAAD8AP/////gwAAAAAAP/8AAAAH+AP/////iAAAAAAAH/8AAAAP//v/////AAAAAAAAD8EAAAAf////////AAAAAAAAD4AAAAA////+f//+AAAAAAAAB4EAAAA///3+D//8AAAAAAAAA8AAAAB///7+B8fgAAAAAAAAAPgAAAB///78B4fggAAAAAAAADgAAAB///9wAwHggAAAAAAAAAwAAAA///+AAwHwwAAAAAAAAAI/AAA////wAgHAwAAAAAAAAAD/wAAf///gAIGAQAAAAAAAAAB/4AAOH//AAACCAAAAAAAAAAB/+AAAD//AAAEOAAAAAAAAAAD//gAAD/+AAAEOAAAAAAAAAAD//wAAD/8AAACOBgAAAAAAAAD//8AAD/8AAABAAYAAAAAAAAD//8AAB/8AAAAcAOAAAAAAAAB//8AAB/8AAAAAAAAAAAAAAAB//4AAB/8QAAAADIAAAAAAAAA//wAAB/8wAAAAP8AAAAAAAAAP/wAAB/4wAAAAf8AAAAAAAAAP/wAAB/4gAAAB/+AAAAAAAAAP/gAAB/wgAAAD//AAAAAAAAAP+AAAA/wAAAAD//gAAAAAAAAf8AAAA/gAAAAD//gAAAAAAAAf8AAAAfAAAAAD//gAAAAAAAAf4AAAAeAAAAADz/gAAAAAAAAfwAAAAAAAAAAAA/AAAAAAAAAfgAAAAAAAAAAAAOAGAAAAAAAeAAAAAAAAAAAAAAAEAAAAAAAeAAAAAAAAAAAAAAAIAAAAAAA8AAAAAAAAAAAAAAAQAAAAAAA8AAAAAAAAAAAAAAAAAAAAAAA4AAAAAAAAAAAAAAAAAAAAAAAQAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA");
    var out = [];
    for (var r = 0; r < 57; r++) {
      var lat = 82.5 - 2.5 * r;
      var skip = Math.max(1, Math.round(1 / Math.cos(lat * Math.PI / 180)));
      for (var c = 0; c < 144; c++) {
        if (c % skip) continue;
        var k = r * 144 + c;
        if ((s.charCodeAt(k >> 3) >> (7 - (k & 7))) & 1) out.push([-178.75 + 2.5 * c, lat]);
      }
    }
    return out;
  })();

  var MZ_HUBS = [
    { name: "Nigeria", lon: 3.4, lat: 6.5, label: true },
    { name: "United Kingdom", lon: -0.1, lat: 51.5, label: true },
    { name: "USA", lon: -74, lat: 40.7, label: true },
    { name: "Canada", lon: -79.4, lat: 43.7, label: true },
    { name: "UAE", lon: 55.3, lat: 25.2, label: true },
    { name: "Kenya", lon: 36.8, lat: -1.3, label: true },
    { name: "Ghana", lon: -0.2, lat: 5.6, label: false },
    { name: "South Africa", lon: 28, lat: -26.2, label: true },
    { name: "China", lon: 113.3, lat: 23.1, label: true },
    { name: "India", lon: 72.9, lat: 19.1, label: true },
    { name: "France", lon: 2.35, lat: 48.9, label: false },
    { name: "Brazil", lon: -46.6, lat: -23.5, label: true },
    { name: "Australia", lon: 151.2, lat: -33.9, label: true },
    { name: "Singapore", lon: 103.8, lat: 1.35, label: true },
    { name: "Mexico", lon: -99.1, lat: 19.4, label: true },
    { name: "Germany", lon: 13.4, lat: 52.5, label: false }
  ];

  var MZ_ROUTES = [[0,1],[0,2],[0,8],[0,4],[1,5],[1,3],[6,1],[7,1],[5,4],[1,9],[2,11],[10,0],[13,12],[14,2],[0,7],[15,6],[8,5],[9,4],[2,1],[13,9]];

  var destinationsById = {};
  destinations.forEach(function (d) { destinationsById[d.id] = d; });
  var selected = destinations[0];
  var routeProgress = 1;
  var sending = false;

  var g = {
    el: canvas,
    rot: -20,
    targetRot: null,
    raf: 0,
    drag: null,
    t0: Date.now(),
    reduce: !!(window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches)
  };

  chips.innerHTML = destinations.map(function (destination) {
    return '<button class="chip" type="button" data-destination="' + destination.id + '" aria-pressed="' + (destination.id === selected.id) + '" aria-label="' + destination.city + ', ' + destination.country + '"><svg class="flag" aria-hidden="true" focusable="false"><use href="#fl-' + destination.flag + '"></use></svg>' + destination.city + "</button>";
  }).join("");

  function getBrandColor() {
    var cs = getComputedStyle(document.documentElement);
    var raw = (cs.getPropertyValue("--accent") || "#287BFF").trim() || "#287BFF";
    var r = 40, gr = 123, b = 255;
    if (raw.charAt(0) === "#") {
      var hex = raw.slice(1);
      if (hex.length === 3) hex = hex[0] + hex[0] + hex[1] + hex[1] + hex[2] + hex[2];
      if (hex.length === 6 && /^[0-9a-fA-F]{6}$/.test(hex)) {
        r = parseInt(hex.slice(0, 2), 16);
        gr = parseInt(hex.slice(2, 4), 16);
        b = parseInt(hex.slice(4, 6), 16);
      }
    } else {
      var m = raw.match(/rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/i);
      if (m) {
        r = Number(m[1]);
        gr = Number(m[2]);
        b = Number(m[3]);
      }
    }
    if ((0.299 * r + 0.587 * gr + 0.114 * b) > 220) {
      r = 40; gr = 123; b = 255;
      raw = "#287BFF";
    }
    return {
      hex: "rgb(" + r + "," + gr + "," + b + ")",
      rgb: r + "," + gr + "," + b,
      raw: raw
    };
  }

  function setLabel(destination) {
    label.innerHTML = '<svg class="flag" aria-hidden="true" focusable="false"><use href="#fl-ng"></use></svg> ' + origin.city + ' to <svg class="flag" aria-hidden="true" focusable="false"><use href="#fl-' + destination.flag + '"></use></svg> ' + destination.city;
    sendButton.textContent = "Preview ₦20,000 to " + destination.city;
  }

  function drawGlobe() {
    var c = g.el;
    if (!c || !c.getContext) return;
    var w = c.clientWidth, h = c.clientHeight;
    if (!w || !h) return;
    var dpr = Math.min(window.devicePixelRatio || 1, 2);
    if (c.width !== Math.round(w * dpr) || c.height !== Math.round(h * dpr)) {
      c.width = Math.round(w * dpr);
      c.height = Math.round(h * dpr);
    }
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    ctx.clearRect(0, 0, w, h);

    var brand = getBrandColor();
    var brandHex = brand.hex;
    var brandRgb = brand.rgb;

    var t = (Date.now() - g.t0) / 1000;
    if (g.targetRot !== null && !g.drag) {
      var diff = ((g.targetRot - g.rot + 540) % 360) - 180;
      if (Math.abs(diff) < 0.6 || g.reduce) {
        g.rot = g.targetRot;
        g.targetRot = null;
      } else {
        g.rot += diff * 0.12;
      }
    } else if (!g.drag && !g.reduce) {
      g.rot += 0.09;
    }

    var R = Math.min(w * 0.42, h * 0.43), cx = w / 2, cy = h / 2 - 10;
    var tilt = 0.32, ct = Math.cos(tilt), st = Math.sin(tilt), rot = g.rot * Math.PI / 180, D = Math.PI / 180;
    var vec = function (lon, lat) {
      var la = lat * D, lo = lon * D + rot;
      return [Math.cos(la) * Math.sin(lo), Math.sin(la), Math.cos(la) * Math.cos(lo)];
    };
    var proj = function (v) {
      var y2 = v[1] * ct - v[2] * st, z2 = v[2] * ct + v[1] * st;
      return { x: cx + R * v[0], y: cy - R * y2, z: z2, out: (v[0] * v[0] + y2 * y2) > 1 };
    };

    var grad = ctx.createRadialGradient(cx - R * 0.3, cy - R * 0.35, R * 0.1, cx, cy, R);
    grad.addColorStop(0, "#FFFFFF");
    grad.addColorStop(1, "#F1EEEF");
    ctx.beginPath();
    ctx.arc(cx, cy, R, 0, Math.PI * 2);
    ctx.fillStyle = grad;
    ctx.fill();
    ctx.lineWidth = 1;
    ctx.strokeStyle = "rgba(11,11,13,0.08)";
    ctx.stroke();

    for (var i = 0; i < MZ_LAND.length; i++) {
      var p = proj(vec(MZ_LAND[i][0], MZ_LAND[i][1]));
      if (p.z <= 0) continue;
      ctx.fillStyle = "rgba(85,85,95," + (0.18 + 0.55 * p.z).toFixed(3) + ")";
      ctx.beginPath();
      ctx.arc(p.x, p.y, 1.1 + 0.9 * p.z, 0, Math.PI * 2);
      ctx.fill();
    }

    var N = 48;
    var selectedHub = selected.hubIdx;
    for (var r = 0; r < MZ_ROUTES.length; r++) {
      var ia = MZ_ROUTES[r][0], ib = MZ_ROUTES[r][1];
      var isActiveRoute = (ia === 0 && ib === selectedHub) || (ib === 0 && ia === selectedHub);
      var a = MZ_HUBS[ia], b = MZ_HUBS[ib];
      var A = [Math.cos(a.lat * D) * Math.sin(a.lon * D), Math.sin(a.lat * D), Math.cos(a.lat * D) * Math.cos(a.lon * D)];
      var B = [Math.cos(b.lat * D) * Math.sin(b.lon * D), Math.sin(b.lat * D), Math.cos(b.lat * D) * Math.cos(b.lon * D)];
      var dot = Math.max(-1, Math.min(1, A[0] * B[0] + A[1] * B[1] + A[2] * B[2]));
      var om = Math.acos(dot), so = Math.sin(om) || 1e-6;
      var lift = 0.12 + 0.22 * (om / Math.PI);
      var pts = [];
      for (var k = 0; k <= N; k++) {
        var s = k / N, f1 = Math.sin((1 - s) * om) / so, f2 = Math.sin(s * om) / so, hgt = 1 + lift * Math.sin(Math.PI * s);
        var px = (f1 * A[0] + f2 * B[0]) * hgt, py = (f1 * A[1] + f2 * B[1]) * hgt, pz = (f1 * A[2] + f2 * B[2]) * hgt;
        var lo = Math.atan2(px, pz) + rot, rr = Math.sqrt(px * px + pz * pz);
        var q = proj([rr * Math.sin(lo), py, rr * Math.cos(lo)]);
        q.vis = q.z > 0 || q.out;
        pts.push(q);
      }
      ctx.lineWidth = isActiveRoute ? 2.2 : 1.3;
      ctx.strokeStyle = "rgba(" + brandRgb + "," + (isActiveRoute ? "0.75" : "0.30") + ")";
      ctx.beginPath();
      var pen = false;
      for (var k2 = 0; k2 < pts.length; k2++) {
        var q2 = pts[k2];
        if (q2.vis) { if (pen) ctx.lineTo(q2.x, q2.y); else ctx.moveTo(q2.x, q2.y); pen = true; }
        else pen = false;
      }
      ctx.stroke();

      if (isActiveRoute && sending) {
        var sweep = Math.floor(Math.max(0, Math.min(1, routeProgress)) * N);
        ctx.lineWidth = 2.6;
        ctx.strokeStyle = brandHex;
        ctx.beginPath();
        var spen = false;
        for (var ks = 0; ks <= sweep; ks++) {
          var qs = pts[ks];
          if (qs.vis) { if (spen) ctx.lineTo(qs.x, qs.y); else ctx.moveTo(qs.x, qs.y); spen = true; }
          else spen = false;
        }
        ctx.stroke();
      }

      if (!g.reduce) {
        var phase = (t * 0.32 + r * 0.137) % 1, head = Math.floor(phase * N);
        for (var j = 0; j < 9; j++) {
          var idx = head - j;
          if (idx < 0) break;
          var q3 = pts[idx];
          if (!q3.vis) continue;
          ctx.fillStyle = "rgba(" + brandRgb + "," + (0.9 * (1 - j / 9)).toFixed(3) + ")";
          ctx.beginPath();
          ctx.arc(q3.x, q3.y, j === 0 ? 3 : 2.2 * (1 - j / 12), 0, Math.PI * 2);
          ctx.fill();
        }
      }
    }

    ctx.font = "600 12px Inter, system-ui, sans-serif";
    ctx.textBaseline = "alphabetic";
    for (var hI = 0; hI < MZ_HUBS.length; hI++) {
      var hb = MZ_HUBS[hI], hp = proj(vec(hb.lon, hb.lat));
      if (hp.z <= 0.05) continue;
      var isSelectedHub = (hI === 0 || hI === selectedHub);
      var pulse = (t * 0.6 + hI * 0.21) % 1;
      if (!g.reduce) {
        ctx.strokeStyle = "rgba(" + brandRgb + "," + ((isSelectedHub ? 0.72 : 0.5) * (1 - pulse)).toFixed(3) + ")";
        ctx.lineWidth = isSelectedHub ? 1.8 : 1.5;
        ctx.beginPath();
        ctx.arc(hp.x, hp.y, 4 + pulse * 12, 0, Math.PI * 2);
        ctx.stroke();
      }
      ctx.fillStyle = brandHex;
      ctx.beginPath();
      ctx.arc(hp.x, hp.y, isSelectedHub ? 4.8 : 4.2, 0, Math.PI * 2);
      ctx.fill();
      ctx.strokeStyle = "#FFFFFF";
      ctx.lineWidth = 1.6;
      ctx.stroke();
      if ((hb.label || isSelectedHub) && hp.z > 0.25) {
        var tw = ctx.measureText(hb.name).width;
        ctx.fillStyle = "rgba(255,255,255," + Math.min(1, hp.z * 1.4).toFixed(2) + ")";
        ctx.beginPath();
        if (ctx.roundRect) ctx.roundRect(hp.x + 9, hp.y - 10, tw + 12, 20, 10);
        else ctx.rect(hp.x + 9, hp.y - 10, tw + 12, 20);
        ctx.fill();
        ctx.fillStyle = "rgba(11,11,13," + Math.min(1, hp.z * 1.4).toFixed(2) + ")";
        ctx.fillText(hb.name, hp.x + 15, hp.y + 4);
      }
    }
  }

  function resizeCanvas() {
    drawGlobe();
  }

  function selectDestination(destination) {
    selected = destination;
    routeProgress = 1;
    status.textContent = "";
    delete status.dataset.state;
    g.targetRot = destination.rot;
    chips.querySelectorAll("button[data-destination]").forEach(function (button) {
      button.setAttribute("aria-pressed", String(button.dataset.destination === destination.id));
    });
    setLabel(destination);
    if (g.reduce) drawGlobe();
  }

  chips.addEventListener("click", function (event) {
    var button = event.target.closest("button[data-destination]");
    if (!button || sending) return;
    if (destinationsById[button.dataset.destination]) selectDestination(destinationsById[button.dataset.destination]);
  });

  sendButton.addEventListener("click", function () {
    if (sending) return;
    sending = true;
    sendButton.disabled = true;
    status.textContent = "Previewing transfer route to " + selected.city + "…";
    routeProgress = 0;
    g.targetRot = selected.rot;
    var started = performance.now();
    var animate = function (now) {
      routeProgress = Math.min(1, (now - started) / 850);
      if (g.reduce) drawGlobe();
      if (routeProgress < 1) { window.requestAnimationFrame(animate); return; }
      sending = false;
      sendButton.disabled = false;
      status.dataset.state = "success";
      status.textContent = "Route previewed: ₦20,000 to " + selected.city + ". Sign in to send a live transfer.";
      if (g.reduce) drawGlobe();
    };
    window.requestAnimationFrame(animate);
  });

  infoButton.addEventListener("click", function () {
    var expanded = infoButton.getAttribute("aria-expanded") !== "true";
    info.hidden = !expanded;
    infoButton.setAttribute("aria-expanded", String(expanded));
  });

  canvas.addEventListener("pointerdown", function (e) {
    g.drag = { x: e.clientX };
    g.targetRot = null;
    canvas.classList.add("is-dragging");
    if (canvas.setPointerCapture) {
      try { canvas.setPointerCapture(e.pointerId); } catch (_) {}
    }
  });
  canvas.addEventListener("pointermove", function (e) {
    if (!g.drag) return;
    g.rot += (e.clientX - g.drag.x) * 0.35;
    g.drag.x = e.clientX;
    if (g.reduce) drawGlobe();
  });
  var endDrag = function () {
    if (!g.drag) return;
    g.drag = null;
    canvas.classList.remove("is-dragging");
  };
  canvas.addEventListener("pointerup", endDrag);
  canvas.addEventListener("pointerleave", endDrag);
  canvas.addEventListener("pointercancel", endDrag);
  canvas.addEventListener("keydown", function (e) {
    if (e.key === "ArrowLeft") { e.preventDefault(); g.targetRot = null; g.rot -= 18; if (g.reduce) drawGlobe(); }
    else if (e.key === "ArrowRight") { e.preventDefault(); g.targetRot = null; g.rot += 18; if (g.reduce) drawGlobe(); }
  });

  if ("ResizeObserver" in window) new ResizeObserver(resizeCanvas).observe(globe);
  window.addEventListener("resize", resizeCanvas);
  selectDestination(selected);

  var loop = function () {
    drawGlobe();
    g.raf = window.requestAnimationFrame(loop);
  };
  if (g.reduce) {
    setTimeout(drawGlobe, 60);
  } else if (window.requestAnimationFrame) {
    loop();
  } else {
    drawGlobe();
  }
})();

/* Currency Swap Preview */
(function () {
  var section = document.getElementById("swap-ch");
  if (!section) return;

  var slider = section.querySelector("#swapAmt");
  var amountLabel = section.querySelector("#swapAmtLbl");
  var output = section.querySelector("#swapOut");
  var rateLabel = section.querySelector("#swapRate");
  var chips = section.querySelector("#swapChips");
  var targetCoin = section.querySelector("#coinTo");
  var swapButton = section.querySelector("#swapBtn");
  var toast = document.getElementById("toast");
  if (!slider || !amountLabel || !output || !rateLabel || !chips || !targetCoin || !swapButton) return;

  var cfgRates = (window.MERIDIAN_CONFIG && window.MERIDIAN_CONFIG.rates) || {};
  var currencies = {
    USD: { name: "dollars", symbol: "$", flag: "fl-us", rate: Number(cfgRates.USD) > 0 ? Number(cfgRates.USD) : 1500 },
    GBP: { name: "pounds", symbol: "£", flag: "fl-gb", rate: Number(cfgRates.GBP) > 0 ? Number(cfgRates.GBP) : 1900 },
    EUR: { name: "euros", symbol: "€", flag: "fl-eu", rate: Number(cfgRates.EUR) > 0 ? Number(cfgRates.EUR) : 1650 }
  };
  var currency = "USD";
  var toastTimer;

  function formatNaira(value) { return "₦" + Number(value).toLocaleString("en-NG"); }
  function formatOutput(value) {
    return new Intl.NumberFormat("en-US", { style: "currency", currency: currency, minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(value);
  }

  function update() {
    var target = currencies[currency];
    var amount = Number(slider.value);
    var converted = amount / target.rate;
    var progress = ((amount - Number(slider.min)) / (Number(slider.max) - Number(slider.min))) * 100;
    amountLabel.textContent = formatNaira(amount);
    output.textContent = formatOutput(converted);
    rateLabel.textContent = (cfgRates[currency] ? "Live rate: " : "Indicative rate: ") + formatNaira(target.rate) + " = " + target.symbol + "1.00";
    slider.style.setProperty("--v", progress + "%");
    swapButton.textContent = "Preview " + formatNaira(amount) + " → " + target.name;
    targetCoin.querySelector("[data-sym]").textContent = target.symbol;
    targetCoin.querySelector("small").innerHTML = '<svg class="flag" aria-hidden="true" focusable="false"><use href="#' + target.flag + '"></use></svg> ' + currency;
    chips.querySelectorAll("button[data-cur]").forEach(function (chip) {
      chip.setAttribute("aria-pressed", String(chip.dataset.cur === currency));
    });
  }

  slider.addEventListener("input", update);
  chips.addEventListener("click", function (event) {
    var chip = event.target.closest("button[data-cur]");
    if (chip && currencies[chip.dataset.cur]) { currency = chip.dataset.cur; update(); }
  });
  swapButton.addEventListener("click", function () {
    var target = currencies[currency];
    var amount = Number(slider.value);
    if (toast) {
      window.clearTimeout(toastTimer);
      toast.textContent = "Quote preview: " + formatNaira(amount) + " ≈ " + formatOutput(amount / target.rate) + ". Sign in to convert.";
      toast.classList.add("on");
      toastTimer = window.setTimeout(function () { toast.classList.remove("on"); }, 2800);
    }
  });
  update();
})();

/* Interactive Airtime Top-up Preview */
(function () {
  var form = document.getElementById("topupForm");
  if (!form) return;
  var networkGroup = form.querySelector("#netChips");
  var amountGroup = form.querySelector("#amtChips");
  var phoneInput = form.querySelector("#phone");
  var result = form.querySelector("#topupRes");
  var message = form.querySelector("#topupMsg");
  var submitButton = form.querySelector('[type="submit"]');
  var walletAmount = document.getElementById("dockAmt");
  if (!networkGroup || !amountGroup || !phoneInput || !result || !message || !submitButton || !walletAmount) return;

  var initialBalance = 250000;
  var balance = initialBalance;
  var amount = 1000;
  var formatNaira = function (v) { return "₦" + Number(v).toLocaleString("en-NG"); };

  function updateButton() { submitButton.textContent = "Preview top up " + formatNaira(amount); }

  networkGroup.addEventListener("click", function (event) {
    var btn = event.target.closest("button");
    if (!btn) return;
    networkGroup.querySelectorAll(".chip").forEach(function (c) { c.setAttribute("aria-pressed", String(c === btn)); });
  });
  amountGroup.addEventListener("click", function (event) {
    var btn = event.target.closest("button[data-v]");
    if (!btn) return;
    amount = Number(btn.dataset.v);
    amountGroup.querySelectorAll(".chip").forEach(function (c) { c.setAttribute("aria-pressed", String(c === btn)); });
    updateButton();
  });
  form.addEventListener("submit", function (event) {
    event.preventDefault();
    var phone = phoneInput.value.trim();
    var digits = phone.replace(/\D/g, "");
    var valid = /^0[789]\d{9}$/.test(digits) || (/^\+234/.test(phone) && digits.length === 13 && /^234[789]\d{9}$/.test(digits));
    if (!valid) {
      message.textContent = "Enter a valid Nigerian mobile number (11 digits or +234).";
      result.classList.remove("done");
      return;
    }
    balance = Math.max(0, balance - amount);
    walletAmount.textContent = formatNaira(balance);
    var netBtn = networkGroup.querySelector('[aria-pressed="true"]');
    var net = netBtn ? netBtn.textContent.trim() : "MTN";
    message.textContent = "Preview: " + formatNaira(amount) + " " + net + " airtime to " + phone + ". Sign in to complete live orders.";
    result.classList.add("done");
  });
  var resetButton = document.getElementById("resetBtn");
  if (resetButton) {
    resetButton.addEventListener("click", function () {
      balance = initialBalance;
      walletAmount.textContent = formatNaira(balance);
      result.classList.remove("done");
      message.textContent = "Demo balance reset. Pick a network and amount, then preview.";
    });
  }
  updateButton();
})();
