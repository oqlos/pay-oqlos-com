<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\Channel;

/**
 * Auth-gated HTML UI for a pay-[domena]-com payment & subscription channel.
 */
final class ChannelRenderer
{
    public static function h(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function renderLoginGate(array $cfg, array $handoff = []): string
    {
        $brand = self::h((string)$cfg['brand']);
        $domain = self::h((string)$cfg['domain']);
        $parent = self::h((string)$cfg['parent_domain']);
        $cleanHandoff = ChannelAuth::sanitizeHandoff($handoff);
        $loginHref = '/api.php?op=auth/login' . ($cleanHandoff !== [] ? '&' . http_build_query($cleanHandoff) : '');
        $loginHrefEsc = self::h($loginHref);
        return <<<HTML
<!doctype html>
<html lang="pl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{$brand} Pay — Logowanie wymagane</title>
  <style>
    body { margin:0; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif; background:#0B1020; color:#E2E8F0; display:grid; place-items:center; min-height:100vh; padding:20px; }
    .box { max-width:520px; width:100%; background:#121932; border:1px solid #25335c; border-radius:16px; padding:28px; }
    .pill { display:inline-block; padding:4px 10px; border-radius:999px; border:1px solid #25335c; color:#FBBF24; font-size:0.78rem; font-weight:700; margin-bottom:12px; }
    h1 { font-size:1.5rem; margin:0 0 10px; }
    p { color:#94A3B8; font-size:0.94rem; line-height:1.55; margin:0 0 18px; }
    .btn { display:inline-flex; padding:11px 18px; border-radius:10px; background:linear-gradient(135deg,#38BDF8,#2563EB); color:#fff; text-decoration:none; font-weight:600; }
    .back { display:inline-block; margin-top:14px; color:#38BDF8; font-size:0.88rem; text-decoration:none; }
  </style>
</head>
<body>
  <div class="box">
    <div class="pill">PersonAuth Required &bull; HTTP 401</div>
    <h1>Kanał płatności {$brand} (<span style="color:#38BDF8;">{$domain}</span>)</h1>
    <p>Ten kanał płatności i subskrypcji jest dostępny wyłącznie dla zalogowanych użytkowników. Zaloguj się przez PersonAuth (OTP e-mail), aby zarządzać subskrypcją i przekazać płatność do centralnego routera <strong>api.prototypowanie.pl</strong>.</p>
    <a class="btn" href="{$loginHrefEsc}">Zaloguj się przez PersonAuth &rarr;</a><br>
    <a class="back" href="https://{$parent}">&larr; Wróć do {$parent}</a>
  </div>
</body>
</html>
HTML;
    }

    public static function renderPortal(array $cfg, array $actor, array $plans, array $orders, string $csrf): string
    {
        $brand = self::h((string)$cfg['brand']);
        $domain = self::h((string)$cfg['domain']);
        $email = self::h((string)$actor['email']);
        $routerUrl = self::h((string)$cfg['router_api_url']);
        $plansJson = json_encode($plans, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?: '[]';
        $ordersJson = json_encode($orders, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?: '[]';
        $csrfJson = json_encode($csrf, JSON_HEX_TAG | JSON_HEX_AMP) ?: '""';

        return <<<HTML
<!doctype html>
<html lang="pl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{$brand} Pay — Kanał płatności i subskrypcji</title>
  <style>
    :root { --bg:#0B1020; --card:#121932; --border:#25335c; --text:#E2E8F0; --muted:#94A3B8; --acc:#38BDF8; --ok:#34D399; }
    * { box-sizing:border-box; margin:0; padding:0; }
    body { font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif; background:var(--bg); color:var(--text); line-height:1.55; padding:24px 18px 54px; }
    .wrap { max-width:980px; margin:0 auto; }
    header { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; padding-bottom:18px; border-bottom:1px solid var(--border); margin-bottom:24px; }
    .card { background:var(--card); border:1px solid var(--border); border-radius:14px; padding:22px; margin-bottom:20px; }
    h1 { font-size:1.55rem; } h2 { font-size:1.15rem; margin-bottom:10px; }
    .sub { color:var(--muted); font-size:0.9rem; margin-bottom:12px; }
    label { display:block; font-size:0.84rem; color:var(--muted); margin:10px 0 4px; }
    input, select { width:100%; background:#0B1020; color:var(--text); border:1px solid var(--border); border-radius:8px; padding:9px 11px; }
    .row2 { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
    @media (max-width:720px) { .row2 { grid-template-columns:1fr; } }
    .vat-row { display:flex; gap:8px; align-items:stretch; }
    .vat-row input { flex:1; min-width:0; }
    .status-note { margin-top:8px; padding:8px 10px; border-radius:8px; font-size:0.82rem; border:1px solid var(--border); background:#0B1020; color:var(--muted); }
    .status-note.ok { color:var(--ok); border-color:rgba(52,211,153,.4); }
    .status-note.err { color:#fecaca; border-color:rgba(248,113,113,.4); }
    .status-note.loading { color:var(--acc); border-color:rgba(56,189,248,.4); }
    .btn { display:inline-flex; align-items:center; justify-content:center; padding:10px 16px; border-radius:9px; border:1px solid transparent; background:linear-gradient(135deg,#38BDF8,#2563EB); color:#fff; font-weight:600; cursor:pointer; margin-top:14px; }
    .btn-sm { margin-top:0; padding:8px 12px; font-size:0.84rem; white-space:nowrap; }
    .btn-ghost { background:#0d1429; border-color:var(--border); color:var(--text); }
    .mono { font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; font-size:0.82rem; }
  </style>
</head>
<body>
  <div class="wrap">
    <header>
      <div><strong>{$domain}</strong> &bull; Kanał płatności {$brand} <span class="mono" style="color:var(--ok);">({$email})</span></div>
      <div class="mono">Router: {$routerUrl}</div>
    </header>
    <div class="card">
      <h1>Wybierz plan / subskrypcję</h1>
      <div id="intentNote" class="status-note ok" style="display:none;margin-bottom:14px;"></div>
      <p class="sub">Kanał przekazuje intencję płatności z Twoim krajem rozliczeniowym do centralnego routera <strong>api.prototypowanie.pl</strong>.</p>
      <form id="chForm">
        <label>Plan</label><select id="planSel"></select>
        <div class="row2">
          <div>
            <label for="vatIn">NIP / VAT-UE (autouzupełnianie)</label>
            <div class="vat-row">
              <input id="vatIn" placeholder="np. 5252344078, IE6388047V, DE123456789">
              <button id="lookupVatBtn" class="btn btn-ghost btn-sm" type="button">Pobierz dane firmy</button>
            </div>
          </div>
          <div>
            <label for="ccSel">Kraj rozliczeniowy (operator wg lokalizacji)</label>
            <select id="ccSel">
              <option value="PL">PL — Polska (VAT 23%)</option>
              <option value="DE">DE — Niemcy (UE)</option>
              <option value="CZ">CZ — Czechy (UE)</option>
              <option value="SK">SK — Słowacja (UE)</option>
              <option value="LT">LT — Litwa (UE)</option>
              <option value="NL">NL — Holandia (UE)</option>
              <option value="FR">FR — Francja (UE)</option>
              <option value="IE">IE — Irlandia (UE)</option>
              <option value="AT">AT — Austria (UE)</option>
              <option value="BE">BE — Belgia (UE)</option>
              <option value="BG">BG — Bułgaria (UE)</option>
              <option value="HR">HR — Chorwacja (UE)</option>
              <option value="CY">CY — Cypr (UE)</option>
              <option value="DK">DK — Dania (UE)</option>
              <option value="EE">EE — Estonia (UE)</option>
              <option value="FI">FI — Finlandia (UE)</option>
              <option value="GR">GR — Grecja (UE)</option>
              <option value="ES">ES — Hiszpania (UE)</option>
              <option value="LU">LU — Luksemburg (UE)</option>
              <option value="LV">LV — Łotwa (UE)</option>
              <option value="MT">MT — Malta (UE)</option>
              <option value="PT">PT — Portugalia (UE)</option>
              <option value="RO">RO — Rumunia (UE)</option>
              <option value="SI">SI — Słowenia (UE)</option>
              <option value="SE">SE — Szwecja (UE)</option>
              <option value="HU">HU — Węgry (UE)</option>
              <option value="IT">IT — Włochy (UE)</option>
              <option value="GB">GB — Wielka Brytania (Eksport 0%)</option>
              <option value="CH">CH — Szwajcaria (Eksport 0%)</option>
              <option value="NO">NO — Norwegia (Eksport 0%)</option>
              <option value="US">US — USA (Global 0%)</option>
            </select>
          </div>
        </div>
        <div id="vatStatus" class="status-note" aria-live="polite">Wpisz NIP lub VAT-UE, aby pobrać dane firmy z centralnego routera api.prototypowanie.pl.</div>
        <label for="nameIn">Nazwa firmy / nabywcy</label><input id="nameIn" placeholder="Firma Sp. z o.o.">
        <label for="addrIn">Adres rozliczeniowy</label><input id="addrIn" placeholder="ul. Przykładowa 1, 00-001 Warszawa">
        <button class="btn" type="submit">Utwórz przekierowaną sesję płatności</button>
      </form>
      <pre id="chOut" class="mono" style="margin-top:12px;"></pre>
    </div>
    <div class="card">
      <h2>Moje przekierowane płatności i subskrypcje</h2>
      <div id="ordersBox"></div>
    </div>
  </div>
  <script>
    (function () {
      var PLANS = {$plansJson};
      var ORDERS = {$ordersJson};
      var CSRF = {$csrfJson};
      var sel = document.getElementById('planSel');
      var vatIn = document.getElementById('vatIn');
      var ccSel = document.getElementById('ccSel');
      var nameIn = document.getElementById('nameIn');
      var addrIn = document.getElementById('addrIn');
      var lookupBtn = document.getElementById('lookupVatBtn');
      var vatStatus = document.getElementById('vatStatus');
      var vatTimer = null;
      var lastKey = '';

      sel.innerHTML = PLANS.map(function (p) {
        return '<option value="' + p.id + '">' + p.name + ' (' + (p.net_minor/100).toFixed(2) + ' ' + p.currency + ' / ' + p.interval + ')</option>';
      }).join('');
      var qs = new URLSearchParams(window.location.search);
      var qPlan = qs.get('plan') || '';
      if (qPlan && Array.prototype.some.call(sel.options, function (opt) { return opt.value === qPlan; })) {
        sel.value = qPlan;
      }
      var qIntent = qs.get('intent') || '';
      var qOrder = qs.get('order') || '';
      var intentNote = document.getElementById('intentNote');
      if (intentNote && /^rpay_[a-f0-9]{16,40}$/i.test(qIntent)) {
        intentNote.textContent = 'Przekazana intencja z portalu klienta: ' + qIntent
          + (/^ord_[a-f0-9]{16,32}$/i.test(qOrder) ? ' (zamówienie ' + qOrder + ')' : '');
        intentNote.style.display = 'block';
      }
      function setVatStatus(cls, text) {
        if (!vatStatus) return;
        vatStatus.className = 'status-note' + (cls ? (' ' + cls) : '');
        vatStatus.textContent = text;
      }
      function cleanVat(v) {
        return String(v || '').trim().replace(/^(NIP|VAT)\s*:\s*/i, '').replace(/[\s.-]+/g, '').toUpperCase();
      }
      function readyVat(v) {
        return /^\d{10}$/.test(v) || /^[A-Z]{2}[A-Z0-9]{6,14}$/.test(v);
      }
      async function runLookup(force) {
        var c = cleanVat(vatIn.value);
        if (!c) return;
        if (!force && !readyVat(c)) return;
        var cc = (ccSel.value || 'PL').toUpperCase();
        var key = c + '|' + cc;
        if (!force && key === lastKey) return;
        lastKey = key;
        if (lookupBtn) lookupBtn.disabled = true;
        setVatStatus('loading', 'Sprawdzam dane firmy w routerze api.prototypowanie.pl...');
        try {
          var res = await fetch('/api.php?op=company/lookup&nip=' + encodeURIComponent(c) + '&country=' + encodeURIComponent(cc), { headers: { 'X-Pay-Channel': '1' } });
          var data = await res.json();
          if (!res.ok || !data || !data.ok) throw new Error((data && data.error) || ('Błąd HTTP ' + res.status));
          var comp = data.company || {};
          if (comp.country && ccSel.querySelector('option[value="' + comp.country + '"]')) ccSel.value = comp.country;
          if (comp.name) nameIn.value = comp.name;
          if (comp.address) addrIn.value = comp.address;
          var pref = (comp.country === 'PL' && comp.nip) ? comp.nip : (comp.vat_id || comp.nip || c);
          if (cleanVat(vatIn.value) === c) vatIn.value = pref;
          setVatStatus('ok', 'Pobrano: ' + (comp.name || pref) + (comp.source ? ' [' + comp.source + ']' : ''));
        } catch (e) {
          setVatStatus('err', e.message || 'Nie udało się pobrać danych firmy.');
        } finally {
          if (lookupBtn) lookupBtn.disabled = false;
        }
      }
      vatIn.addEventListener('input', function () {
        clearTimeout(vatTimer);
        var c = cleanVat(vatIn.value);
        if (readyVat(c)) vatTimer = setTimeout(function () { runLookup(false); }, 550);
      });
      vatIn.addEventListener('blur', function () {
        if (readyVat(cleanVat(vatIn.value))) runLookup(false);
      });
      vatIn.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter') { ev.preventDefault(); runLookup(true); }
      });
      if (lookupBtn) lookupBtn.addEventListener('click', function () { runLookup(true); });
      function renderOrders() {
        var box = document.getElementById('ordersBox');
        if (!ORDERS.length) { box.innerHTML = '<p class="sub">Brak zamówień w tym kanale.</p>'; return; }
        box.innerHTML = ORDERS.map(function (o) {
          return '<div style="padding:10px 0;border-bottom:1px dashed var(--border);">'
            + '<strong>' + o.plan_name + '</strong> &middot; ' + (o.gross_minor/100).toFixed(2) + ' ' + o.currency
            + ' &middot; <span class="mono">provider=' + o.selected_provider + ' (' + o.routing_source + ')</span></div>';
        }).join('');
      }
      renderOrders();
      document.getElementById('chForm').addEventListener('submit', async function (ev) {
        ev.preventDefault();
        var res = await fetch('/api.php?op=orders/create', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-Pay-Channel': '1', 'X-CSRF': CSRF },
          body: JSON.stringify({
            plan_id: sel.value,
            buyer_country: ccSel.value,
            buyer_vat_id: vatIn.value,
            buyer_name: nameIn.value,
            buyer_address: addrIn.value
          })
        });
        var data = await res.json();
        document.getElementById('chOut').textContent = JSON.stringify(data, null, 2);
        if (data.ok && data.order) { ORDERS.unshift(data.order); renderOrders(); }
      });
    })();
  </script>
</body>
</html>
HTML;
    }
}
