<?php
// OPTIONAL Google sign-in (OAuth 2.0 authorization-code flow, plain PHP +
// cURL — no libraries). Enabled purely by configuration: when the protected
// config (data/config.php) contains a Google client ID, client secret and a
// non-empty email allowlist, the login screen shows "Sign in with Google".
// When it is not configured, nothing in the app changes and no external
// calls are ever made. Password login always remains available.

declare(strict_types=1);

require_once __DIR__ . '/auth.php';

/** Google settings from the protected config, or null when not configured. */
function google_config(): ?array
{
    $cfg = app_config();
    $id = trim((string) ($cfg['google_client_id'] ?? ''));
    $secret = trim((string) ($cfg['google_client_secret'] ?? ''));
    $allow = $cfg['google_allowlist'] ?? [];
    if (!is_array($allow)) {
        $allow = array_filter(array_map('trim', explode(',', (string) $allow)));
    }
    $allow = array_values(array_filter(array_map(
        static fn($e) => strtolower(trim((string) $e)),
        $allow
    )));
    if ($id === '' || $secret === '' || $allow === []) {
        return null;
    }
    return ['client_id' => $id, 'client_secret' => $secret, 'allowlist' => $allow];
}

function google_enabled(): bool
{
    return google_config() !== null;
}

/**
 * Redirect URI derived from the current request, so the same code works on
 * any domain, subdomain root or subdirectory. This exact URI must be added
 * as an authorized redirect URI in the Google Cloud console (see README).
 */
function google_redirect_uri(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $scheme = $https ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $script = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
    return $scheme . '://' . $host . $script . '?page=google_callback';
}

function google_authorize_url(array $g, string $state): string
{
    return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
        'client_id'     => $g['client_id'],
        'redirect_uri'  => google_redirect_uri(),
        'response_type' => 'code',
        'scope'         => 'openid email profile',
        'state'         => $state,
        'access_type'   => 'online',
        'prompt'        => 'select_account',
    ]);
}

/** Small cURL helper. Returns [http_status, decoded_json_or_null, raw_body]. */
function http_request(string $url, ?array $postFields = null): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required for Google sign-in (password log in is unaffected).');
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CONNECTTIMEOUT => 8,
    ]);
    if ($postFields !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields));
    }
    $raw = curl_exec($ch);
    if ($raw === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException('Could not reach Google: ' . $err);
    }
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $json = json_decode((string) $raw, true);
    return [$status, is_array($json) ? $json : null, (string) $raw];
}

/** Exchanges the authorization code for tokens. Returns the token array. */
function google_exchange_code(array $g, string $code): array
{
    [$status, $json] = http_request('https://oauth2.googleapis.com/token', [
        'code'          => $code,
        'client_id'     => $g['client_id'],
        'client_secret' => $g['client_secret'],
        'redirect_uri'  => google_redirect_uri(),
        'grant_type'    => 'authorization_code',
    ]);
    if ($status !== 200 || $json === null || empty($json['id_token'])) {
        throw new RuntimeException('Google sign-in failed at the token exchange.');
    }
    return $json;
}

/**
 * Verifies an ID token using Google's tokeninfo endpoint (Google checks the
 * signature), then independently checks audience, issuer and expiry here.
 * Returns the claims array, or null when the token is not valid for us.
 */
function google_verify_id_token(string $idToken, string $clientId): ?array
{
    [$status, $claims] = http_request(
        'https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($idToken)
    );
    if ($status !== 200 || $claims === null) {
        return null;
    }
    return google_validate_claims($claims, $clientId);
}

/** Pure claim validation — separated so it can be unit-tested with stubs. */
function google_validate_claims(array $claims, string $clientId): ?array
{
    if (($claims['aud'] ?? '') !== $clientId) {
        return null;
    }
    $iss = (string) ($claims['iss'] ?? '');
    if ($iss !== 'accounts.google.com' && $iss !== 'https://accounts.google.com') {
        return null;
    }
    if (!isset($claims['exp']) || (int) $claims['exp'] <= time()) {
        return null;
    }
    if (isset($claims['email_verified']) && $claims['email_verified'] !== true && $claims['email_verified'] !== 'true') {
        return null;
    }
    if (empty($claims['email'])) {
        return null;
    }
    return $claims;
}

/** Case-insensitive allowlist check. */
function google_email_allowed(string $email, array $allowlist): bool
{
    $email = strtolower(trim($email));
    foreach ($allowlist as $allowed) {
        if (strtolower(trim((string) $allowed)) === $email) {
            return true;
        }
    }
    return false;
}

/**
 * The sign-in decision, kept pure for testability:
 *   'ok'             — verified claims + allowlisted email
 *   'not_authorized' — verified claims, email not on the allowlist
 *   'invalid'        — claims missing/invalid
 */
function google_signin_decision(?array $claims, array $allowlist): string
{
    if ($claims === null || empty($claims['email'])) {
        return 'invalid';
    }
    return google_email_allowed((string) $claims['email'], $allowlist) ? 'ok' : 'not_authorized';
}
