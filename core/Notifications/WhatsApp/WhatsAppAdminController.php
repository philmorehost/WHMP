<?php

declare(strict_types=1);

namespace CodeVault\Notifications\WhatsApp;

use CodeVault\Ai\AiSettings;
use CodeVault\Auth\AuthGuard;
use CodeVault\Notifications\WhatsApp\WhatsAppBroadcast;
use CodeVault\Request;
use CodeVault\Response;
use CodeVault\Session\SessionManager;
use CodeVault\Staff\PermissionRegistry;
use CodeVault\View;

/**
 * Admin management for the WhatsApp notification module: the master
 * ON/OFF toggle, provider credentials (Meta Cloud API via the one-click
 * "Connect with Facebook" flow or pasted Twilio credentials), recipients
 * (clients' saved numbers + admin alert numbers), per-event toggles, and
 * a send-test button that proves the credentials end to end.
 */
final class WhatsAppAdminController
{
    /** Session flash key carrying the numbers a multi-number connect found. */
    public const FLASH_NUMBERS = 'wa_meta_numbers';

    public function __construct(
        private readonly AuthGuard $guard,
        private readonly View $view,
        private readonly TwilioWhatsAppSettings $settings,
        private readonly WhatsAppNotifier $notifier,
        private readonly WhatsAppBroadcast $broadcast,
        private readonly AiSettings $aiSettings,
        private readonly WhatsAppMetaConnect $metaConnect,
        private readonly SessionManager $session
    ) {
    }

    public function index(Request $request): Response
    {
        if ($denied = $this->requirePermission()) {
            return $denied;
        }

        return $this->render([
            'flashSaved' => $request->query('wa_saved') === '1',
            'flashTest' => $request->query('wa_test'),
            'flashMessage' => (string) ($request->query('wa_msg') ?? ''),
            'flashBroadcast' => $request->query('wa_bcast') === '1',
            'flashConnect' => (string) ($request->query('wa_connect') ?? ''),
            'metaNumberChoices' => is_array($numbers = $this->session->pullFlash(self::FLASH_NUMBERS)) ? $numbers : [],
            'broadcastAudience' => (string) ($request->query('wa_aud') ?? ''),
            'broadcastSent' => (int) ($request->query('wa_sent') ?? 0),
            'broadcastSkipped' => (int) ($request->query('wa_skip') ?? 0),
            'broadcastFailed' => (int) ($request->query('wa_fail') ?? 0),
            'audienceCounts' => $this->broadcast->audienceCounts(),
            'aiReady' => $this->aiSettings->hasKey() && $this->aiSettings->isFeatureEnabled('whatsapp_copilot'),
            'metaAppId' => $this->settings->metaAppId(),
            'hasMetaAppSecret' => $this->settings->metaAppSecret() !== '',
            'metaConfigId' => $this->settings->metaConfigId(),
            'metaConnectReady' => $this->settings->metaConnectReady(),
            'metaAppPreset' => $this->settings->metaAppPreset(),
            'metaTokenExpires' => $this->settings->metaTokenExpiresAt(),
            'metaRedirectUri' => $this->metaConnect->redirectUri($request),
        ]);
    }

    /**
     * Opens Meta's grant dialog (Facebook Login for Business). The admin
     * clicks one button; Meta asks for consent; the callback below does
     * everything else automatically.
     */
    public function connect(Request $request): Response
    {
        if ($denied = $this->requirePermission()) {
            return $denied;
        }

        if (!$this->settings->metaConnectReady()) {
            return Response::redirect('/admin/whatsapp?wa_connect=error&wa_msg=' . urlencode('Save the Meta App ID, App Secret and Config ID in the Connect card first — then the Connect button can open Facebook.'));
        }

        return $this->metaConnect->begin($request);
    }

    /**
     * Facebook redirects back here after the grant dialog. Exchanges the
     * code for a long-lived token, discovers the WhatsApp phone numbers
     * on the account, and saves everything the module needs.
     */
    public function callback(Request $request): Response
    {
        if ($denied = $this->requirePermission()) {
            return $denied;
        }

        $result = $this->metaConnect->handleCallback($request->query(), $this->metaConnect->redirectUri($request));

        // A multi-number account: the numbers become one-click pick
        // buttons on the page (never a "paste the ID" chore).
        if (($result['status'] ?? '') === 'numbers' && isset($result['numbers']) && is_array($result['numbers'])) {
            $this->session->flash(self::FLASH_NUMBERS, $result['numbers']);
        }

        return Response::redirect('/admin/whatsapp?wa_connect=' . $result['status'] . '&wa_msg=' . urlencode((string) $result['message']));
    }

    /**
     * One click on a discovered WhatsApp number (offered as a button
     * after a multi-number connect). The ID is re-verified against Meta
     * before anything is saved.
     */
    public function chooseNumber(Request $request): Response
    {
        if ($denied = $this->requirePermission()) {
            return $denied;
        }

        $result = $this->metaConnect->chooseNumber(trim((string) $request->input('phone_id', '')), $this->metaConnect->redirectUri($request));
        $this->session->remove(self::FLASH_NUMBERS);

        return Response::redirect('/admin/whatsapp?wa_connect=' . $result['status'] . '&wa_msg=' . urlencode((string) $result['message']));
    }

    /** Forgets the Meta connection (token, expiry, phone number ID). */
    public function disconnect(Request $request): Response
    {
        if ($denied = $this->requirePermission()) {
            return $denied;
        }

        $this->metaConnect->disconnect();
        $this->session->remove(self::FLASH_NUMBERS);

        return Response::redirect('/admin/whatsapp?wa_connect=removed&wa_msg=' . urlencode('Meta connection removed — the saved token and phone number were cleared. Connect again any time.'));
    }

    public function save(Request $request): Response
    {
        if ($denied = $this->requirePermission()) {
            return $denied;
        }

        $this->settings->saveFromInputs((array) $request->input());

        return Response::redirect('/admin/whatsapp?wa_saved=1');
    }

    public function test(Request $request): Response
    {
        if ($denied = $this->requirePermission()) {
            return $denied;
        }

        $number = trim((string) $request->input('test_number', ''));
        $result = $this->notifier->sendTest($number);

        if ($result['ok'] === true) {
            return Response::redirect('/admin/whatsapp?wa_test=sent&wa_msg=' . urlencode('Test WhatsApp message sent to ' . $result['to'] . ' — check the phone.'));
        }

        return Response::redirect('/admin/whatsapp?wa_test=failed&wa_msg=' . urlencode((string) ($result['error'] ?? 'Send failed.')));
    }

    /**
     * Admin-initiated mass sends: invoice reminders, pending-order
     * reminders, or a broadcast to every client with a WhatsApp number.
     */
    public function broadcast(Request $request): Response
    {
        if ($denied = $this->requirePermission()) {
            return $denied;
        }

        $audience = (string) $request->input('audience', '');

        if (!WhatsAppBroadcast::validAudience($audience)) {
            return Response::redirect('/admin/whatsapp?wa_test=failed&wa_msg=' . urlencode('Pick an audience (invoices, orders or all clients) first.'));
        }

        if ($audience !== 'all') {
            $summary = $audience === 'invoices' ? $this->broadcast->sendInvoiceReminders() : $this->broadcast->sendOrderReminders();
        } else {
            $message = trim((string) $request->input('message', ''));

            if ($message === '') {
                return Response::redirect('/admin/whatsapp?wa_test=failed&wa_msg=' . urlencode('Write the broadcast message first (or draft it with AI).'));
            }

            $summary = $this->broadcast->sendBroadcast($message);
        }

        return Response::redirect('/admin/whatsapp?wa_bcast=1&wa_aud=' . $audience
            . '&wa_sent=' . $summary['sent']
            . '&wa_skip=' . $summary['skipped']
            . '&wa_fail=' . $summary['failed']
            . '&wa_msg=' . urlencode($summary['total'] > $summary['sent'] + $summary['skipped'] + $summary['failed']
                ? 'Batch cap reached — ' . $summary['total'] . ' recipients matched, the rest are one click away (send again).'
                : 'Recipients: ' . $summary['total'] . '.'));
    }

    /**
     * The AI composer (draft / refine) — called from the compose card's
     * "Draft with AI" button, answered as JSON so the page can drop the
     * text straight into the message box.
     */
    public function aiDraft(Request $request): Response
    {
        if (!$this->guard->check()) {
            return Response::json(['success' => false, 'error' => 'Please log in.'], 401);
        }

        if (!$this->guard->can(PermissionRegistry::SETTINGS_MANAGE)) {
            return Response::json(['success' => false, 'error' => '403 — missing settings.manage permission'], 403);
        }

        $result = $this->broadcast->aiDraft(
            (string) $request->input('instruction', ''),
            (string) $request->input('message', '')
        );

        return Response::json($result, $result['success'] ? 200 : 400);
    }

    private function render(array $extra): Response
    {
        $content = $this->view->render('notifications.whatsapp-index', [
            'enabled' => $this->settings->enabled(),
            'isConfigured' => $this->settings->isConfigured(),
            'driver' => $this->settings->driver(),
            'accountSid' => $this->settings->accountSid(),
            'hasToken' => $this->settings->authToken() !== '',
            'twilioContentSid' => $this->settings->twilioContentSid(),
            'hasTelnyxApiKey' => $this->settings->telnyxApiKey() !== '',
            'vonageApiKey' => $this->settings->vonageApiKey(),
            'hasVonageApiSecret' => $this->settings->vonageApiSecret() !== '',
            'hasInfobipApiKey' => $this->settings->infobipApiKey() !== '',
            'infobipBaseUrl' => $this->settings->infobipBaseUrl(),
            'hasMetaToken' => $this->settings->metaAccessToken() !== '',
            'metaPhoneNumberId' => $this->settings->metaPhoneNumberId(),
            'fromNumber' => $this->settings->fromNumber(),
            'adminNumbers' => implode(', ', $this->settings->adminNumbers()),
            'defaultCountryCode' => $this->settings->defaultCountryCode(),
            'notifyClients' => $this->settings->notifyClients(),
            'notifyAdmins' => $this->settings->notifyAdmins(),
            'eventStates' => $this->eventStates(),
            ...$extra,
        ]);

        return Response::html($this->view->render('layouts.admin', [
            'title' => 'CodeVault Admin — WhatsApp Alerts',
            'content' => $content,
        ]));
    }

    /** @return array<string, bool> hook point → currently enabled */
    private function eventStates(): array
    {
        $states = [];

        foreach (TwilioWhatsAppSettings::EVENTS as $hookPoint => $label) {
            $states[$hookPoint] = ['label' => $label, 'enabled' => $this->settings->eventEnabled($hookPoint)];
        }

        return $states;
    }

    private function requirePermission(): ?Response
    {
        if (!$this->guard->check()) {
            return Response::redirect('/login');
        }

        if (!$this->guard->can(PermissionRegistry::SETTINGS_MANAGE)) {
            return Response::html('403 Forbidden — missing settings.manage permission', 403);
        }

        return null;
    }
}
