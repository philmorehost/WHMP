<?php

declare(strict_types=1);

namespace CodeVault\Notifications\WhatsApp;

use CodeVault\Config;
use CodeVault\Request;
use CodeVault\Response;
use CodeVault\Provisioning\HttpClient;
use CodeVault\Session\SessionManager;
use Throwable;

/**
 * The one-click "Connect with Facebook" onboarding for Meta's WhatsApp
 * Cloud API (Facebook Login for Business — the OAuth flow Meta designed
 * for exactly this: a business granting WhatsApp messaging access to an
 * app). It removes the two hardest manual steps from the admin page:
 * minting a usable access token and finding the phone number ID.
 *
 * The admin's own Meta app provides the three paste-once values (App ID,
 * App Secret, Login-for-Business config ID). Everything after the click
 * is automated here:
 *
 *   1. begin()            → 302 to facebook.com's grant dialog (state-protected)
 *   2. handleCallback()   → code → short-lived token → long-lived token (~60 days)
 *   3. discovery          → /me/businesses → owned WABAs → phone numbers
 *   4. saveMetaConnection → token + expiry (+ phone ID + driver switch when
 *                            exactly one WhatsApp number exists)
 *
 * Every failure carries Meta's own words (plus a fix hint) — nothing is
 * silently swallowed or papered over.
 */
final class WhatsAppMetaConnect
{
    /** Session key holding the CSRF state value sent into the OAuth dialog. */
    public const SESSION_STATE = 'whatsapp_oauth_state';

    private const DIALOG_URL = 'https://www.facebook.com/{v}/dialog/oauth';
    private const TOKEN_URL = 'https://graph.facebook.com/{v}/oauth/access_token';

    public function __construct(
        private readonly HttpClient $http,
        private readonly TwilioWhatsAppSettings $settings,
        private readonly SessionManager $session,
        private readonly Config $config
    ) {
    }

    /**
     * The callback URL this install presents to Meta. The configured
     * APP_URL wins when set (it is the canonical address the admin
     * whitelisted); otherwise the current request's scheme + host.
     */
    public function redirectUri(Request $request): string
    {
        $appUrl = rtrim(trim((string) $this->config->env('APP_URL', '')), '/');

        $base = $appUrl !== '' && $appUrl !== 'http://localhost' ? $appUrl : $request->baseUrl();

        return $base . '/admin/whatsapp/callback';
    }

    /**
     * Starts the flow: stores a fresh state value in the admin's session
     * and answers with the redirect into Meta's grant dialog.
     */
    public function begin(Request $request): Response
    {
        $state = bin2hex(random_bytes(16));
        $this->session->set(self::SESSION_STATE, $state);

        return Response::redirect($this->dialogUrl($this->redirectUri($request), $state));
    }

    /**
     * The grant dialog URL — every query value the dialog requires:
     * client_id, redirect_uri, state, config_id and response_type=code.
     * (Permissions ride on the Login-for-Business configuration, not the
     * URL — that is what makes it "Login for Business".)
     */
    public function dialogUrl(string $redirectUri, string $state): string
    {
        return str_replace('{v}', MetaCloudWhatsAppSender::GRAPH_VERSION, self::DIALOG_URL) . '?' . http_build_query([
            'client_id' => $this->settings->metaAppId(),
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'config_id' => $this->settings->metaConfigId(),
            'response_type' => 'code',
        ]);
    }

    /**
     * Completes the flow from the query array Facebook redirected back
     * with. Returns a small result map the controller turns into a
     * flash: status ∈ connected|numbers|none|error, plus a human message
     * and — on the 'numbers' status — the discovered numbers themselves
     * so the controller can offer one-click pick buttons.
     *
     * @param array<string, mixed> $query
     * @return array{status: string, message: string, phoneId?: string, numbers?: list<array{id: string, display_phone_number: string, verified_name: string, code_verification_status: string}>, listed?: string}
     */
    public function handleCallback(array $query, string $redirectUri): array
    {
        // Meta itself reported a problem (denied the grant, wrong
        // configuration…) — pass its words through untouched.
        $fbError = trim((string) ($query['error_description'] ?? $query['error'] ?? ''));
        if ($fbError !== '') {
            $hint = str_contains($fbError, 'redirect')
                ? ' Add this exact callback URL as a Valid OAuth Redirect URI on your Facebook Login for Business configuration: ' . $redirectUri
                : '';
            return ['status' => 'error', 'message' => 'Facebook refused the connection: ' . $fbError . '.' . $hint];
        }

        // CSRF state: must match the value begin() stored in the session.
        $expectedState = (string) $this->session->get(self::SESSION_STATE, '');
        $this->session->remove(self::SESSION_STATE);
        $state = (string) ($query['state'] ?? '');

        if ($expectedState === '' || $state !== $expectedState) {
            return ['status' => 'error', 'message' => 'The security check failed (the state Facebook returned does not match the one this page issued) — start again from the Connect button.'];
        }

        $code = trim((string) ($query['code'] ?? ''));
        if ($code === '') {
            return ['status' => 'error', 'message' => 'Facebook did not return an authorization code — nothing to exchange. Start again from the Connect button.'];
        }

        // 1. code → short-lived user token.
        $short = $this->tokenRequest([
            'client_id' => $this->settings->metaAppId(),
            'redirect_uri' => $redirectUri,
            'client_secret' => $this->settings->metaAppSecret(),
            'code' => $code,
        ]);
        if (!$short['ok']) {
            return ['status' => 'error', 'message' => $short['error']];
        }

        // 2. short-lived → ~60-day long-lived token.
        $long = $this->tokenRequest([
            'grant_type' => 'fb_exchange_token',
            'client_id' => $this->settings->metaAppId(),
            'client_secret' => $this->settings->metaAppSecret(),
            'fb_exchange_token' => $short['token'],
        ]);
        if (!$long['ok']) {
            return ['status' => 'error', 'message' => $long['error']];
        }
        $expiresAt = time() + $long['expiresIn'];

        // 3. Discover the business's WhatsApp numbers.
        $discovery = $this->discover($long['token']);
        if (isset($discovery['error'])) {
            return ['status' => 'error', 'message' => (string) $discovery['error']];
        }

        // The token + expiry are saved whatever the discovery found.
        $this->settings->saveMetaConnection($long['token'], $expiresAt, null);

        /** @var array<int, array{id: string, display_phone_number: string, verified_name: string, code_verification_status: string}> $numbers */
        $numbers = $discovery['numbers'];

        if ($numbers === []) {
            return ['status' => 'none', 'message' => 'Connected to Facebook, but no WhatsApp phone number was found. Add one in the Meta app dashboard (WhatsApp → API Setup → "Add phone number"), then click Connect again — the token is already saved.'];
        }

        // Exactly one number → finish completely automatically.
        if (count($numbers) === 1) {
            $this->settings->saveMetaConnection($long['token'], $expiresAt, $numbers[0]['id']);

            return ['status' => 'connected', 'message' => 'Connected! WhatsApp will send from ' . ($numbers[0]['display_phone_number'] ?: $numbers[0]['id']) . ' — flip "Enable WhatsApp notifications" and Save to go live.', 'phoneId' => $numbers[0]['id']];
        }

        // Several numbers → list them as one-click buttons; the admin
        // picks one right from the flash card.
        $listed = [];
        foreach ($numbers as $n) {
            $listed[] = ($n['display_phone_number'] ?: $n['id']) . ' (ID ' . $n['id'] . ')';
        }

        return ['status' => 'numbers', 'message' => 'Connected to Facebook — ' . count($numbers) . ' WhatsApp numbers were found. Pick the sender below:', 'numbers' => $numbers, 'listed' => implode('; ', $listed)];
    }

    /**
     * Saves a specific phone number ID chosen by the admin after a
     * multi-number connect. The ID is verified against a fresh discovery
     * round-trip (never trusted from the browser).
     *
     * @return array{status: string, message: string}
     */
    public function chooseNumber(string $phoneId, string $redirectUri): array
    {
        $token = $this->settings->metaAccessToken();
        if ($token === '') {
            return ['status' => 'error', 'message' => 'No Meta connection is stored — click Connect with Facebook first.'];
        }

        $discovery = $this->discover($token);
        if (isset($discovery['error'])) {
            return ['status' => 'error', 'message' => (string) $discovery['error']];
        }

        foreach ($discovery['numbers'] as $n) {
            if ($n['id'] === $phoneId) {
                $this->settings->saveMetaConnection($token, $this->settings->metaTokenExpiresAt(), $phoneId);

                return ['status' => 'connected', 'message' => 'Done — WhatsApp will send from ' . ($n['display_phone_number'] ?: $phoneId) . '.'];
            }
        }

        return ['status' => 'error', 'message' => 'That phone number ID was not found on the connected Facebook account — pick one the connection listed.'];
    }

    /** Clears the stored connection (token, expiry, phone ID). */
    public function disconnect(): void
    {
        $this->settings->clearMetaConnection();
    }

    /**
     * Exchanges the current long-lived token for a FRESH long-lived one
     * (Meta allows this any time while the old one is still valid), so a
     * connected install never wakes up to a dead token. The phone number
     * selection is untouched. Only sensible from the cron refresher — an
     * explicit reconnect is the admin's own click.
     *
     * @return array{status: string, message: string}
     */
    public function refreshToken(): array
    {
        $token = $this->settings->metaAccessToken();
        $secret = $this->settings->metaAppSecret();

        if ($token === '' || $secret === '') {
            return ['status' => 'skipped', 'message' => 'Nothing to refresh — no stored token or no app secret available.'];
        }

        $fresh = $this->tokenRequest([
            'grant_type' => 'fb_exchange_token',
            'client_id' => $this->settings->metaAppId(),
            'client_secret' => $secret,
            'fb_exchange_token' => $token,
        ]);

        if (!$fresh['ok']) {
            // Keep the old token — it may still work until its own expiry;
            // the admin's Reconnect button is the recovery path.
            return ['status' => 'error', 'message' => $fresh['error']];
        }

        $this->settings->saveMetaConnection($fresh['token'], time() + $fresh['expiresIn'], null);

        return ['status' => 'refreshed', 'message' => 'Meta access token renewed — valid until ' . date('j M Y', time() + $fresh['expiresIn']) . '.'];
    }

    /**
     * Walks businesses → owned WhatsApp Business Accounts → phone
     * numbers. Any Meta error along the way comes back as 'error' with
     * Meta's message plus a permission hint when the config is missing
     * one of the required scopes.
     *
     * @return array{numbers: list<array{id: string, display_phone_number: string, verified_name: string, code_verification_status: string>}}|array{error: string}
     */
    private function discover(string $token): array
    {
        $businesses = $this->graphGet('me/businesses?fields=id,name', $token);
        if (isset($businesses['error'])) {
            return ['error' => $this->withPermissionHint((string) $businesses['error'])];
        }

        $numbers = [];
        foreach ($businesses['data'] ?? [] as $business) {
            $wabas = $this->graphGet(rawurlencode((string) ($business['id'] ?? '')) . '/owned_whatsapp_business_accounts?fields=id,name', $token);
            if (isset($wabas['error'])) {
                return ['error' => $this->withPermissionHint((string) $wabas['error'])];
            }

            foreach ($wabas['data'] ?? [] as $waba) {
                $phones = $this->graphGet(rawurlencode((string) ($waba['id'] ?? '')) . '/phone_numbers?fields=id,display_phone_number,verified_name,code_verification_status', $token);
                if (isset($phones['error'])) {
                    return ['error' => $this->withPermissionHint((string) $phones['error'])];
                }

                foreach ($phones['data'] ?? [] as $phone) {
                    $id = trim((string) ($phone['id'] ?? ''));
                    if ($id !== '') {
                        $numbers[] = [
                            'id' => $id,
                            'display_phone_number' => trim((string) ($phone['display_phone_number'] ?? '')),
                            'verified_name' => trim((string) ($phone['verified_name'] ?? '')),
                            'code_verification_status' => trim((string) ($phone['code_verification_status'] ?? '')),
                        ];
                    }
                }
            }
        }

        return ['numbers' => $numbers];
    }

    /**
     * One authenticated GET against the Graph API, returning the decoded
     * JSON — or ['error' => …] carrying Meta's message verbatim.
     *
     * @return array<string, mixed>
     */
    private function graphGet(string $pathAndQuery, string $token): array
    {
        $url = 'https://graph.facebook.com/' . MetaCloudWhatsAppSender::GRAPH_VERSION . '/' . $pathAndQuery;

        try {
            $result = $this->http->request('GET', $url, ['Authorization' => 'Bearer ' . $token]);
        } catch (Throwable $e) {
            return ['error' => 'Connection to graph.facebook.com failed: ' . mb_substr($e->getMessage(), 0, 200)];
        }

        $decoded = json_decode((string) ($result['body'] ?? ''), true);
        $status = (int) ($result['status'] ?? 0);

        if ($status >= 200 && $status < 300 && is_array($decoded)) {
            return $decoded;
        }

        return ['error' => $this->metaErrorText($decoded, $status, (string) ($result['error'] ?? ''))];
    }

    /**
     * Calls the OAuth token endpoint (which answers without auth headers
     * — the app secret rides in the query). Returns
     * ['ok' => true, 'token' => …, 'expiresIn' => seconds] on success or
     * ['ok' => false, 'error' => …] with Meta's message verbatim.
     *
     * @param array<string, string> $params
     * @return array{ok: bool, token: string, expiresIn: int, error: string}
     */
    private function tokenRequest(array $params): array
    {
        $url = str_replace('{v}', MetaCloudWhatsAppSender::GRAPH_VERSION, self::TOKEN_URL) . '?' . http_build_query($params);

        try {
            $result = $this->http->request('GET', $url);
        } catch (Throwable $e) {
            return ['ok' => false, 'token' => '', 'expiresIn' => 0, 'error' => 'Connection to graph.facebook.com failed: ' . mb_substr($e->getMessage(), 0, 200)];
        }

        $decoded = json_decode((string) ($result['body'] ?? ''), true);
        $status = (int) ($result['status'] ?? 0);
        $token = is_array($decoded) ? trim((string) ($decoded['access_token'] ?? '')) : '';

        if ($status >= 200 && $status < 300 && $token !== '') {
            return ['ok' => true, 'token' => $token, 'expiresIn' => (int) ($decoded['expires_in'] ?? 0), 'error' => ''];
        }

        return ['ok' => false, 'token' => '', 'expiresIn' => 0, 'error' => $this->metaErrorText($decoded, $status, (string) ($result['error'] ?? ''))];
    }

    private function metaErrorText(?array $decoded, int $status, string $transportError): string
    {
        $message = is_array($decoded) && is_array($decoded['error'] ?? null)
            ? (string) ($decoded['error']['message'] ?? '')
            : '';
        $code = is_array($decoded) && is_array($decoded['error'] ?? null)
            ? (string) ($decoded['error']['code'] ?? '')
            : '';

        $text = 'Meta error' . ($code !== '' ? ' ' . $code : '') . ' (HTTP ' . $status . ')'
            . ($message !== '' ? ': ' . $message : ($transportError !== '' ? ': ' . $transportError : ': the response did not explain the failure'));

        return mb_substr($text, 0, 400);
    }

    private function withPermissionHint(string $error): string
    {
        $needsPermission = str_contains(strtolower($error), 'permission')
            || str_contains(strtolower($error), 'business_management')
            || str_contains(strtolower($error), 'whatsapp_business');

        return $error . ($needsPermission
            ? ' — your Facebook Login for Business configuration must include the permissions whatsapp_business_messaging, whatsapp_business_management and business_management.'
            : '');
    }
}
