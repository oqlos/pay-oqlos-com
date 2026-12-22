<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\Channel;

use RuntimeException;

/**
 * Mandatory PersonAuth OIDC + PKCE S256 login gate for pay.oqlos.com.
 */
final class ChannelAuth
{
    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_name('pay_pay_oqlos_com');
        session_set_cookie_params([
            'lifetime' => 3600,
            'path' => '/',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(24));
        }
    }

    public static function csrfToken(): string
    {
        self::startSession();
        return (string)$_SESSION['csrf'];
    }

    public static function actor(array $cfg): ?array
    {
        if (PHP_SAPI === 'cli-server' && !empty($cfg['allow_loopback'])) {
            $testEmail = getenv('PAY_CHANNEL_TEST_ACTOR_EMAIL');
            if (is_string($testEmail) && filter_var($testEmail, FILTER_VALIDATE_EMAIL)) {
                self::startSession();
                return [
                    'sub' => 'pa_test_' . substr(hash('sha256', $testEmail), 0, 16),
                    'email' => strtolower(trim($testEmail)),
                    'exp' => time() + 3600,
                ];
            }
        }
        self::startSession();
        $u = $_SESSION['channel_user'] ?? null;
        if (!is_array($u) || empty($u['sub']) || empty($u['email']) || self::isSessionExpired($u, time())) {
            unset($_SESSION['channel_user']);
            return null;
        }
        return $u;
    }

    public static function requireUser(array $cfg): array
    {
        $actor = self::actor($cfg);
        if ($actor === null) {
            throw new RuntimeException('Kanał płatności dostępny wyłącznie dla zalogowanych użytkowników PersonAuth.', 401);
        }
        return $actor;
    }

    public static function requireCsrf(): void
    {
        self::startSession();
        if (($_SERVER['HTTP_X_PAY_CHANNEL'] ?? '') !== '1') {
            throw new RuntimeException('Brak wymaganego nagłówka X-Pay-Channel: 1.', 403);
        }
        $sent = (string)($_SERVER['HTTP_X_CSRF'] ?? '');
        $expected = (string)($_SESSION['csrf'] ?? '');
        if (!self::isValidCsrfFormat($sent) || !self::isValidCsrfFormat($expected) || !hash_equals($expected, $sent)) {
            throw new RuntimeException('Nieprawidłowy token CSRF.', 403);
        }
    }

    /**
     * Pure CSRF token format validator: accepts 32..128 hexadecimal characters
     * without touching PHP session state.
     */
    public static function isValidCsrfFormat(string $token): bool
    {
        return preg_match('/\A[0-9a-fA-F]{32,128}\z/', $token) === 1;
    }

    /**
     * Pure OIDC state token format validator: accepts exactly 43 unpadded
     * base64url characters (RFC 4648 section 5) without touching session state.
     */
    public static function isValidStateToken(string $state): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{43}\z/', $state) === 1;
    }

    /**
     * Pure RFC 7636 PKCE code verifier syntax validator: accepts 43..128
     * unreserved characters [A-Za-z0-9._~-] without touching session state.
     */
    public static function isValidPkceVerifier(string $verifier): bool
    {
        return preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/', $verifier) === 1;
    }

    /**
     * Pure session expiry gate for the channel_user record: expired when the
     * integer exp claim (0 when absent or null) is strictly lower than $now.
     * Mirrors the historical actor() check without touching session state.
     */
    public static function isSessionExpired(array $user, int $now): bool
    {
        return ((int)($user['exp'] ?? 0)) < $now;
    }

    private static function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    /**
     * Pure RFC 7636 S256 code challenge: base64url(sha256($verifier, true))
     * without padding.
     */
    public static function buildPkceChallenge(string $verifier): string
    {
        return self::b64url(hash('sha256', $verifier, true));
    }

    private static function fetchJson(string $url, string $issuer, ?array $form = null, ?string $bearer = null): array
    {
        if (!str_starts_with($url, $issuer . '/') || !extension_loaded('curl')) {
            throw new RuntimeException('Błąd konfiguracji klienta PersonAuth.', 503);
        }
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Nie można zainicjalizować cURL.', 503);
        }
        $headers = ['Accept: application/json'];
        if ($bearer !== null) {
            $headers[] = 'Authorization: Bearer ' . $bearer;
        }
        curl_setopt_array($ch, [
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($form !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($body) || !in_array($code, [200, 204], true)) {
            throw new RuntimeException('Dostawca PersonAuth zwrócił błąd HTTP ' . $code . '.', 502);
        }
        if ($url === $issuer . '/oauth/revoke') {
            return [];
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Nieprawidłowy JSON z PersonAuth.', 502);
        }
        return $decoded;
    }

    public static function sanitizeHandoff(array $query): array
    {
        $clean = [];
        $plan = trim((string)($query['plan'] ?? ''));
        if ($plan !== '' && preg_match('/^[a-z0-9-]{1,40}$/', $plan) === 1) {
            $clean['plan'] = $plan;
        }
        $intent = trim((string)($query['intent'] ?? ''));
        if ($intent !== '' && preg_match('/^rpay_[a-f0-9]{16,40}$/i', $intent) === 1) {
            $clean['intent'] = $intent;
        }
        $order = trim((string)($query['order'] ?? ''));
        if ($order !== '' && preg_match('/^ord_[a-f0-9]{16,32}$/i', $order) === 1) {
            $clean['order'] = $order;
        }
        return $clean;
    }

    public static function buildReturnPath(array $handoff): string
    {
        $clean = self::sanitizeHandoff($handoff);
        return $clean === [] ? '/' : '/?' . http_build_query($clean);
    }

    /**
     * Pure identifier gate for order/intent ids: alphanumerics, "_" and "-",
     * length 4..64; rejects traversal, whitespace and control characters.
     */
    public static function isSafeOrderId(string $id): bool
    {
        return preg_match('/\A[A-Za-z0-9_-]{4,64}\z/', $id) === 1;
    }

    /**
     * Privacy-safe email masker for audit logs and telemetry.
     * Keeps the first local-part character followed by a fixed '***' (never
     * leaking local-part length) and lowercased domain; returns '' for empty
     * or invalid addresses.
     */
    public static function maskEmail(string $email): string
    {
        if ($email === '' || strpbrk($email, "\r\n\0\t") !== false) {
            return '';
        }
        $clean = trim($email);
        if ($clean === '' || strpos($clean, ' ') !== false || filter_var($clean, FILTER_VALIDATE_EMAIL) === false) {
            return '';
        }
        $at = strrpos($clean, '@');
        if ($at === false || $at < 1) {
            return '';
        }
        $local = strtolower(substr($clean, 0, $at));
        $domain = strtolower(substr($clean, $at + 1));
        if ($local === '' || $domain === '') {
            return '';
        }
        $first = function_exists('mb_substr') ? mb_substr($local, 0, 1, 'UTF-8') : substr($local, 0, 1);
        return $first . '***@' . $domain;
    }

    public static function beginLogin(array $cfg, string $plan = '', string $intent = '', string $order = ''): never
    {
        self::startSession();
        $issuer = (string)$cfg['personauth_issuer'];
        $state = self::b64url(random_bytes(32));
        $verifier = self::b64url(random_bytes(48));
        $handoff = self::sanitizeHandoff([
            'plan' => $plan,
            'intent' => $intent,
            'order' => $order,
        ]);
        $_SESSION['oauth_flow'] = [
            'state' => $state,
            'verifier' => $verifier,
            'plan' => (string)($handoff['plan'] ?? ''),
            'handoff' => $handoff,
            'exp' => time() + 300,
        ];
        $authUrl = $issuer . '/oauth/authorize?' . http_build_query([
            'client_id' => $cfg['personauth_client_id'],
            'redirect_uri' => $cfg['personauth_redirect_uri'],
            'response_type' => 'code',
            'scope' => 'openid email',
            'state' => $state,
            'code_challenge' => self::buildPkceChallenge($verifier),
            'code_challenge_method' => 'S256',
        ]);
        header('Cache-Control: no-store');
        header('Location: ' . $authUrl, true, 302);
        exit;
    }

    public static function handleCallback(array $cfg, array $query): string
    {
        self::startSession();
        $issuer = (string)$cfg['personauth_issuer'];
        $clientId = (string)$cfg['personauth_client_id'];
        $flow = $_SESSION['oauth_flow'] ?? null;
        unset($_SESSION['oauth_flow']);
        if (!is_array($flow) || ((int)($flow['exp'] ?? 0)) < time()) {
            throw new RuntimeException('Sesja logowania wygasła.', 403);
        }
        $state = (string)($query['state'] ?? '');
        if (!self::isValidStateToken($state) || !hash_equals((string)$flow['state'], $state)) {
            throw new RuntimeException('Nieprawidłowy parametr state.', 403);
        }
        if (!empty($query['error'])) {
            throw new RuntimeException('Logowanie przerwane: ' . (string)$query['error'], 403);
        }
        $code = (string)($query['code'] ?? '');
        $iss = (string)($query['iss'] ?? $issuer);
        if ($code === '' || strlen($code) > 2048 || $iss !== $issuer) {
            throw new RuntimeException('Nieprawidłowy kod autoryzacji.', 403);
        }
        $tokenResp = self::fetchJson($issuer . '/oauth/token', $issuer, [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'code' => $code,
            'redirect_uri' => $cfg['personauth_redirect_uri'],
            'code_verifier' => (string)$flow['verifier'],
        ]);
        $accessToken = (string)($tokenResp['access_token'] ?? '');
        if ($accessToken === '') {
            throw new RuntimeException('Brak tokenu dostępu PersonAuth.', 502);
        }
        try {
            $info = self::fetchJson($issuer . '/oauth/userinfo', $issuer, null, $accessToken);
            $email = strtolower(trim((string)($info['email'] ?? '')));
            if (($info['iss'] ?? '') !== $issuer
                || ($info['client_id'] ?? '') !== $clientId
                || ($info['email_verified'] ?? false) !== true
                || $email === ''
                || empty($info['sub'])) {
                throw new RuntimeException('Wymagane zweryfikowane konto PersonAuth.', 403);
            }
            session_regenerate_id(true);
            $_SESSION['channel_user'] = [
                'sub' => (string)$info['sub'],
                'email' => $email,
                'exp' => time() + 3600,
            ];
            $_SESSION['csrf'] = bin2hex(random_bytes(24));
        } finally {
            try {
                self::fetchJson($issuer . '/oauth/revoke', $issuer, ['client_id' => $clientId, 'token' => $accessToken]);
            } catch (\Throwable) {
            }
        }
        $handoff = is_array($flow['handoff'] ?? null)
            ? $flow['handoff']
            : ['plan' => (string)($flow['plan'] ?? '')];
        return self::buildReturnPath($handoff);
    }

    public static function logout(): void
    {
        self::startSession();
        unset($_SESSION['channel_user'], $_SESSION['oauth_flow']);
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
}
