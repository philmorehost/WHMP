<?php

/** @var bool $enabled */
/** @var bool $isConfigured */
/** @var string $accountSid */
/** @var bool $hasToken */
/** @var string $fromNumber */
/** @var string $adminNumbers */
/** @var string $defaultCountryCode */
/** @var bool $notifyClients */
/** @var bool $notifyAdmins */
/** @var array<string, array{label: string, enabled: bool}> $eventStates */
/** @var bool $flashSaved */
/** @var string|null $flashTest */
/** @var string $flashMessage */
?>
<div class="cv-card" style="margin-bottom:var(--cv-space-4);">
    <h1 class="cv-card__title">💬 WhatsApp Alerts (Twilio)</h1>
    <p><a href="/admin">&larr; Back to dashboard</a></p>
    <p style="color:var(--cv-text-secondary);">
        Sends real-time WhatsApp messages to <strong>clients</strong> (the mobile number saved on their account)
        and <strong>your admin numbers</strong> for invoices, payments, service status changes, domain renewals,
        registration verification and support tickets — powered by your own Twilio account.
    </p>
    <p>
        <?php if ($enabled): ?>
            <span class="cv-badge cv-badge--success"><span class="admin-gw-dot admin-gw-dot--on"></span>ON — WhatsApp alerts are active</span>
        <?php else: ?>
            <span class="cv-badge cv-badge--neutral"><span class="admin-gw-dot admin-gw-dot--off"></span>OFF — no WhatsApp messages are being sent</span>
        <?php endif; ?>
        <?php if ($enabled && !$isConfigured): ?>
            <span class="cv-badge cv-badge--warning">Credentials incomplete — save your Twilio details below</span>
        <?php endif; ?>
    </p>
</div>

<?php if ($flashSaved): ?>
    <div class="cv-alert cv-alert--success" style="margin-bottom:var(--cv-space-4);">✓ WhatsApp settings saved.</div>
<?php endif; ?>
<?php if ($flashTest !== null && $flashTest !== ''): ?>
    <div class="cv-alert <?= $flashTest === 'sent' ? 'cv-alert--success' : 'cv-alert--error' ?>" style="margin-bottom:var(--cv-space-4);">
        <?= $flashTest === 'sent' ? '✓ ' : '✕ ' ?><?= e($flashMessage) ?>
    </div>
<?php endif; ?>

<div class="cv-card" style="margin-bottom:var(--cv-space-4);">
    <h2 class="cv-card__title">What gets sent</h2>
    <table class="cv-table">
        <thead><tr><th>Event</th><th>Clients get</th><th>Admins get</th></tr></thead>
        <tbody>
            <tr><td>Invoice created</td><td>Invoice number, amount, due date</td><td>Invoice + client email</td></tr>
            <tr><td>Payment received</td><td>Confirmation</td><td>Paid invoice + amount</td></tr>
            <tr><td>Service status change</td><td>Service name + new status</td><td>Service + new status</td></tr>
            <tr><td>Domain renewed</td><td>Domain + new expiry</td><td>Domain</td></tr>
            <tr><td>Support ticket opened</td><td>Confirmation (ticket #)</td><td>Ticket + client email</td></tr>
            <tr><td>Support ticket reply</td><td>Staff reply excerpt</td><td>Client reply excerpt</td></tr>
            <tr><td>Registration verified</td><td>Welcome message</td><td>New client email</td></tr>
        </tbody>
    </table>
    <p style="color:var(--cv-text-secondary);margin-top:var(--cv-space-3);">
        Every event can be switched off individually below. Sends are <strong>best-effort</strong>: a Twilio
        outage never blocks the invoice, payment or ticket action that triggered it — failures (and every send)
        are recorded in <code>storage/logs/whatsapp.log</code> for checking.
    </p>
    <p style="color:var(--cv-text-secondary);">
        <strong>Twilio notes:</strong> a WhatsApp sender must be provisioned in your Twilio account (a
        Meta-verified WhatsApp number, or the Twilio Sandbox while testing — join the sandbox from your phone
        first). Meta's rules let a business send <em>free-form</em> messages only within 24 hours of the
        contact's last inbound message; outside that window Twilio requires approved template messages.
        Start with the Sandbox for testing, then move to a registered WhatsApp sender for production.
    </p>
</div>

<div class="cv-card" style="margin-bottom:var(--cv-space-4);">
    <h2 class="cv-card__title">Settings</h2>
    <form method="post" action="/admin/whatsapp">
        <?= csrf_field() ?>
        <div class="cv-field">
            <label class="cv-label" style="display:flex;align-items:center;gap:var(--cv-space-2);font-weight:700;cursor:pointer;">
                <input type="checkbox" name="enabled" value="1" <?= $enabled ? 'checked' : '' ?> style="width:auto;">
                Enable WhatsApp notifications (master switch)
            </label>
        </div>
        <div class="cv-field">
            <label class="cv-label">Twilio Account SID</label>
            <input class="cv-input" type="text" name="account_sid" value="<?= e($accountSid) ?>" placeholder="ACxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx">
        </div>
        <div class="cv-field">
            <label class="cv-label">Twilio Auth Token</label>
            <input class="cv-input" type="password" name="auth_token" value="" placeholder="<?= $hasToken ? '••••••••  (leave blank to keep the saved one)' : 'your Twilio Auth Token' ?>">
        </div>
        <div class="cv-field">
            <label class="cv-label">WhatsApp sender number (your Twilio WhatsApp number)</label>
            <input class="cv-input" type="text" name="from_number" value="<?= e($fromNumber) ?>" placeholder="+15551234567">
        </div>
        <div class="cv-field">
            <label class="cv-label">Admin alert numbers (comma-separated)</label>
            <input class="cv-input" type="text" name="admin_numbers" value="<?= e($adminNumbers) ?>" placeholder="+2348012345678, +2348087654321">
            <p class="cv-field-error" style="color:var(--cv-text-secondary);">Every number here gets a copy of the admin alerts (payments, new tickets, new clients…).</p>
        </div>
        <div class="cv-field">
            <label class="cv-label">Default country code (for client numbers saved without one)</label>
            <input class="cv-input" type="text" name="default_country_code" value="<?= e($defaultCountryCode) ?>" placeholder="234">
            <p class="cv-field-error" style="color:var(--cv-text-secondary);">Client numbers saved as local numbers ("08012345678") are dialled as "+<?= e($defaultCountryCode !== '' ? $defaultCountryCode : '234') ?>8012345678" using this code. Numbers already carrying a country code are never touched.</p>
        </div>
        <div class="cv-field">
            <label class="cv-label" style="display:flex;align-items:center;gap:var(--cv-space-2);font-weight:600;cursor:pointer;">
                <input type="checkbox" name="notify_clients" value="1" <?= $notifyClients ? 'checked' : '' ?> style="width:auto;">
                Notify clients (their saved mobile number)
            </label>
            <label class="cv-label" style="display:flex;align-items:center;gap:var(--cv-space-2);font-weight:600;cursor:pointer;margin-top:6px;">
                <input type="checkbox" name="notify_admins" value="1" <?= $notifyAdmins ? 'checked' : '' ?> style="width:auto;">
                Notify admins (the numbers above)
            </label>
        </div>
        <div class="cv-field">
            <label class="cv-label">Events to announce</label>
            <?php foreach ($eventStates as $hookPoint => $state): ?>
                <label style="display:flex;align-items:center;gap:var(--cv-space-2);font-weight:500;cursor:pointer;margin-top:4px;">
                    <input type="checkbox" name="event_<?= e($hookPoint) ?>" value="1" <?= $state['enabled'] ? 'checked' : '' ?> style="width:auto;">
                    <?= e($state['label']) ?>
                </label>
            <?php endforeach; ?>
        </div>
        <button class="cv-btn" type="submit">💾 Save WhatsApp Settings</button>
    </form>
</div>

<div class="cv-card" style="margin-bottom:var(--cv-space-4);">
    <h2 class="cv-card__title">Send a test message</h2>
    <p style="color:var(--cv-text-secondary);">
        Proves the credentials end to end: the message goes out through Twilio exactly as the real alerts do.
        Leave the field blank to send it to the first admin number above.
    </p>
    <form method="post" action="/admin/whatsapp/test">
        <?= csrf_field() ?>
        <div class="cv-field">
            <input class="cv-input" type="text" name="test_number" value="" placeholder="+2348012345678 (optional — defaults to first admin number)" style="max-width:32rem;">
        </div>
        <button class="cv-btn cv-btn--secondary" type="submit">📤 Send test WhatsApp</button>
    </form>
</div>
