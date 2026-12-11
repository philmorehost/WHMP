<?php

use CodeVault\Notifications\WhatsApp\WhatsAppBroadcast;

/** @var bool $enabled */
/** @var bool $isConfigured */
/** @var string $driver */
/** @var string $accountSid */
/** @var bool $hasToken */
/** @var bool $hasMetaToken */
/** @var bool $hasTermiiKey */
/** @var string $metaPhoneNumberId */
/** @var string $fromNumber */
/** @var string $adminNumbers */
/** @var string $defaultCountryCode */
/** @var bool $notifyClients */
/** @var bool $notifyAdmins */
/** @var array<string, array{label: string, enabled: bool}> $eventStates */
/** @var bool $flashSaved */
/** @var string|null $flashTest */
/** @var string $flashMessage */
/** @var bool $flashBroadcast */
/** @var string $broadcastAudience */
/** @var int $broadcastSent */
/** @var int $broadcastSkipped */
/** @var int $broadcastFailed */
/** @var array{invoices: int, orders: int, all: int} $audienceCounts */
/** @var bool $aiReady */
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
<?php if ($flashBroadcast): ?>
    <?php $audienceLabels = ['invoices' => 'unpaid-invoice reminders', 'orders' => 'pending-order reminders', 'all' => 'broadcast']; ?>
    <div class="cv-alert cv-alert--success" style="margin-bottom:var(--cv-space-4);">
        ✓ <?= e($audienceLabels[$broadcastAudience] ?? 'Send') ?> finished — <strong><?= $broadcastSent ?> sent</strong>,
        <?= $broadcastSkipped ?> skipped (no usable WhatsApp number),
        <?= $broadcastFailed ?> failed. <?= e($flashMessage) ?>
        Every send is listed in <code>storage/logs/whatsapp.log</code>.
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
</div>

<div class="cv-card" style="margin-bottom:var(--cv-space-4);">
    <h2 class="cv-card__title">Set up in five steps (Twilio shown; Termii is quicker — see below)</h2>
    <ol style="color:var(--cv-text-secondary);line-height:1.9;">
        <li>
            <strong>Create a Twilio account</strong> at <strong>console.twilio.com</strong> (free trial credit included).
            On the dashboard home page, copy your <strong>Account SID</strong> (<code>AC…</code>) and
            <strong>Auth Token</strong> — both sit right under your account name.
        </li>
        <li>
            <strong>Join the WhatsApp Sandbox</strong> (works immediately, free): Twilio Console →
            <strong>Messaging → Try it out → Send a WhatsApp message</strong>. From your phone, send the code shown
            there (e.g. <code>join yellow-zebra</code>) to the sandbox number <strong>+1 415 523 8886</strong> as a
            WhatsApp message. Anyone who should receive test alerts must do this once — the sandbox can only talk
            to phones that joined.
        </li>
        <li>
            <strong>Save your credentials here</strong>: paste the Account SID and Auth Token below, set the
            <strong>sender number</strong> to the sandbox number (+14155238886), tick
            <strong>Enable WhatsApp notifications</strong>, add your phone under
            <strong>Admin alert numbers</strong>, then click <strong>Save WhatsApp Settings</strong>.
        </li>
        <li>
            <strong>Prove it works</strong>: click <strong>📤 Send test WhatsApp</strong> — you should get the test
            message on your phone within seconds. If not, the error shown tells you exactly what Twilio rejected
            (wrong token, number not joined to the sandbox, unverified sender…).
        </li>
        <li>
            <strong>Go live</strong> when the test lands: in Twilio, order a WhatsApp-capable sender under
            <strong>Messaging → Try it out → … or use a registered WhatsApp sender</strong> (Meta business
            verification takes a day or two). Swap the sandbox number for your real one in the sender field —
            clients need NOT join anything once you use a registered sender.
        </li>
    </ol>
    <div class="cv-alert cv-alert--success" style="margin-top:var(--cv-space-3);">
        <strong>Using Termii instead (recommended for Nigeria — no sandbox needed):</strong>
        ① Sign up at <strong>termii.com</strong> and fund your wallet in Naira (pay-as-you-go).
        ② Copy your <strong>API Key</strong> (Dashboard → Settings) into the API Key field.
        ③ On Termii's WhatsApp product, register your WhatsApp device — then enter that <strong>device name</strong>
        as the WhatsApp sender (e.g. <code>MyHostWA</code>).
        ④ Pick <strong>Termii</strong> as the provider above, save, and click <strong>Send test WhatsApp</strong>.
        The five Twilio steps below are only for Twilio/Sandbox setups.
    </div>
    <div class="cv-alert cv-alert--warning" style="margin-top:var(--cv-space-3);">
        <strong>About Meta's 24-hour rule:</strong> WhatsApp lets a business send free-form messages only within
        24 hours of the contact's last message to you. Outside that window Twilio requires approved
        <strong>template</strong> messages (created in Twilio's Content Template builder and approved by Meta).
        In practice: transactional alerts (invoices, payments, tickets) sent from the Sandbox work for testing;
        for production volume — especially marketing broadcasts — register your sender and get your templates
        approved, then keep campaigns to opted-in audiences.
    </div>
</div>

<div class="cv-card" style="margin-bottom:var(--cv-space-4);">
    <h2 class="cv-card__title">✍️ Compose & send (reminders + broadcasts)</h2>
    <p style="color:var(--cv-text-secondary);">
        Send <strong>unpaid-invoice reminders</strong>, <strong>pending-order reminders</strong> (one message per
        client, content built automatically), or a <strong>marketing/announcement broadcast</strong> you write —
        optionally drafted or polished by your AI copilot. Use <code>{first_name}</code> in a broadcast to
        personalise it per client. Clients without a usable WhatsApp number are skipped and counted, never guessed.
    </p>
    <form method="post" action="/admin/whatsapp/broadcast" onsubmit="return confirm('Send now to the selected audience? This cannot be undone.');">
        <?= csrf_field() ?>
        <div class="cv-field">
            <label class="cv-label">Audience</label>
            <select class="cv-select" name="audience" style="max-width:32rem;">
                <option value="invoices">🔔 Clients with unpaid invoices (<?= $audienceCounts['invoices'] ?>)</option>
                <option value="orders">🔔 Clients with pending orders (<?= $audienceCounts['orders'] ?>)</option>
                <option value="all">📣 All clients with a WhatsApp number (<?= $audienceCounts['all'] ?>)</option>
            </select>
            <p style="color:var(--cv-text-secondary);font-size:var(--cv-text-xs);">
                The first two audiences get an automatic reminder message (invoice number, amount, due date /
                order number); the broadcast audience sends exactly the message below. Sends are capped at
                <?= WhatsAppBroadcast::BATCH_LIMIT ?> per click — the summary tells you when more remain.
            </p>
        </div>
        <div class="cv-field">
            <label class="cv-label">Message (used by the broadcast audience)</label>
            <textarea class="cv-textarea" id="wa-message" name="message" rows="5" style="max-width:44rem;"
                      placeholder="e.g. Hi {first_name}! 🎉 January sale: 20% off ALL yearly hosting plans until Jan 31. Reply here or open a ticket to claim it."></textarea>
        </div>
        <div class="cv-field">
            <label class="cv-label">AI instruction — draft from scratch, or refine the message above</label>
            <div style="display:flex;gap:8px;flex-wrap:wrap;max-width:44rem;">
                <input class="cv-input" type="text" id="wa-instruction" name="instruction" style="flex:1;min-width:16rem;"
                       placeholder="e.g. friendly promo for our January sale, 20% off yearly plans, ends Jan 31, one emoji">
                <button class="cv-btn cv-btn--secondary" type="button" id="wa-ai-btn">✨ Draft with AI</button>
            </div>
            <p style="color:var(--cv-text-secondary);font-size:var(--cv-text-xs);">
                <?php if ($aiReady): ?>
                    Uses your AI Copilot credentials (Configuration → AI Copilot) — the draft lands in the message box for you to edit before sending.
                <?php else: ?>
                    Needs the AI Copilot set up first (Configuration → AI Copilot → API key) and the “WhatsApp composer” feature switched on.
                <?php endif; ?>
            </p>
            <p id="wa-ai-status" style="display:none;font-size:var(--cv-text-xs);"></p>
        </div>
        <button class="cv-btn" type="submit">📣 Send to audience</button>
    </form>
</div>

<div class="cv-card" style="margin-bottom:var(--cv-space-4);">
    <h2 class="cv-card__title">Settings</h2>
    <form method="post" action="/admin/whatsapp">
        <?= csrf_field() ?>
        <div class="cv-field">
            <label class="cv-label">Provider</label>
            <select class="cv-select" name="driver" id="wa-driver" style="max-width:32rem;" onchange="waToggleProviders()">
                <option value="termii" <?= $driver === 'termii' ? 'selected' : '' ?>>Termii — Nigerian, pay-as-you-go in Naira, easiest setup (recommended)</option>
                <option value="meta_cloud" <?= $driver === 'meta_cloud' ? 'selected' : '' ?>>Meta WhatsApp Cloud API — official, pay per conversation directly with Meta</option>
                <option value="twilio" <?= $driver === 'twilio' ? 'selected' : '' ?>>Twilio — global, credit-card billing</option>
            </select>
        </div>
        <div class="cv-field">
            <label class="cv-label" style="display:flex;align-items:center;gap:var(--cv-space-2);font-weight:700;cursor:pointer;">
                <input type="checkbox" name="enabled" value="1" <?= $enabled ? 'checked' : '' ?> style="width:auto;">
                Enable WhatsApp notifications (master switch)
            </label>
        </div>

        <div id="wa-provider-termii" class="wa-provider">
            <h3 style="margin:var(--cv-space-3) 0;">Termii</h3>
            <div class="cv-field">
                <label class="cv-label">Termii API Key</label>
                <input class="cv-input" type="password" name="termii_api_key" value="" placeholder="<?= $hasTermiiKey ? '••••••••  (leave blank to keep the saved one)' : 'paste your API key from accounts.termii.com' ?>">
                <p style="color:var(--cv-text-secondary);font-size:var(--cv-text-xs);">Termii → Dashboard → Settings → API Key. Wallet-funded in Naira; WhatsApp messages bill per conversation.</p>
            </div>
        </div>

        <div id="wa-provider-meta_cloud" class="wa-provider">
            <h3 style="margin:var(--cv-space-3) 0;">Meta WhatsApp Cloud API</h3>
            <div class="cv-field">
                <label class="cv-label">Access token (permanent System User token)</label>
                <input class="cv-input" type="password" name="meta_token" value="" placeholder="<?= $hasMetaToken ? '••••••••  (leave blank to keep the saved one)' : 'paste the token from Business Settings → System Users' ?>">
            </div>
            <div class="cv-field">
                <label class="cv-label">WhatsApp phone number ID</label>
                <input class="cv-input" type="text" name="meta_phone_id" value="<?= e($metaPhoneNumberId) ?>" placeholder="123456789012345 (Meta → WhatsApp → API Setup)">
            </div>
        </div>

        <div id="wa-provider-twilio" class="wa-provider">
            <h3 style="margin:var(--cv-space-3) 0;">Twilio</h3>
            <div class="cv-field">
                <label class="cv-label">Twilio Account SID</label>
                <input class="cv-input" type="text" name="account_sid" value="<?= e($accountSid) ?>" placeholder="ACxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx">
            </div>
            <div class="cv-field">
                <label class="cv-label">Twilio Auth Token</label>
                <input class="cv-input" type="password" name="auth_token" value="" placeholder="<?= $hasToken ? '••••••••  (leave blank to keep the saved one)' : 'your Twilio Auth Token' ?>">
            </div>
        </div>

        <div class="cv-field">
            <label class="cv-label">WhatsApp sender — Twilio/Meta: the number · Termii: the device name</label>
            <input class="cv-input" type="text" name="from_number" value="<?= e($fromNumber) ?>" placeholder="+15551234567 (Twilio/Meta) · e.g. MyHostWA (Termii device name)">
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

<script>
(function () {
    var btn = document.getElementById('wa-ai-btn');
    if (!btn) { return; }
    var instruction = document.getElementById('wa-instruction');
    var message = document.getElementById('wa-message');
    var statusEl = document.getElementById('wa-ai-status');
    var tokenInput = document.querySelector('form[action="/admin/whatsapp/broadcast"] input[name="_token"]');

    function setStatus(color, text) {
        statusEl.style.display = 'block';
        statusEl.style.color = color;
        statusEl.textContent = text;
    }

    btn.addEventListener('click', function () {
        var text = (instruction.value || '').trim();

        if (text === '') {
            setStatus('var(--cv-color-danger-500)', 'Describe what the message should say first (or how to refine it).');
            return;
        }

        btn.disabled = true;
        setStatus('var(--cv-text-secondary)', 'Drafting with AI…');

        var body = new FormData();
        body.append('instruction', text);
        body.append('message', message.value || '');
        body.append('_token', tokenInput ? tokenInput.value : '');

        fetch('/admin/whatsapp/ai-draft', {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: body,
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                btn.disabled = false;

                if (data && data.success && data.text) {
                    message.value = data.text;
                    setStatus('var(--cv-color-success-600)', 'Draft ready — review and edit before sending.');
                } else {
                    setStatus('var(--cv-color-danger-500)', (data && data.error) || 'AI draft failed.');
                }
            })
            .catch(function () {
                btn.disabled = false;
                setStatus('var(--cv-color-danger-500)', 'AI request failed — check your connection and the AI Copilot settings.');
            });
    });
})();
</script>
