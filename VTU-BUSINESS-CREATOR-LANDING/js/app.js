(() => {
  'use strict';

  const PRELOAD_EFFECTS = [
    { cls: 'dg-preload-fx-0', label: 'Effect 1/3 · Quantum Gyro-Prism 3D' },
    { cls: 'dg-preload-fx-1', label: 'Effect 2/3 · Holo-Cube Z-Depth Bloom' },
    { cls: 'dg-preload-fx-2', label: 'Effect 3/3 · Orbital Core Coin-Flip' }
  ];

  function pickRandomPreloadIndex() {
    let last = -1;
    try {
      const saved = sessionStorage.getItem('dg_last_preload_fx');
      if (saved !== null) last = parseInt(saved, 10);
    } catch (_) {}

    const candidates = [0, 1, 2].filter((idx) => idx !== last);
    const pool = candidates.length > 0 ? candidates : [0, 1, 2];
    const chosen = pool[Math.floor(Math.random() * pool.length)];

    try {
      sessionStorage.setItem('dg_last_preload_fx', String(chosen));
    } catch (_) {}

    return chosen;
  }

  function applyPreloadEffect(preloader, badgeEl, forcedIndex) {
    if (!preloader) return;
    PRELOAD_EFFECTS.forEach((fx) => preloader.classList.remove(fx.cls));
    const idx = typeof forcedIndex === 'number' ? forcedIndex : pickRandomPreloadIndex();
    const chosen = PRELOAD_EFFECTS[idx] || PRELOAD_EFFECTS[0];
    // Force reflow so replayed animations restart cleanly
    void preloader.offsetWidth;
    preloader.classList.add(chosen.cls);
    if (badgeEl) badgeEl.textContent = chosen.label;
  }

  function initPreloader() {
    const preloader = document.getElementById('dg-preloader');
    if (!preloader) return;

    const badgeEl = document.getElementById('dg-preload-badge');
    const skipBtn = document.getElementById('dg-preload-skip');
    const replayBtn = document.getElementById('replayPreloadBtn');
    const prefersReduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    let hideTimer = null;

    function dismiss() {
      if (hideTimer) {
        clearTimeout(hideTimer);
        hideTimer = null;
      }
      preloader.classList.add('is-done');
      preloader.setAttribute('aria-hidden', 'true');
    }

    function launch(indexOverride) {
      preloader.classList.remove('is-done');
      preloader.setAttribute('aria-hidden', 'false');
      applyPreloadEffect(preloader, badgeEl, indexOverride);
      if (hideTimer) clearTimeout(hideTimer);
      hideTimer = setTimeout(dismiss, prefersReduced ? 150 : 820);
    }

    // Immediate non-blocking startup
    if (prefersReduced) {
      dismiss();
    } else {
      // Ensure whichever random class was set inline before paint or here stays synced
      const hasInline = PRELOAD_EFFECTS.some((fx) => preloader.classList.contains(fx.cls));
      if (!hasInline) {
        applyPreloadEffect(preloader, badgeEl);
      }
      hideTimer = setTimeout(dismiss, 820);
    }

    if (skipBtn) skipBtn.addEventListener('click', dismiss);
    preloader.addEventListener('click', (e) => {
      if (e.target === preloader) dismiss();
    });
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && !preloader.classList.contains('is-done')) dismiss();
    });

    if (replayBtn) {
      replayBtn.addEventListener('click', () => {
        launch();
      });
    }
  }

  function initNavbar() {
    const toggle = document.getElementById('navToggle');
    const menu = document.getElementById('navMenu');
    if (!toggle || !menu) return;

    toggle.addEventListener('click', () => {
      const open = menu.classList.toggle('is-open');
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    });

    menu.querySelectorAll('a[href^="#"]').forEach((link) => {
      link.addEventListener('click', () => {
        menu.classList.remove('is-open');
        toggle.setAttribute('aria-expanded', 'false');
      });
    });
  }

  function initProductFilters() {
    const pills = document.querySelectorAll('[data-product-filter]');
    const cards = document.querySelectorAll('[data-product-cat]');
    if (!pills.length || !cards.length) return;

    pills.forEach((pill) => {
      pill.addEventListener('click', () => {
        const target = pill.getAttribute('data-product-filter');
        pills.forEach((p) => p.classList.remove('is-active'));
        pill.classList.add('is-active');

        cards.forEach((card) => {
          const cat = card.getAttribute('data-product-cat');
          const show = target === 'all' || cat === target;
          card.classList.toggle('is-hidden', !show);
        });
      });
    });
  }

  function initFaq() {
    const items = document.querySelectorAll('.faq-item');
    const pills = document.querySelectorAll('[data-faq-filter]');
    const search = document.getElementById('faqSearch');
    if (!items.length) return;

    items.forEach((item) => {
      const btn = item.querySelector('.faq-trigger');
      if (!btn) return;
      btn.addEventListener('click', () => {
        const isOpen = item.classList.toggle('is-open');
        btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
      });
    });

    let activeCat = 'all';

    function filterFaqs() {
      const q = (search ? search.value : '').trim().toLowerCase();
      items.forEach((item) => {
        const cat = item.getAttribute('data-faq-cat') || 'general';
        const text = item.textContent.toLowerCase();
        const matchCat = activeCat === 'all' || cat === activeCat;
        const matchQuery = !q || text.includes(q);
        item.classList.toggle('is-hidden', !(matchCat && matchQuery));
      });
    }

    pills.forEach((pill) => {
      pill.addEventListener('click', () => {
        activeCat = pill.getAttribute('data-faq-filter') || 'all';
        pills.forEach((p) => p.classList.remove('is-active'));
        pill.classList.add('is-active');
        filterFaqs();
      });
    });

    if (search) {
      search.addEventListener('input', filterFaqs);
    }
  }

  function initKnowledgeHub() {
    const navBtns = document.querySelectorAll('[data-kb-target]');
    const chapters = document.querySelectorAll('.kb-chapter');
    const toggleAllBtn = document.getElementById('kbToggleAll');
    if (!chapters.length) return;

    chapters.forEach((ch) => {
      const head = ch.querySelector('.kb-chapter-head');
      if (head) {
        head.addEventListener('click', () => {
          ch.classList.toggle('is-collapsed');
        });
      }
    });

    navBtns.forEach((btn) => {
      btn.addEventListener('click', () => {
        const id = btn.getAttribute('data-kb-target');
        navBtns.forEach((b) => b.classList.remove('is-active'));
        btn.classList.add('is-active');

        const targetEl = document.getElementById(id);
        if (targetEl) {
          targetEl.classList.remove('is-collapsed');
          targetEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
      });
    });

    if (toggleAllBtn) {
      let expanded = true;
      toggleAllBtn.addEventListener('click', () => {
        expanded = !expanded;
        chapters.forEach((ch) => ch.classList.toggle('is-collapsed', !expanded));
        toggleAllBtn.textContent = expanded ? 'Collapse All Chapters' : 'Expand All Chapters';
      });
    }
  }

  function initCopyButtons() {
    document.querySelectorAll('[data-copy]').forEach((btn) => {
      btn.addEventListener('click', async () => {
        const val = btn.getAttribute('data-copy');
        if (!val) return;
        const original = btn.textContent;
        try {
          await navigator.clipboard.writeText(val);
          btn.textContent = 'Copied!';
        } catch (_) {
          const ta = document.createElement('textarea');
          ta.value = val;
          document.body.appendChild(ta);
          ta.select();
          document.execCommand('copy');
          document.body.removeChild(ta);
          btn.textContent = 'Copied!';
        }
        setTimeout(() => { btn.textContent = original; }, 1600);
      });
    });
  }

  function initWhatsAppContactForm() {
    const form = document.getElementById('waContactForm');
    if (!form) return;

    const feedback = document.getElementById('waFeedback');
    const waTarget = '2348086697100';

    form.addEventListener('submit', (e) => {
      e.preventDefault();
      const name = (document.getElementById('wa-name')?.value || '').trim();
      const phone = (document.getElementById('wa-phone')?.value || '').trim();
      const topic = (document.getElementById('wa-topic')?.value || 'General Inquiry').trim();
      const domain = (document.getElementById('wa-domain')?.value || '').trim();
      const message = (document.getElementById('wa-message')?.value || '').trim();

      if (!name || !phone || !message) {
        if (feedback) {
          feedback.innerHTML = 'Please complete your Name, Phone Number, and Message before sending.';
          feedback.classList.add('is-visible');
        }
        return;
      }

      const lines = [
        'Hello DataGifting Team,',
        '',
        `*Name:* ${name}`,
        `*Phone:* ${phone}`,
        `*Interest / Package:* ${topic}`,
        domain ? `*Website / Domain:* ${domain}` : null,
        `*Message:* ${message}`
      ].filter(Boolean);

      const url = `https://wa.me/${waTarget}?text=${encodeURIComponent(lines.join('\n'))}`;
      window.open(url, '_blank', 'noopener,noreferrer');

      if (feedback) {
        feedback.innerHTML = `WhatsApp chat prepared for <strong>+${waTarget}</strong>. If WhatsApp did not open automatically, <a href="${url}" target="_blank" rel="noopener noreferrer" style="color:#6ee7b7;text-decoration:underline;font-weight:700;">click here to launch WhatsApp now</a>.`;
        feedback.classList.add('is-visible');
      }
    });
  }

  function initPWA() {
    if ('serviceWorker' in navigator) {
      window.addEventListener('load', () => {
        navigator.serviceWorker.register('/sw.js').catch(() => {});
      });
    }
  }

  document.addEventListener('DOMContentLoaded', () => {
    initPreloader();
    initNavbar();
    initProductFilters();
    initFaq();
    initKnowledgeHub();
    initCopyButtons();
    initWhatsAppContactForm();
    initPWA();
  });
})();
