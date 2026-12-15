<?php
/**
 * "Connect with TackQuote" for the Zen Cart plugin: connect this store by signing in to
 * TackQuote and approving, instead of copying an API key (new in 1.3.0). The Zen Cart twin
 * of the Magento module's `Model/Connect/ConnectService` and the OpenCart extension's
 * `Connect`. The TackQuote half is tack `apps/api/src/modules/integrations/zencart/connect/`
 * on the shared `storefront-connect` flow (`/v1/storefront-connect/zencart/*`).
 *
 *   1. start    (admin POST `?cmd=tack_quote_connection&action=connect`, securityToken)
 *               The store must be https (http only on a development host). A PKCE
 *               verifier and a random `state` are made; TackQuote is asked, server to
 *               server, to open a connect request naming this store, its admin and the
 *               return page (this same admin page, `action=connect_callback`), with the
 *               verifier's S256 challenge. The verifier and the state's SHA-256 are kept in
 *               THIS ADMIN'S SESSION ($_SESSION) for 15 minutes, never in the browser; the
 *               browser is sent to the consent URL TackQuote answered with, after
 *               consentHost() accepted it.
 *   2. consent  On TackQuote the admin signs in (or creates a workspace) and approves or
 *               cancels. TackQuote sends the browser back to
 *               `<admin>/index.php?cmd=tack_quote_connection&action=connect_callback` with a
 *               one-time `code` (or `error=access_denied`) and the `state` unchanged. Zen
 *               Cart's admin session cookie is SameSite=Lax by default
 *               (admin/includes/init_includes/init_sessions.php, zencart v2.1.0), so that
 *               top-level GET arrives in the admin session that pressed Connect.
 *   3. finish   (admin GET, the logged-in admin) The pending connect of this session is
 *               TAKEN once and the state compared in constant time; only then is the code
 *               exchanged, server to server, with the verifier, for an API key, which the
 *               page stores where a pasted key is (`TACK_API_KEY`) and tests.
 *
 * Disconnect revokes the key in TackQuote when Connect issued it (TackQuote says so in
 * `ping`'s `connectedVia`), then the page removes it from the store. A pasted key keeps
 * working exactly as before. Never reports a success it did not get, and never logs or
 * prints a key, a code or a verifier.
 *
 * Pure: no Zen Cart function or global is touched here. The admin page passes $_SESSION
 * by reference and maps each result code to a TACK_QUOTE_TEXT_CONNECT_* constant, so the
 * flow runs in tests/ConnectFlowTest.php with a scripted transport. PHP 7.0+ syntax, like
 * the rest of this plugin.
 */

if (!defined('DIR_WS_INCLUDES') && !defined('TACK_QUOTE_STANDALONE_TEST')) {
    exit('TackConnect must be loaded after includes/application_top.php.');
}

class TackConnect
{
    const PATH_REQUESTS = '/storefront-connect/zencart/requests';
    const PATH_EXCHANGE = '/storefront-connect/zencart/exchange';
    const PATH_PING = '/integrations/zencart/ping';
    const PATH_REVOKE = '/integrations/zencart/plugin-key/revoke';

    const DEFAULT_API_BASE_URL = 'https://api.tackquote.com/v1';
    const DEFAULT_CONNECT_HOST = 'app.tackquote.com';
    /** tack `ZENCART_CONNECT_PLATFORM.consentPath`. */
    const CONSENT_PATH_SUFFIX = '/auth/connect/zencart';
    /** tack `ZENCART_CONNECT_STORE`, prefix `zcr_`. */
    const REQUEST_ID = '/^zcr_[A-Za-z0-9_-]{22}$/D';
    const B64URL_43 = '/^[A-Za-z0-9_-]{43}$/D';

    /** The admin page and the action TackQuote returns to (tack `validateZenCartConnectSite`). */
    const RETURN_PAGE = 'tack_quote_connection';
    const RETURN_ACTION = 'connect_callback';

    const SESSION_KEY = 'tack_quote_connect_pending';
    const TTL = 900;
    const CAPABILITY_REVOKE = 'plugin_key_revoke';

    const START_HTTPS_REQUIRED = 'https_required';
    const START_ADMIN_SHAPE = 'admin_shape';
    const START_BAD_CONSENT_URL = 'bad_consent_url';
    const FINISH_CONNECTED = 'connected';
    const FINISH_CONNECTED_UNTESTED = 'connected_untested';
    const FINISH_CANCELLED = 'cancelled';
    const FINISH_UNVERIFIED = 'unverified';
    const FINISH_NOT_FINISHED = 'not_finished';
    const FINISH_NO_CODE = 'no_code';
    const FINISH_NO_KEY = 'no_key';
    const FAIL_UNREACHABLE = 'unreachable';
    const FAIL_UNSUPPORTED = 'unsupported';
    const FAIL_BUSY = 'busy';
    const FAIL_PLAN = 'plan';
    const FAIL_REFUSED_START = 'refused_start';
    const FAIL_REFUSED_CODE = 'refused_code';

    /** @var string */
    private $apiBaseUrl;

    /** @var callable fn(string $apiKey): TackApiClient */
    private $clientFactory;

    /**
     * @param string   $apiBaseUrl    TACK_API_URL ('' = the default).
     * @param callable $clientFactory fn(string $apiKey): TackApiClient; '' = no key.
     */
    public function __construct($apiBaseUrl, $clientFactory)
    {
        $api = rtrim(trim((string) $apiBaseUrl), '/');
        $this->apiBaseUrl = $api !== '' ? $api : self::DEFAULT_API_BASE_URL;
        $this->clientFactory = $clientFactory;
    }

    // ── URL rules (pure) ────────────────────────────────────────────────────

    /** tack `isNonPublicStoreHost`: localhost, single label, .local/.localhost/.test/.internal, private IP. */
    public static function isNonPublicHost($host)
    {
        $host = rtrim(strtolower(trim((string) $host, " \t\n\r\0\x0B[]")), '.');
        if ($host === '') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }
        if ($host === 'localhost' || strpos($host, '.') === false) {
            return true;
        }
        foreach (array('.local', '.localhost', '.test', '.internal') as $suffix) {
            if (substr($host, -strlen($suffix)) === $suffix) {
                return true;
            }
        }

        return false;
    }

    /** https, or http on a non-public host. */
    public static function isAllowedUrl($url)
    {
        $parts = parse_url((string) $url);
        if (!is_array($parts) || empty($parts['host'])) {
            return false;
        }
        $scheme = strtolower(isset($parts['scheme']) ? (string) $parts['scheme'] : '');
        if ($scheme === 'https') {
            return true;
        }

        return $scheme === 'http' && self::isNonPublicHost((string) $parts['host']);
    }

    /**
     * The host of the consent page TackQuote answered with, or '' when the browser must not
     * be sent there: https (http only on a dev host), app.tackquote.com when the API URL is
     * the default one, the Zen Cart consent path, and exactly the request id TackQuote just
     * issued. A tampered answer cannot turn the button into an open redirect.
     */
    public static function consentHost($connectUrl, $requestId, $apiBaseUrl)
    {
        if (!preg_match(self::REQUEST_ID, (string) $requestId)) {
            return '';
        }
        $parts = parse_url((string) $connectUrl);
        if (!is_array($parts) || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return '';
        }
        if (!self::isAllowedUrl($connectUrl)) {
            return '';
        }
        $host = strtolower((string) $parts['host']);
        $api = rtrim(trim((string) $apiBaseUrl), '/');
        if (($api === '' || $api === self::DEFAULT_API_BASE_URL) && $host !== self::DEFAULT_CONNECT_HOST) {
            return '';
        }
        $path = isset($parts['path']) ? (string) $parts['path'] : '';
        if (substr($path, -strlen(self::CONSENT_PATH_SUFFIX)) !== self::CONSENT_PATH_SUFFIX) {
            return '';
        }
        $query = array();
        parse_str(isset($parts['query']) ? (string) $parts['query'] : '', $query);
        if (!isset($query['request']) || $query['request'] !== $requestId || count($query) !== 1) {
            return '';
        }

        return $host;
    }

    /**
     * The return URL for an admin base URL (HTTP_SERVER . DIR_WS_ADMIN), or '' when the
     * admin is not one folder directly under the store on the same host and port (the only
     * shape TackQuote accepts: `<store path>/<admin folder>/index.php`).
     */
    public static function returnUrl($siteUrl, $adminUrl)
    {
        $site = parse_url((string) $siteUrl);
        $admin = parse_url((string) $adminUrl);
        if (!is_array($site) || !is_array($admin) || empty($site['host']) || empty($admin['host'])) {
            return '';
        }
        if (strtolower((string) $site['host']) !== strtolower((string) $admin['host'])
            || (isset($site['port']) ? (int) $site['port'] : 0) !== (isset($admin['port']) ? (int) $admin['port'] : 0)
            || strtolower(isset($site['scheme']) ? $site['scheme'] : '') !== strtolower(isset($admin['scheme']) ? $admin['scheme'] : '')) {
            return '';
        }
        $sitePath = rtrim(isset($site['path']) ? (string) $site['path'] : '', '/') . '/';
        $adminPath = rtrim(isset($admin['path']) ? (string) $admin['path'] : '', '/');
        if (strpos($adminPath . '/', $sitePath) !== 0) {
            return '';
        }
        $folder = (string) substr($adminPath, strlen($sitePath));
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $folder)) {
            return '';
        }

        return rtrim((string) $adminUrl, '/') . '/index.php?cmd=' . self::RETURN_PAGE . '&action=' . self::RETURN_ACTION;
    }

    // ── 1. Start ────────────────────────────────────────────────────────────

    /**
     * @param array $session $_SESSION, by reference.
     * @param array $store   {siteUrl, adminUrl, siteName, platformVersion, locale}
     *
     * @return array {redirect} or {result, detail?}
     */
    public function start(array &$session, array $store, $now = null)
    {
        $now = $now === null ? time() : (int) $now;
        $siteUrl = isset($store['siteUrl']) ? (string) $store['siteUrl'] : '';
        $adminUrl = isset($store['adminUrl']) ? (string) $store['adminUrl'] : '';
        if (!self::isAllowedUrl($siteUrl)) {
            return array('result' => self::START_HTTPS_REQUIRED);
        }
        $redirectUri = self::returnUrl($siteUrl, $adminUrl);
        if ($redirectUri === '') {
            return array('result' => self::START_ADMIN_SHAPE);
        }

        $verifier = self::b64url(random_bytes(32));
        $state = self::b64url(random_bytes(32));
        $body = array_filter(array(
            'siteUrl' => $siteUrl,
            'adminUrl' => $adminUrl,
            'redirectUri' => $redirectUri,
            'state' => $state,
            'codeChallenge' => self::challenge($verifier),
            'codeChallengeMethod' => 'S256',
            'siteName' => self::clip(isset($store['siteName']) ? (string) $store['siteName'] : '', 120),
            'pluginVersion' => TackApiClient::VERSION,
            'platformVersion' => self::clip(isset($store['platformVersion']) ? (string) $store['platformVersion'] : '', 32),
            'locale' => self::clip(isset($store['locale']) ? (string) $store['locale'] : '', 20),
        ), function ($value) {
            return $value !== '';
        });

        $answer = $this->client('')->connectCall('POST', self::PATH_REQUESTS, $body);
        if ($answer['status'] < 200 || $answer['status'] >= 300) {
            return $this->failure($answer, 'start');
        }
        $requestId = isset($answer['data']['requestId']) && is_string($answer['data']['requestId']) ? $answer['data']['requestId'] : '';
        $connectUrl = isset($answer['data']['connectUrl']) && is_string($answer['data']['connectUrl']) ? $answer['data']['connectUrl'] : '';
        if (self::consentHost($connectUrl, $requestId, $this->apiBaseUrl) === '') {
            return array('result' => self::START_BAD_CONSENT_URL);
        }

        // One pending connect per admin session: pressing the button again replaces it.
        $session[self::SESSION_KEY] = array(
            'v' => 1,
            'verifier' => $verifier,
            'state' => hash('sha256', $state),
            'iat' => $now,
        );

        return array('redirect' => $connectUrl);
    }

    // ── 3. Finish ───────────────────────────────────────────────────────────

    /**
     * @param array  $session $_SESSION, by reference.
     * @param array  $query   $_GET (only code, state and error are read).
     * @param string $siteUrl This store's base URL, as sent at start.
     *
     * @return array {result, apiKey?, workspace?, detail?}
     */
    public function finish(array &$session, array $query, $siteUrl, $now = null)
    {
        $now = $now === null ? time() : (int) $now;
        $code = isset($query['code']) && is_string($query['code']) ? $query['code'] : '';
        $state = isset($query['state']) && is_string($query['state']) ? $query['state'] : '';
        $error = isset($query['error']) && is_string($query['error']) ? $query['error'] : '';

        // The state is checked against the pending connect BEFORE it is spent: this
        // return is a plain GET anyone can make the admin's browser send, and a wrong
        // state must not cancel the connect in flight. A MATCH spends it at once, so a
        // replay finds nothing (single use). An expired or malformed one is dropped.
        $pending = isset($session[self::SESSION_KEY]) ? $session[self::SESSION_KEY] : null;
        $verifier = self::verifierOf($pending, $state, $now);
        if ($verifier === null) {
            if (!self::isLive($pending, $now)) {
                unset($session[self::SESSION_KEY]);
            }

            return array('result' => self::FINISH_UNVERIFIED);
        }
        unset($session[self::SESSION_KEY]);
        if ($error !== '') {
            return array('result' => $error === 'access_denied' ? self::FINISH_CANCELLED : self::FINISH_NOT_FINISHED);
        }
        if (!preg_match(self::B64URL_43, $code)) {
            return array('result' => self::FINISH_NO_CODE);
        }

        $answer = $this->client('')->connectCall('POST', self::PATH_EXCHANGE, array(
            'code' => $code,
            'codeVerifier' => $verifier,
            'siteUrl' => (string) $siteUrl,
        ));
        if ($answer['status'] < 200 || $answer['status'] >= 300) {
            return $this->failure($answer, 'exchange');
        }
        $apiKey = isset($answer['data']['apiKey']) && is_string($answer['data']['apiKey']) ? $answer['data']['apiKey'] : '';
        if (!self::isUsableKey($apiKey)) {
            return array('result' => self::FINISH_NO_KEY);
        }
        $workspace = isset($answer['data']['tenantName']) && is_string($answer['data']['tenantName'])
            ? self::clip(strip_tags($answer['data']['tenantName']), 120)
            : '';

        $ping = $this->client($apiKey)->connectCall('GET', self::PATH_PING, null);
        $tested = $ping['status'] >= 200 && $ping['status'] < 300
            && isset($ping['data']['ok']) && $ping['data']['ok'] === true;

        return array(
            'result' => $tested ? self::FINISH_CONNECTED : self::FINISH_CONNECTED_UNTESTED,
            'apiKey' => $apiKey,
            'workspace' => $workspace,
            'detail' => $tested ? '' : self::clip(strip_tags((string) $ping['message']), 300),
        );
    }

    // ── Disconnect ──────────────────────────────────────────────────────────

    /**
     * Revoke the saved key in TackQuote when Connect issued it. The page removes it from
     * the store whatever this answers.
     *
     * @return string 'revoked' | 'pasted' | 'unconfirmed'
     */
    public function revokeIfConnected($apiKey)
    {
        $client = $this->client((string) $apiKey);
        $ping = $client->connectCall('GET', self::PATH_PING, null);
        $ok = $ping['status'] >= 200 && $ping['status'] < 300;
        $via = $ok && isset($ping['data']['connectedVia']) ? $ping['data']['connectedVia'] : null;
        if ($via === 'api_key') {
            return 'pasted';
        }
        $capabilities = $ok && isset($ping['data']['capabilities']) && is_array($ping['data']['capabilities'])
            ? $ping['data']['capabilities'] : array();
        if ($via !== 'connect' || !in_array(self::CAPABILITY_REVOKE, $capabilities, true)) {
            return 'unconfirmed';
        }
        $revoke = $client->connectCall('POST', self::PATH_REVOKE, array());

        return $revoke['status'] >= 200 && $revoke['status'] < 300 ? 'revoked' : 'unconfirmed';
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private static function isLive($pending, $now)
    {
        if (!is_array($pending) || !isset($pending['v']) || $pending['v'] !== 1) {
            return false;
        }
        $iat = isset($pending['iat']) ? (int) $pending['iat'] : 0;

        return $now - $iat <= self::TTL && $iat <= $now + 60;
    }

    private static function verifierOf($pending, $state, $now)
    {
        if (!self::isLive($pending, $now)) {
            return null;
        }
        if ($state === '' || !hash_equals(isset($pending['state']) ? (string) $pending['state'] : '', hash('sha256', $state))) {
            return null;
        }
        $verifier = isset($pending['verifier']) ? (string) $pending['verifier'] : '';

        return preg_match(self::B64URL_43, $verifier) ? $verifier : null;
    }

    /** A key shape worth storing; the connection test then proves it works. */
    public static function isUsableKey($key)
    {
        $key = (string) $key;

        return strlen($key) >= 20 && strlen($key) <= 200 && preg_match('/^[A-Za-z0-9._\-]+$/D', $key) === 1;
    }

    private function failure(array $answer, $step)
    {
        $status = isset($answer['status']) ? (int) $answer['status'] : 0;
        $detail = $status !== 0 ? self::clip(strip_tags(isset($answer['message']) ? (string) $answer['message'] : ''), 300) : '';
        if ($status === 0) {
            return array('result' => self::FAIL_UNREACHABLE, 'detail' => '');
        }
        if ($status === 404) {
            return array('result' => self::FAIL_UNSUPPORTED, 'detail' => '');
        }
        if ($status === 429 || $status >= 500) {
            return array('result' => self::FAIL_BUSY, 'detail' => $detail);
        }
        if ($status === 403) {
            return array('result' => self::FAIL_PLAN, 'detail' => $detail);
        }

        return array('result' => $step === 'start' ? self::FAIL_REFUSED_START : self::FAIL_REFUSED_CODE, 'detail' => $detail);
    }

    private function client($apiKey)
    {
        return call_user_func($this->clientFactory, (string) $apiKey);
    }

    public static function b64url($bytes)
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** RFC 7636 S256: BASE64URL(SHA256(ASCII(verifier))). */
    public static function challenge($verifier)
    {
        return self::b64url(hash('sha256', (string) $verifier, true));
    }

    private static function clip($text, $max)
    {
        $text = trim((string) $text);

        return function_exists('mb_substr') ? mb_substr($text, 0, $max) : substr($text, 0, $max);
    }
}
