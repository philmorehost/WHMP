<?php

declare(strict_types=1);

namespace CodeVault\Notifications\WhatsApp;

use CodeVault\Auth\AuthGuard;
use CodeVault\Request;
use CodeVault\Response;
use CodeVault\Staff\PermissionRegistry;
use CodeVault\View;

/**
 * Admin management for the Twilio WhatsApp notification module: the master
 * ON/OFF toggle, Twilio credentials, recipients (clients' saved numbers +
 * admin alert numbers), per-event toggles, and a send-test button that
 * proves the credentials end to end.
 */
final class WhatsAppAdminController
{
    public function __construct(
        private readonly AuthGuard $guard,
        private readonly View $view,
        private readonly TwilioWhatsAppSettings $settings,
        private readonly WhatsAppNotifier $notifier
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
        ]);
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

    private function render(array $extra): Response
    {
        $content = $this->view->render('notifications.whatsapp-index', [
            'enabled' => $this->settings->enabled(),
            'isConfigured' => $this->settings->isConfigured(),
            'accountSid' => $this->settings->accountSid(),
            'hasToken' => $this->settings->authToken() !== '',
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
