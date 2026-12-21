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

    /**
     * Pure HTML escaper for untrusted template values; delegates to self::h()
     * so every string is escaped with ENT_QUOTES | ENT_SUBSTITUTE in UTF-8.
     */
    public static function escapeHtml(string $value): string
    {
        return self::h($value);
    }

    /**
     * Render an oqlos.pay-receipt/v1 document as standalone HTML.
     *
     * All dynamic values pass through self::h(); the document contains no
     * scripts or external assets and is marked noindex,nofollow so receipt
     * pages never enter search indexes.
     *
     * @throws \InvalidArgumentException when an explicit foreign schema is passed
     */
    public static function renderReceiptHtml(array $receipt): string
    {
        $schema = (string)($receipt['schema'] ?? 'oqlos.pay-receipt/v1');
        if ($schema !== 'oqlos.pay-receipt/v1') {
            throw new \InvalidArgumentException('Unsupported receipt schema: ' . $schema);
        }
        $channel = is_array($receipt['channel'] ?? null) ? $receipt['channel'] : [];
        $plan = is_array($receipt['plan'] ?? null) ? $receipt['plan'] : [];
        $amounts = is_array($receipt['amounts'] ?? null) ? $receipt['amounts'] : [];
        $buyer = is_array($receipt['buyer'] ?? null) ? $receipt['buyer'] : [];
        $routing = is_array($receipt['routing'] ?? null) ? $receipt['routing'] : [];
        $entity = is_array($receipt['billing_entity'] ?? null) ? $receipt['billing_entity'] : [];
        $money = static function (int $minor, string $currency): string {
            return number_format($minor / 100, 2, '.', '') . ' ' . self::h(strtoupper($currency));
        };
        $receiptId = self::h((string)($receipt['receipt_id'] ?? ($receipt['id'] ?? ($receipt['order_id'] ?? ''))));
        $orderId = self::h((string)($receipt['order_id'] ?? ''));
        $status = self::h(strtoupper((string)($receipt['status'] ?? '')));
        $paidAt = self::h((string)($receipt['paid_at'] ?? ($receipt['created_at'] ?? '')));
        $brand = self::h((string)($receipt['brand'] ?? 'OqlOS'));
        $domain = self::h((string)($receipt['domain'] ?? ($channel['domain'] ?? '')));
        $email = self::h((string)($receipt['customer_email'] ?? ($buyer['email'] ?? '')));
        $planName = self::h((string)($receipt['plan_name'] ?? ($plan['name'] ?? '')));
        $interval = self::h((string)($receipt['interval'] ?? ($plan['billing_interval'] ?? ($plan['interval'] ?? ''))));
        $provider = self::h((string)($receipt['provider'] ?? ($receipt['selected_provider'] ?? ($routing['selected_provider'] ?? ''))));
        $currency = (string)($receipt['currency'] ?? ($amounts['currency'] ?? 'PLN'));
        $netMinor = (int)($receipt['net_minor'] ?? ($amounts['net_minor'] ?? 0));
        $vatBps = (int)($receipt['vat_bps'] ?? ($amounts['vat_bps'] ?? 0));
        $grossMinor = (int)($receipt['gross_minor'] ?? ($amounts['gross_minor'] ?? 0));
        $vatMinor = array_key_exists('vat_minor', $receipt)
            ? (int)$receipt['vat_minor']
            : (array_key_exists('vat_minor', $amounts) ? (int)$amounts['vat_minor'] : max(0, $grossMinor - $netMinor));
        $vatPct = self::h(number_format($vatBps / 100, 2, '.', ''));
        $net = $money($netMinor, $currency);
        $vatAmount = $money($vatMinor, $currency);
        $gross = $money($grossMinor, $currency);
        $entityId = self::h((string)($entity['id'] ?? ''));
        $entityName = self::h((string)($entity['name'] ?? ''));
        $entityVat = self::h((string)($entity['vat_id'] ?? ''));
        $entityAddr = self::h((string)($entity['address'] ?? ''));
        return <<<HTML
<!doctype html>
<html lang="pl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <meta name="referrer" content="no-referrer">
  <title>{$brand} Pay — Potwierdzenie {$receiptId}</title>
  <style>
    body { margin:0; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif; background:#0B1020; color:#E2E8F0; display:grid; place-items:center; min-height:100vh; padding:20px; }
    .box { max-width:560px; width:100%; background:#121932; border:1px solid #25335c; border-radius:16px; padding:28px; }
    .pill { display:inline-block; padding:4px 10px; border-radius:999px; border:1px solid #25335c; color:#FBBF24; font-size:0.78rem; font-weight:700; margin-bottom:12px; }
    h1 { font-size:1.35rem; margin:0 0 14px; }
    h2 { font-size:1rem; margin:18px 0 6px; }
    table { width:100%; border-collapse:collapse; }
    th { text-align:left; color:#94A3B8; font-size:0.84rem; font-weight:600; padding:6px 10px 6px 0; white-space:nowrap; vertical-align:top; }
    td { padding:6px 0; font-size:0.92rem; }
    .mono { font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; font-size:0.82rem; }
    p { color:#94A3B8; font-size:0.9rem; line-height:1.55; margin:0; }
    .foot { margin-top:16px; font-size:0.82rem; }
  </style>
</head>
<body>
  <div class="box">
    <div class="pill">Potwierdzenie &bull; oqlos.pay-receipt/v1</div>
    <h1>Potwierdzenie płatności &mdash; {$brand}</h1>
    <table>
      <tr><th>Numer potwierdzenia</th><td class="mono">{$receiptId}</td></tr>
      <tr><th>Zamówienie</th><td class="mono">{$orderId}</td></tr>
      <tr><th>Status</th><td class="mono">{$status}</td></tr>
      <tr><th>Data płatności</th><td class="mono">{$paidAt}</td></tr>
      <tr><th>Nabywca</th><td class="mono">{$email}</td></tr>
      <tr><th>Plan / produkt</th><td>{$planName} <span class="mono">({$interval})</span></td></tr>
      <tr><th>Wartość netto</th><td class="mono">{$net}</td></tr>
      <tr><th>VAT</th><td class="mono">{$vatPct}% &middot; {$vatAmount}</td></tr>
      <tr><th>Wartość brutto</th><td class="mono"><strong>{$gross}</strong></td></tr>
      <tr><th>Provider</th><td class="mono">{$provider}</td></tr>
      <tr><th>Kanał</th><td class="mono">{$domain}</td></tr>
    </table>
    <h2>Sprzedawca</h2>
    <p>{$entityName}<br><span class="mono">{$entityAddr}</span><br>VAT: <span class="mono">{$entityVat}</span> &middot; <span class="mono">{$entityId}</span></p>
    <p class="foot">Dokument wygenerowany przez kanał płatności {$brand} ({$domain}); rozliczenie realizuje centralny router <strong>api.prototypowanie.pl</strong>.</p>
  </div>
</body>
</html>
HTML;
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
    :root { --bg:#0B1020; --card:#121932; --border:#25335c; --text:#E2E8F0; --muted:#94A3B8; --acc:#38BDF8; --ok:#34D399; --warn:#FBBF24; --err:#F87171; }
    * { box-sizing:border-box; margin:0; padding:0; }
    body { font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif; background:radial-gradient(1000px 460px at 50% -10%, #17234b 0%, var(--bg) 60%); color:var(--text); line-height:1.55; padding:24px 18px 54px; }
    .wrap { max-width:960px; margin:0 auto; }
    header { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; padding-bottom:18px; border-bottom:1px solid var(--border); margin-bottom:24px; }
    .head-meta { display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
    .badge { display:inline-flex; align-items:center; padding:4px 10px; border-radius:999px; border:1px solid var(--border); background:#0d1429; font-size:0.78rem; color:var(--muted); }
    .card { background:var(--card); border:1px solid var(--border); border-radius:14px; padding:22px; margin-bottom:20px; }
    h1 { font-size:1.5rem; margin-bottom:6px; }
    h2 { font-size:1.12rem; margin-bottom:10px; }
    .sub { color:var(--muted); font-size:0.9rem; margin-bottom:14px; }
    .section-title { font-size:0.78rem; letter-spacing:0.06em; text-transform:uppercase; color:var(--acc); font-weight:700; margin:18px 0 8px; }
    label { display:block; font-size:0.83rem; color:var(--muted); margin:10px 0 5px; }
    input, select { width:100%; height:42px; background:#0B1020; color:var(--text); border:1px solid var(--border); border-radius:9px; padding:0 12px; font-size:0.94rem; transition:border-color .15s; }
    input:focus, select:focus { outline:none; border-color:var(--acc); }
    .row2 { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
    .row3 { display:grid; grid-template-columns:1fr 1.6fr 1.4fr; gap:12px; }
    @media (max-width:720px) { .row2, .row3 { grid-template-columns:1fr; } }
    .vat-row { display:flex; gap:10px; align-items:stretch; }
    .vat-row input { flex:1; min-width:0; }
    .btn { display:inline-flex; align-items:center; justify-content:center; gap:6px; height:42px; padding:0 16px; border-radius:9px; border:1px solid transparent; font-size:0.9rem; font-weight:600; cursor:pointer; text-decoration:none; transition:filter .15s, border-color .15s, opacity .15s; }
    .btn:hover:not(:disabled) { filter:brightness(1.08); }
    .btn:disabled { opacity:0.6; cursor:not-allowed; }
    .btn-primary { background:linear-gradient(135deg,#38BDF8,#2563EB); color:#fff; }
    .btn-secondary { background:#0d1429; border-color:var(--border); color:var(--text); }
    .btn-secondary:hover:not(:disabled) { border-color:var(--acc); }
    .btn-sm { height:34px; padding:0 12px; font-size:0.82rem; white-space:nowrap; }
    .btn-block { width:100%; height:46px; font-size:0.98rem; margin-top:18px; }
    .status-note { margin-top:10px; padding:10px 12px; border-radius:9px; font-size:0.84rem; border:1px solid var(--border); background:#0B1020; color:var(--muted); }
    .status-note.ok { color:var(--ok); border-color:rgba(52,211,153,.4); }
    .status-note.err { color:#fecaca; border-color:rgba(248,113,113,.4); }
    .status-note.loading { color:var(--acc); border-color:rgba(56,189,248,.4); }
    .status-note.warn { color:#fde68a; border-color:rgba(251,191,36,.4); }
    .summary-box { margin-top:12px; padding:14px 16px; border-radius:10px; border:1px solid var(--border); background:#0B1020; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; }
    .summary-box strong { color:#fff; }
    .billing-summary { margin-top:12px; padding:14px 16px; border-radius:10px; border:1px solid rgba(52,211,153,.35); background:#0d192b; display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px; }
    .billing-summary[hidden], #billingFields[hidden], #returnBanner[hidden], #paymentResult[hidden] { display:none; }
    .result-card { margin-top:16px; padding:16px; border-radius:10px; border:1px solid var(--border); background:#0B1020; }
    .result-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(170px,1fr)); gap:10px; margin:10px 0 12px; }
    .result-item { padding:8px 10px; border-radius:8px; background:#121932; border:1px solid var(--border); font-size:0.84rem; }
    .result-item span { display:block; color:var(--muted); font-size:0.75rem; }
    details { margin-top:10px; }
    summary { cursor:pointer; font-size:0.82rem; color:var(--muted); }
    pre { margin-top:8px; padding:10px; border-radius:8px; background:#070b17; border:1px solid var(--border); overflow-x:auto; }
    .mono { font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; font-size:0.82rem; }
  </style>
</head>
<body>
  <div class="wrap">
    <header>
      <div><strong>{$domain}</strong> &bull; Kanał płatności {$brand} <span class="mono" style="color:var(--ok);">({$email})</span></div>
      <div class="head-meta">
        <span class="badge mono">Router: {$routerUrl}</span>
        <button id="logoutBtn" class="btn btn-secondary btn-sm" type="button">Wyloguj</button>
      </div>
    </header>
    <div class="card">
      <div id="returnBanner" class="status-note" hidden></div>
      <div id="intentNote" class="status-note ok" style="display:none;margin-bottom:14px;"></div>
      <h1>Zamów plan lub subskrypcję</h1>
      <p class="sub">Wybierz plan, opcjonalnie pobierz dane firmy po NIP / VAT-UE lub użyj autouzupełniania przeglądarki, a następnie przejdź od razu do płatności przez <strong>api.prototypowanie.pl</strong>.</p>
      <form id="chForm" autocomplete="on" method="post">
        <div class="section-title">1. Wybór planu</div>
        <label for="planSel">Plan / subskrypcja</label>
        <select id="planSel" name="plan_id"></select>
        <div id="priceSummary" class="summary-box"></div>

        <div class="section-title">2. Dane firmy (NIP) i adres rozliczeniowy</div>
        <label for="vatIn">NIP / VAT-UE (opcjonalne pobranie danych firmy)</label>
        <div class="vat-row">
          <input id="vatIn" name="tax_id" type="text" autocomplete="off" placeholder="np. 5252344078, IE6388047V, DE123456789">
          <button id="lookupVatBtn" class="btn btn-secondary" type="button">Pobierz dane po NIP</button>
        </div>
        <div id="vatStatus" class="status-note" aria-live="polite">Wpisz NIP lub VAT-UE, aby pobrać dane firmy z routera api.prototypowanie.pl, albo uzupełnij poniższe pola autouzupełnianiem przeglądarki.</div>

        <div id="billingSummary" class="billing-summary" hidden>
          <div>
            <div style="font-size:0.78rem;color:var(--ok);font-weight:700;text-transform:uppercase;">Dane rozliczeniowe do faktury</div>
            <div id="billingSummaryText" style="margin-top:4px;font-size:0.92rem;"></div>
          </div>
          <button id="toggleBillingBtn" class="btn btn-secondary btn-sm" type="button" aria-expanded="false">Zmień dane rozliczeniowe</button>
        </div>

        <div id="billingFields">
          <label for="nameIn">Nazwa firmy / nabywcy</label>
          <input id="nameIn" name="organization" type="text" autocomplete="organization" placeholder="Firma Sp. z o.o. lub Imię i nazwisko">
          <div class="row2">
            <div>
              <label for="streetIn">Ulica i numer budynku</label>
              <input id="streetIn" name="street-address" type="text" autocomplete="address-line1" placeholder="ul. Marszałkowska 1">
            </div>
            <div>
              <label for="aptIn">Numer lokalu (opcjonalnie)</label>
              <input id="aptIn" name="address-line2" type="text" autocomplete="address-line2" placeholder="lok. 12">
            </div>
          </div>
          <div class="row3">
            <div>
              <label for="postalIn">Kod pocztowy</label>
              <input id="postalIn" name="postal-code" type="text" autocomplete="postal-code" placeholder="00-001">
            </div>
            <div>
              <label for="cityIn">Miejscowość</label>
              <input id="cityIn" name="city" type="text" autocomplete="address-level2" placeholder="Warszawa">
            </div>
            <div>
              <label for="ccSel">Kraj rozliczeniowy (operator wg lokalizacji)</label>
              <select id="ccSel" name="country" autocomplete="country">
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
          <input id="addrIn" name="buyer_address" type="hidden" value="">
        </div>

        <button id="paySubmitBtn" class="btn btn-primary btn-block" type="submit">Przejdź do płatności &rarr;</button>
      </form>
      <div id="paymentResult" class="result-card" hidden></div>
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
      var EU_SET = {AT:1,BE:1,BG:1,HR:1,CY:1,CZ:1,DK:1,EE:1,FI:1,FR:1,DE:1,GR:1,HU:1,IE:1,IT:1,LV:1,LT:1,LU:1,MT:1,NL:1,PT:1,RO:1,SK:1,SI:1,ES:1,SE:1};
      var sel = document.getElementById('planSel');
      var vatIn = document.getElementById('vatIn');
      var ccSel = document.getElementById('ccSel');
      var nameIn = document.getElementById('nameIn');
      var streetIn = document.getElementById('streetIn');
      var aptIn = document.getElementById('aptIn');
      var postalIn = document.getElementById('postalIn');
      var cityIn = document.getElementById('cityIn');
      var addrIn = document.getElementById('addrIn');
      var lookupBtn = document.getElementById('lookupVatBtn');
      var toggleBtn = document.getElementById('toggleBillingBtn');
      var billingSummary = document.getElementById('billingSummary');
      var billingSummaryText = document.getElementById('billingSummaryText');
      var billingFields = document.getElementById('billingFields');
      var vatStatus = document.getElementById('vatStatus');
      var priceSummary = document.getElementById('priceSummary');
      var paySubmitBtn = document.getElementById('paySubmitBtn');
      var paymentResult = document.getElementById('paymentResult');
      var returnBanner = document.getElementById('returnBanner');
      var logoutBtn = document.getElementById('logoutBtn');
      var vatTimer = null;
      var lastKey = '';

      function esc(v) {
        return String(v || '').replace(/[&<>"']/g, function (m) {
          return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m];
        });
      }
      function fmtMoney(minor, curr) {
        return ((Number(minor) || 0) / 100).toFixed(2) + ' ' + esc(curr || 'PLN');
      }
      function composeAddress() {
        var s = streetIn.value.trim();
        var a = aptIn.value.trim();
        var p = postalIn.value.trim();
        var c = cityIn.value.trim();
        var line1 = (s && a) ? (s + ' ' + a) : (s || a);
        var line2 = (p && c) ? (p + ' ' + c) : (p || c);
        if (line1 && line2) return line1 + ', ' + line2;
        return line1 || line2;
      }
      function syncAddr() {
        addrIn.value = composeAddress();
        if (!billingSummary.hidden) {
          refreshBillingSummaryText();
        }
      }
      function refreshBillingSummaryText() {
        var parts = [];
        if (nameIn.value.trim()) parts.push('<strong>' + esc(nameIn.value.trim()) + '</strong>');
        if (vatIn.value.trim()) parts.push('<span class="mono">NIP/VAT: ' + esc(vatIn.value.trim()) + '</span>');
        var addr = composeAddress();
        if (addr) parts.push(esc(addr) + ' (' + esc(ccSel.value) + ')');
        billingSummaryText.innerHTML = parts.join(' &bull; ') || 'Brak uzupełnionych danych firmy.';
      }
      function setBillingCollapsed(collapsed) {
        billingFields.hidden = !!collapsed;
        if (toggleBtn) {
          toggleBtn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
          toggleBtn.textContent = collapsed ? 'Zmień dane rozliczeniowe' : 'Ukryj edycję danych';
        }
      }
      function parseBillingAddress(raw, country) {
        var text = String(raw || '').replace(/\r?\n+/g, ', ').replace(/\s+/g, ' ').trim();
        streetIn.value = '';
        aptIn.value = '';
        postalIn.value = '';
        cityIn.value = '';
        if (!text) { syncAddr(); return; }
        var cc = String(country || 'PL').toUpperCase();
        var m = null;
        if (cc === 'PL') {
          m = text.match(/(?:,\s*|\s+)(\d{2}-\d{3})\s+([^,]+)$/) || text.match(/\b(\d{2}-\d{3})\s+([^,]+)/);
        }
        if (!m) {
          m = text.match(/(?:,\s*|\s+)([A-Z0-9]{2,4}-?\d{3,5}|\d{4,6})\s+([^,]+)$/) || text.match(/\b([A-Z0-9]{2,4}-?\d{3,5}|\d{4,6})\s+([^,]+)/);
        }
        if (m) {
          postalIn.value = m[1].trim();
          cityIn.value = m[2].trim();
          var before = text.slice(0, m.index).replace(/[,\s]+$/, '').trim();
          var after = text.slice(m.index + m[0].length).replace(/^[,\s]+/, '').trim();
          streetIn.value = [before, after].filter(Boolean).join(', ');
        } else {
          streetIn.value = text;
        }
        syncAddr();
      }

      sel.innerHTML = PLANS.map(function (p) {
        return '<option value="' + esc(p.id) + '">' + esc(p.name) + ' (' + fmtMoney(p.net_minor, p.currency) + ' / ' + esc(p.interval) + ')</option>';
      }).join('');

      var qp = new URLSearchParams(window.location.search);
      var qPlan = qp.get('plan') || '';
      if (qPlan && Array.prototype.some.call(sel.options, function (opt) { return opt.value === qPlan; })) {
        sel.value = qPlan;
      }
      var qIntent = qp.get('intent') || '';
      var qOrder = qp.get('order') || '';
      var intentNote = document.getElementById('intentNote');
      if (intentNote && /^rpay_[a-f0-9]{16,40}$/i.test(qIntent)) {
        intentNote.textContent = 'Przekazana intencja z portalu klienta: ' + qIntent
          + (/^ord_[a-f0-9]{16,32}$/i.test(qOrder) ? ' (zamówienie ' + qOrder + ')' : '');
        intentNote.style.display = 'block';
      }
      if (qp.get('paid') === '1') {
        returnBanner.hidden = false;
        returnBanner.className = 'status-note ok';
        returnBanner.textContent = 'Płatność wróciła jako opłacona' + (qp.get('order') ? ' (zamówienie ' + qp.get('order') + ')' : '') + '.';
      } else if (qp.get('cancelled') === '1') {
        returnBanner.hidden = false;
        returnBanner.className = 'status-note warn';
        returnBanner.textContent = 'Płatność została przerwana przed finalizacją' + (qp.get('order') ? ' (zamówienie ' + qp.get('order') + ')' : '') + '. Możesz spróbować ponownie poniżej.';
      }

      function cleanVat(v) {
        return String(v || '').trim().replace(/^(NIP|VAT)\s*:\s*/i, '').replace(/[\s.-]+/g, '').toUpperCase();
      }
      function readyVat(v) {
        return /^\d{10}$/.test(v) || /^[A-Z]{2}[A-Z0-9]{6,14}$/.test(v);
      }
      function updatePriceSummary() {
        var plan = PLANS.find(function (p) { return p.id === sel.value; }) || PLANS[0];
        if (!plan) return;
        var cc = (ccSel.value || 'PL').toUpperCase();
        var clean = cleanVat(vatIn.value);
        var hasEuVat = /^[A-Z]{2}[A-Z0-9]{6,14}$/.test(clean);
        var vatBps = 0;
        var vatLabel = 'Eksport poza UE 0%';
        var routeHint = 'Stripe / PayPal (api.prototypowanie.pl)';
        if (cc === 'PL') {
          vatBps = 2300;
          vatLabel = 'PL VAT 23%';
          routeHint = plan.mode === 'subscription' ? 'Stripe / Przelewy24 / Tpay / PayU' : 'Przelewy24 / Tpay / PayU / Stripe';
        } else if (EU_SET[cc]) {
          vatBps = hasEuVat ? 0 : 2300;
          vatLabel = hasEuVat ? 'UE Reverse Charge 0% (VAT-UE)' : 'UE bez aktywnego VAT-UE (23%)';
          routeHint = 'Stripe / PayPal (UE)';
        }
        var net = Number(plan.net_minor) || 0;
        var vat = Math.round(net * (vatBps / 10000));
        var gross = net + vat;
        priceSummary.innerHTML = '<div><div><strong>' + esc(plan.name) + '</strong></div>'
          + '<div class="mono" style="color:var(--muted);margin-top:2px;">Netto ' + fmtMoney(net, plan.currency)
          + ' + ' + esc(vatLabel) + ' (' + fmtMoney(vat, plan.currency) + ')</div></div>'
          + '<div style="text-align:right;"><div style="font-size:1.12rem;"><strong>Do zapłaty: ' + fmtMoney(gross, plan.currency) + '</strong></div>'
          + '<div class="mono" style="color:var(--muted);">Operatorzy: ' + esc(routeHint) + '</div></div>';
      }

      function setVatStatus(cls, text) {
        if (!vatStatus) return;
        vatStatus.className = 'status-note' + (cls ? (' ' + cls) : '');
        vatStatus.textContent = text;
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
          if (comp.address) {
            parseBillingAddress(comp.address, comp.country || ccSel.value);
          } else {
            syncAddr();
          }
          var pref = (comp.country === 'PL' && comp.nip) ? comp.nip : (comp.vat_id || comp.nip || c);
          if (cleanVat(vatIn.value) === c) vatIn.value = pref;
          billingSummary.hidden = false;
          refreshBillingSummaryText();
          setBillingCollapsed(true);
          updatePriceSummary();
          setVatStatus('ok', 'Pobrano dane firmy: ' + (comp.name || pref) + (comp.source ? ' [' + comp.source + ']' : '') + '. Możesz je opcjonalnie zmienić.');
        } catch (e) {
          setVatStatus('err', e.message || 'Nie udało się pobrać danych firmy.');
        } finally {
          if (lookupBtn) lookupBtn.disabled = false;
        }
      }

      if (toggleBtn) {
        toggleBtn.addEventListener('click', function () {
          setBillingCollapsed(!billingFields.hidden);
        });
      }
      if (logoutBtn) {
        logoutBtn.addEventListener('click', async function () {
          await fetch('/api.php?op=auth/logout', { method: 'POST', headers: { 'X-Pay-Channel': '1', 'X-CSRF': CSRF } });
          window.location.reload();
        });
      }
      [streetIn, aptIn, postalIn, cityIn, nameIn].forEach(function (el) {
        el.addEventListener('input', syncAddr);
      });
      sel.addEventListener('change', updatePriceSummary);
      ccSel.addEventListener('change', function () { syncAddr(); updatePriceSummary(); });
      vatIn.addEventListener('input', function () {
        updatePriceSummary();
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
            + '<strong>' + esc(o.plan_name) + '</strong> &middot; ' + fmtMoney(o.gross_minor, o.currency)
            + ' &middot; <span class="mono">provider=' + esc(o.selected_provider) + ' (' + esc(o.routing_source) + ')</span>'
            + (o.router_intent_id ? (' &middot; <span class="mono">' + esc(o.router_intent_id) + '</span>') : '')
            + '</div>';
        }).join('');
      }
      function renderPaymentResult(data) {
        paymentResult.hidden = false;
        if (!data || !data.ok) {
          paymentResult.innerHTML = '<div class="status-note err">' + esc((data && data.error) || 'Nie udało się utworzyć sesji płatności.') + '</div>';
          return;
        }
        var o = data.order || {};
        var r = (data.routing && data.routing.route) || {};
        var livePsp = Boolean(r.live_psp_available);
        var notice = livePsp
          ? 'Sesja płatności gotowa, ale operator nie zwrócił adresu przekierowania checkout_url.'
          : 'Router api.prototypowanie.pl zarejestrował intencję w trybie fallback (' + esc(o.selected_provider || 'bank_transfer') + ') — bramki płatności online (Stripe/Przelewy24/Tpay/PayU/PayPal) nie mają jeszcze uzupełnionych kluczy w konfiguracji routera.';
        paymentResult.innerHTML = '<div class="status-note ok" style="margin-top:0;">Utworzono intencję płatności w <strong>api.prototypowanie.pl</strong>.</div>'
          + '<div class="result-grid">'
          + '<div class="result-item"><span>Zamówienie / Intencja</span><strong class="mono">' + esc(o.id || '-') + '</strong><div class="mono" style="color:var(--muted);">' + esc(o.router_intent_id || '-') + '</div></div>'
          + '<div class="result-item"><span>Kwota brutto</span><strong>' + fmtMoney(o.gross_minor, o.currency) + '</strong><div class="mono" style="color:var(--muted);">' + esc(r.vat_rule || '') + '</div></div>'
          + '<div class="result-item"><span>Wybrany operator</span><strong class="mono">' + esc(o.selected_provider || '-') + '</strong><div class="mono" style="color:var(--muted);">' + esc(o.routing_source || '-') + '</div></div>'
          + '</div>'
          + '<div class="status-note warn">' + notice + '</div>'
          + '<details><summary>Szczegóły techniczne (JSON)</summary><pre id="chOut" class="mono">' + esc(JSON.stringify(data, null, 2)) + '</pre></details>';
      }

      updatePriceSummary();
      renderOrders();

      document.getElementById('chForm').addEventListener('submit', async function (ev) {
        ev.preventDefault();
        syncAddr();
        var origLabel = paySubmitBtn.textContent;
        paySubmitBtn.disabled = true;
        paySubmitBtn.textContent = 'Przekierowuję do płatności (api.prototypowanie.pl)...';
        try {
          var res = await fetch('/api.php?op=orders/create', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Pay-Channel': '1', 'X-CSRF': CSRF },
            body: JSON.stringify({
              plan_id: sel.value,
              buyer_country: ccSel.value,
              buyer_vat_id: vatIn.value,
              buyer_name: nameIn.value,
              buyer_street: streetIn.value,
              buyer_address_line2: aptIn.value,
              buyer_postal_code: postalIn.value,
              buyer_city: cityIn.value,
              buyer_address: addrIn.value
            })
          });
          var data = await res.json();
          if (data && data.ok && data.order) { ORDERS.unshift(data.order); renderOrders(); }
          var checkoutUrl = String((data && (data.checkout_url || (data.routing && data.routing.intent && data.routing.intent.checkout_url))) || '').trim();
          if (/^(https:\/\/|http:\/\/127\.0\.0\.1)/i.test(checkoutUrl)) {
            paymentResult.hidden = false;
            paymentResult.innerHTML = '<div class="status-note ok" style="margin-top:0;">Przekierowanie do operatora płatności...</div>';
            window.location.assign(checkoutUrl);
            return;
          }
          renderPaymentResult(data);
        } catch (err) {
          renderPaymentResult({ ok: false, error: err && err.message ? err.message : 'Błąd połączenia z kanałem.' });
        } finally {
          paySubmitBtn.disabled = false;
          paySubmitBtn.textContent = origLabel;
        }
      });
    })();
  </script>
</body>
</html>
HTML;
    }
}
