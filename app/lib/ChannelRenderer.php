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

    public static function renderLoginGate(array $cfg): string
    {
        $brand = self::h((string)$cfg['brand']);
        $domain = self::h((string)$cfg['domain']);
        $parent = self::h((string)$cfg['parent_domain']);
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
    <a class="btn" href="/api.php?op=auth/login">Zaloguj się przez PersonAuth &rarr;</a><br>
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
    .btn { display:inline-flex; padding:10px 16px; border-radius:9px; border:1px solid transparent; background:linear-gradient(135deg,#38BDF8,#2563EB); color:#fff; font-weight:600; cursor:pointer; margin-top:14px; }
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
      <p class="sub">Kanał przekazuje intencję płatności z Twoim krajem rozliczeniowym do centralnego routera <strong>api.prototypowanie.pl</strong>.</p>
      <form id="chForm">
        <label>Plan</label><select id="planSel"></select>
        <label>Kraj rozliczeniowy (wybór operatora wg lokalizacji)</label>
        <select id="ccSel"><option value="PL">PL — Polska (Przelewy24/Tpay/PayU/Stripe)</option><option value="DE">DE — Niemcy (EU Stripe/PayPal)</option><option value="US">US — USA (Global Stripe/PayPal)</option></select>
        <label>NIP / VAT-UE (opcjonalnie)</label><input id="vatIn" placeholder="np. 5250001009 lub DE123456789">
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
      sel.innerHTML = PLANS.map(function (p) {
        return '<option value="' + p.id + '">' + p.name + ' (' + (p.net_minor/100).toFixed(2) + ' ' + p.currency + ' / ' + p.interval + ')</option>';
      }).join('');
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
            buyer_country: document.getElementById('ccSel').value,
            buyer_vat_id: document.getElementById('vatIn').value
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
