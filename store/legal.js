// A store's Terms and Privacy pages: show the store's own name, colour, logo and layout, and link
// back to the store. The store comes from ?m=slug or the store's subdomain (slug.usevelcro.com).
(function () {
  var RESERVED = ['www', 'ramp', 'goat', 'merchant', 'api', 'admin', 'mail'];
  var hostMatch = location.hostname.toLowerCase().match(/^([a-z0-9-]{3,30})\.usevelcro\.com$/);
  var onSubdomain = !!(hostMatch && RESERVED.indexOf(hostMatch[1]) === -1);
  var params = new URLSearchParams(location.search);
  var slug = String(params.get('m') || params.get('store') || '').toLowerCase();
  if (!/^[a-z0-9-]{3,30}$/.test(slug)) slug = onSubdomain ? hostMatch[1] : '';

  var doc = document.body.getAttribute('data-doc') || '';
  var home = onSubdomain ? '/' : (slug ? '/m/' + slug : '/');
  var q = slug ? '?m=' + encodeURIComponent(slug) : '';
  var $ = function (id) { return document.getElementById(id); };

  // Readable brand shades, the same way the store works them out.
  function rgb(hex) { var n = parseInt(hex.slice(1), 16); return [(n >> 16) & 255, (n >> 8) & 255, n & 255]; }
  function lum(c) {
    var v = c.map(function (x) { x /= 255; return x <= 0.03928 ? x / 12.92 : Math.pow((x + 0.055) / 1.055, 2.4); });
    return 0.2126 * v[0] + 0.7152 * v[1] + 0.0722 * v[2];
  }
  function ratio(a, b) { var x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); }
  function readableOn(hex, bgHex) {
    var c = rgb(hex), bg = rgb(bgHex), to = lum(bg) > 0.5 ? [0, 0, 0] : [255, 255, 255];
    for (var t = 0; t <= 1; t += 0.05) {
      var m = c.map(function (v, i) { return Math.round(v + (to[i] - v) * t); });
      if (ratio(m, bg) >= 3.4) return '#' + m.map(function (v) { return v.toString(16).padStart(2, '0'); }).join('');
    }
    return lum(bg) > 0.5 ? '#000000' : '#ffffff';
  }

  function paint(name, color, logo, layout) {
    var dark = layout === 'card';
    document.body.classList.toggle('is-dark', dark);
    document.querySelectorAll('.dyn-store-name').forEach(function (el) { el.textContent = name; });
    $('nav-store-name').textContent = name;
    $('nav-return-label').textContent = 'Back to ' + name;
    $('nav-return-btn').setAttribute('aria-label', 'Back to ' + name);
    document.title = doc ? doc + ' · ' + name : name;
    var box = $('nav-logo-box');
    if (logo) {
      box.style.backgroundImage = 'url("' + String(logo).replace(/"/g, '%22') + '")';
      box.classList.add('has-img');
      box.textContent = '';
    } else {
      box.textContent = name.charAt(0).toUpperCase();
    }
    if (/^#[0-9a-f]{6}$/i.test(color || '')) {
      var root = document.documentElement.style;
      root.setProperty('--brand', color);
      root.setProperty('--on-brand', lum(rgb(color)) > 0.45 ? '#14142b' : '#ffffff');
      root.setProperty('--brand-ink', readableOn(color, dark ? '#0b0d12' : '#ffffff'));
    }
  }

  $('nav-brand-link').href = home;
  $('nav-return-btn').href = home;
  $('footer-terms-link').href = 'terms.html' + q;
  $('footer-privacy-link').href = 'privacy.html' + q;

  // Until the store answers: its name from the link ("ada-crypto" → "Ada Crypto").
  var guess = slug ? slug.split('-').filter(Boolean).map(function (w) { return w[0].toUpperCase() + w.slice(1); }).join(' ') : 'This exchange';
  paint(guess, null, null, null);
  if (!slug) return;
  fetch('/api/merchant/storefront/' + encodeURIComponent(slug))
    .then(function (r) { return r.ok ? r.json() : null; })
    .then(function (j) {
      var s = j && (j.data || j).store;
      if (s && s.name) paint(s.name, s.color, s.logo, s.layout);
    })
    .catch(function () { /* keep the name from the link */ });
})();
