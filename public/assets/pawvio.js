/* Pawvio browser tracking – no dependencies.
 *
 * 1. Captures click IDs + UTM from the landing URL (fbclid -> _fbc, gclid, utm_*).
 * 2. Consent first: before the visitor accepts, values only live in sessionStorage.
 *    After "accept" they become first-party cookies, the Pixel loads, and the click is logged.
 * 3. Lead form: one event_id shared by the browser Pixel event and the server CAPI event.
 * 4. Checkout button -> /api/checkout -> Stripe Checkout.
 * 5. Thank-you page: asks the server for the order, fires Pixel Purchase with eventID = order_id.
 *
 * Every Pixel call is mirrored to window.__pawvioEvents so Playwright can assert on it.
 */
(function () {
  'use strict';
  var C = window.PAWVIO || {};
  var DAY = 864e5;
  window.__pawvioEvents = window.__pawvioEvents || [];

  // ---------- helpers ----------
  function getCookie(n) {
    var m = document.cookie.match(new RegExp('(?:^|; )' + n.replace(/[$()*+.?[\\\]^{|}]/g, '\\$&') + '=([^;]*)'));
    return m ? decodeURIComponent(m[1]) : null;
  }
  // Cookies live on the registrable domain (.pixel-aura.si), exactly where Meta's Pixel writes _fbc/_fbp.
  // Writing them host-only (pawvio.pixel-aura.si) creates a SECOND _fbc next to Meta's, and the browser
  // then returns whichever comes first – that is how a stale fbclid ended up on a new click.
  function cookieDomain() {
    var h = location.hostname;
    if (/^[\d.]+$/.test(h) || h.indexOf('.') === -1) return ''; // IP / localhost
    var p = h.split('.');
    var n = (p.length > 2 && p[p.length - 1].length === 2 && /^(co|com|org|net|ac|gov)$/.test(p[p.length - 2])) ? 3 : 2;
    return '.' + p.slice(-n).join('.');
  }
  var DOMAIN = cookieDomain();
  function setCookie(n, v, days) {
    var base = n + '=' + encodeURIComponent(v) + '; Max-Age=' + Math.round(days * 86400) + '; Path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '');
    if (DOMAIN) document.cookie = n + '=; Max-Age=0; Path=/'; // drop a host-only duplicate, if any
    document.cookie = base + (DOMAIN ? '; Domain=' + DOMAIN : '');
  }
  function uuid() {
    if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
      var r = (Math.random() * 16) | 0; return (c === 'x' ? r : (r & 3) | 8).toString(16);
    });
  }
  function ss(k, v) { try { if (v === undefined) return JSON.parse(sessionStorage.getItem(k)); sessionStorage.setItem(k, JSON.stringify(v)); } catch (e) { return null; } }
  function post(path, body) {
    return fetch(C.api + path, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body), credentials: 'same-origin' })
      .then(function (r) { return r.json().then(function (j) { if (!r.ok) throw j; return j; }); });
  }
  var consent = getCookie('pv_consent'); // '1' | '0' | null

  // ---------- 1. capture click data from URL ----------
  var q = new URLSearchParams(location.search);
  var UTM = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];
  var landing = null;
  if (q.get('fbclid') || q.get('gclid') || UTM.some(function (k) { return q.get(k); })) {
    landing = { fbclid: q.get('fbclid'), gclid: q.get('gclid'), utm: {}, ts: Date.now(), url: location.pathname + location.search };
    UTM.forEach(function (k) { if (q.get(k)) landing.utm[k] = q.get(k); });
    ss('pv_landing', landing); // survives until consent decision in this tab
  } else {
    landing = ss('pv_landing');
  }

  function persistLanding() {
    var l = ss('pv_landing');
    if (!l) return null;
    if (l.fbclid) {
      // _fbc = fb.<subdomainIndex>.<creationTime ms>.<fbclid>; only replace when fbclid changed
      var cur = getCookie('_fbc');
      if (!cur || cur.split('.').slice(3).join('.') !== l.fbclid) setCookie('_fbc', 'fb.1.' + l.ts + '.' + l.fbclid, 90);
    }
    if (l.gclid) setCookie('pv_gclid', l.gclid, 90);
    if (Object.keys(l.utm).length) setCookie('pv_utm', JSON.stringify(l.utm), 90); // last-touch attribution
    if (!l.sent) {
      // mark as sent only when the server stored it – a failed call is retried on the next page view
      post('/track', ctx({ type: 'click', landing_url: l.url, fbclid: l.fbclid }))
        .then(function () { l.sent = true; ss('pv_landing', l); })
        .catch(function () {});
    }
    return l;
  }

  function visitorId() {
    var v = getCookie('pv_vid');
    if (!v) { v = uuid(); if (consent === '1') setCookie('pv_vid', v, 365); else ss('pv_vid', v); }
    return v;
  }

  // Context sent with every server call. Without consent we only send what is needed to fulfil the order.
  function ctx(extra) {
    var l = ss('pv_landing') || {};
    var utm = {};
    try { utm = JSON.parse(getCookie('pv_utm') || 'null') || l.utm || {}; } catch (e) { utm = l.utm || {}; }
    var o = {
      consent: consent === '1',
      visitor_id: getCookie('pv_vid') || ss('pv_vid') || visitorId(),
      market: C.market, breed: C.breed || null, page: location.pathname,
    };
    if (consent === '1') {
      o.fbc = getCookie('_fbc'); o.fbp = getCookie('_fbp');
      o.gclid = getCookie('pv_gclid') || l.gclid || null; o.utm = utm;
    }
    for (var k in extra) o[k] = extra[k];
    return o;
  }

  // ---------- 2. consent + Pixel ----------
  function loadPixel() {
    if (window.fbq || !C.pixelId) return;
    /* Meta Pixel base code (unchanged except for the wrapper) */
    !function (f, b, e, v, n, t, s) { if (f.fbq) return; n = f.fbq = function () { n.callMethod ? n.callMethod.apply(n, arguments) : n.queue.push(arguments) }; if (!f._fbq) f._fbq = n; n.push = n; n.loaded = !0; n.version = '2.0'; n.queue = []; t = b.createElement(e); t.async = !0; t.src = v; s = b.getElementsByTagName(e)[0]; s.parentNode.insertBefore(t, s) }(window, document, 'script', 'https://connect.facebook.net/en_US/fbevents.js');
    fbq('init', C.pixelId);
    track('PageView', {}, null);
  }
  function track(name, params, eventID) {
    window.__pawvioEvents.push({ name: name, params: params, eventID: eventID, at: Date.now() });
    if (consent !== '1' || !window.fbq) return;
    if (eventID) fbq('track', name, params, { eventID: eventID }); else fbq('track', name, params);
  }
  function applyConsent(v) {
    consent = v; setCookie('pv_consent', v, 180);
    var bar = document.getElementById('consent'); if (bar) bar.hidden = true;
    if (v === '1') {
      var tmp = ss('pv_vid'); if (tmp && !getCookie('pv_vid')) setCookie('pv_vid', tmp, 365);
      visitorId(); persistLanding(); loadPixel();
    }
  }
  window.PawvioTrack = { ctx: ctx, consent: applyConsent };

  // ---------- 3–5. page wiring ----------
  document.addEventListener('DOMContentLoaded', function () {
    var bar = document.getElementById('consent');
    if (consent === null && bar) {
      bar.hidden = false;
      bar.addEventListener('click', function (e) { var b = e.target.closest('[data-consent]'); if (b) applyConsent(b.getAttribute('data-consent')); });
    } else if (consent === '1') { persistLanding(); loadPixel(); }

    // Lead form
    var form = document.querySelector('form[data-action="lead"]');
    if (form) form.addEventListener('submit', function (e) {
      e.preventDefault();
      var email = form.email.value.trim();
      if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email) || !form.consent.checked) { form.reportValidity && form.reportValidity(); return; }
      var btn = form.querySelector('button'); btn.disabled = true;
      var eventId = uuid();
      post('/lead', ctx({ email: email, marketing_consent: true, event_id: eventId }))
        .then(function (r) {
          track('Lead', { content_name: C.breed, content_category: 'gelenk-check', currency: C.currency, value: 0 }, r.event_id || eventId);
          form.querySelector('[data-role="lead-ok"]').hidden = false;
          form.querySelector('[data-role="lead-error"]').hidden = true;
          form.email.disabled = true; try { sessionStorage.setItem('pv_email', email); } catch (x) {}
        })
        .catch(function () { form.querySelector('[data-role="lead-error"]').hidden = false; btn.disabled = false; });
    });

    // Checkout
    var buy = document.querySelector('[data-action="checkout"]');
    if (buy) buy.addEventListener('click', function () {
      buy.disabled = true;
      var email = null; try { email = sessionStorage.getItem('pv_email'); } catch (x) {}
      track('InitiateCheckout', { content_ids: [C.breed], currency: C.currency, value: C.value }, null);
      post('/checkout', ctx({ email: email }))
        .then(function (r) { location.href = r.url; })
        .catch(function () { buy.disabled = false; document.querySelector('[data-role="checkout-error"]').hidden = false; });
    });

    // Thank-you page
    var ty = document.querySelector('[data-role="thankyou"]');
    if (ty) {
      var order = q.get('order'), sid = q.get('session_id');
      var status = ty.querySelector('[data-role="thankyou-status"]');
      var tries = 0;
      (function poll() {
        fetch(C.api + '/order?order=' + encodeURIComponent(order || '') + '&session_id=' + encodeURIComponent(sid || ''), { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (o) {
            if (o.status !== 'paid') { if (++tries < 10) return setTimeout(poll, 1500); throw o; }
            status.textContent = ty.getAttribute('data-template').replace('{order}', o.order_id);
            status.setAttribute('data-order', o.order_id);
            var key = 'pv_purchase_' + o.order_id; // never fire twice for one order (reloads)
            if (!localStorage.getItem(key)) {
              track('Purchase', { value: o.value, currency: o.currency, content_ids: [o.breed], content_type: 'product', num_items: 1 }, o.order_id);
              localStorage.setItem(key, '1');
            }
          })
          .catch(function () { status.textContent = '—'; });
      })();
    }
  });
})();
