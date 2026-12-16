<?php

use CodeVault\Notifications\WhatsApp\WhatsAppBroadcast;

/** @var bool $enabled */
/** @var bool $isConfigured */
/** @var string $driver */
/** @var string $accountSid */
/** @var bool $hasToken */
/** @var string $twilioContentSid */
/** @var bool $hasTelnyxApiKey */
/** @var string $vonageApiKey */
/** @var bool $hasVonageApiSecret */
/** @var bool $hasInfobipApiKey */
/** @var string $infobipBaseUrl */
/** @var bool $hasMetaToken */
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
/** @var string $flashConnect */
/** @var bool $flashBroadcast */
/** @var string $broadcastAudience */
/** @var int $broadcastSent */
/** @var int $broadcastSkipped */
/** @var int $broadcastFailed */
/** @var array{invoices: int, orders: int, all: int} $audienceCounts */
/** @var bool $aiReady */
/** @var string $metaAppId */
/** @var bool $hasMetaAppSecret */
/** @var string $metaConfigId */
/** @var bool $metaConnectReady */
/** @var bool $metaAppPreset */
/** @var int $metaTokenExpires */
/** @var string $metaRedirectUri */
/** @var array<int, array{id: string, display_phone_number: string, verified_name: string, code_verification_status: string}> $metaNumberChoices */
?>
<div class="cv-card" style="margin-bottom:var(--cv-space-4);">
    <h1 class="cv-card__title">💬 WhatsApp Alerts</h1>
    <p><a href="/admin">&larr; Back to dashboard</a></p>
    <p style="color:var(--cv-text-secondary);">
        Sends real-time WhatsApp messages to <strong>clients</strong> (the mobile number saved on their account)
        and <strong>your admin numbers</strong> for invoices, payments, service status changes, domain renewals,
        registration verification and support tickets — powered by your own Meta Cloud API account (official,
        no monthly platform fee) or Twilio, selected below.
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
<?php if ($flashConnect !== ''): ?>
    <?php $connectClass = $flashConnect === 'connected' ? 'cv-alert--success' : ($flashConnect === 'error' ? 'cv-alert--error' : 'cv-alert--warning'); ?>
    <div class="cv-alert <?= $connectClass ?>" style="margin-bottom:var(--cv-space-4);">
        <?= $flashConnect === 'connected' ? '✓ ' : ($flashConnect === 'error' ? '✕ ' : 'ℹ ') ?><?= e($flashMessage) ?>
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
        Every event can be switched off individually below. Sends are <strong>best-effort</strong>: a provider
        outage never blocks the invoice, payment or ticket action that triggered it — failures (and every send)
        are recorded in <code>storage/logs/whatsapp.log</code> for checking.
    </p>
</div>

<div class="cv-card" style="margin-bottom:var(--cv-space-4);">
    <h2 class="cv-card__title">✍️ Compose & send (reminders + broadcasts)</h2>
    <p style="color:var(--cv-text-secondary);">
        Send <strong>unpaid-invoice reminders</strong>, <strong>pending-order reminders</strong> (one message per
        client, content built automatically), or a <strong>marketing/announcement broadcast</strong> you write —
        optionally drafted or polished by your AI copilot. Use <code>{first_name}</code> in a broadcast to
        personalise it per client. Clients without a usable WhatsApp number are skipped and counted, never guessed.
    </p>
    <form method="post" action="/admin/whatsapp/broadcast" data-confirm="Send now to the selected audience? This cannot be undone.">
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
            <select class="cv-select" name="driver" id="wa-driver" style="max-width:42rem;">
                <option value="meta_cloud" <?= $driver === 'meta_cloud' ? 'selected' : '' ?>>Meta WhatsApp Cloud API — official, cheapest (no provider fee), one-click connect</option>
                <option value="twilio" <?= $driver === 'twilio' ? 'selected' : '' ?>>Twilio — pay as you go ($0.005/msg + Meta rate), instant sandbox</option>
                <option value="telnyx" <?= $driver === 'telnyx' ? 'selected' : '' ?>>Telnyx — pay as you go ($0.004/msg + Meta rate), no monthly fee</option>
                <option value="vonage" <?= $driver === 'vonage' ? 'selected' : '' ?>>Vonage — pay as you go ($0.00219/msg + Meta rate), inbound free</option>
                <option value="infobip" <?= $driver === 'infobip' ? 'selected' : '' ?>>Infobip — pay as you go (all-in per-message rates), no monthly fee</option>
            </select>
            <p style="color:var(--cv-text-secondary);font-size:var(--cv-text-xs);">
                Every provider is pay-as-you-go — no monthly platform fees. Each provider's setup guide is built into its
                own section below and only loads when you select it, so this page stays short.
            </p>
        </div>
        <div class="cv-field">
            <label class="cv-label" style="display:flex;align-items:center;gap:var(--cv-space-2);font-weight:700;cursor:pointer;">
                <input type="checkbox" name="enabled" value="1" <?= $enabled ? 'checked' : '' ?> style="width:auto;">
                Enable WhatsApp notifications (master switch)
            </label>
        </div>

        <div id="wa-provider-meta_cloud" class="wa-provider"<?= $driver === 'meta_cloud' ? '' : ' style="display:none;"' ?>>
            <h3 style="margin:var(--cv-space-3) 0;">Meta WhatsApp Cloud API</h3>

            <?php if ($metaNumberChoices !== []): ?>
                <div class="cv-alert cv-alert--info" style="margin-bottom:var(--cv-space-3);">
                    <strong>Pick the WhatsApp number to send from</strong> — one click, verified and saved:
                    <?php foreach ($metaNumberChoices as $choice): ?>
                        <form method="post" action="/admin/whatsapp/choose-number" style="display:inline-block;margin:8px 8px 0 0;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="phone_id" value="<?= e((string) ($choice['id'] ?? '')) ?>">
                            <button class="cv-btn cv-btn--secondary" type="submit">Use <?= e((string) (($choice['display_phone_number'] ?? '') ?: ($choice['id'] ?? ''))) ?></button>
                        </form>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($metaAppPreset): ?>
                <div class="cv-alert cv-alert--success" style="margin-bottom:var(--cv-space-3);">
                    <strong>✓ Meta app pre-configured on this server</strong> — no keys to paste, no dashboard setup.
                    Click the button and accept Facebook's permissions screen; your WhatsApp phone number is
                    detected and saved automatically.
                    <?php if ($metaTokenExpires > 0): ?>
                        <p style="margin:var(--cv-space-2) 0;">✓ <strong>Connected</strong> — access token valid until <?= date('j M Y', $metaTokenExpires) ?>. It renews itself automatically before expiry, so this stays connected.</p>
                    <?php elseif ($hasMetaToken): ?>
                        <p style="margin:var(--cv-space-2) 0;">✓ <strong>Connected</strong> — a token is saved (expiry unknown; reconnect to refresh it).</p>
                    <?php else: ?>
                        <p style="margin:var(--cv-space-2) 0;">Not connected yet — click below and accept Facebook's grant screen.</p>
                    <?php endif; ?>
                    <div style="display:flex;gap:var(--cv-space-3);align-items:center;flex-wrap:wrap;margin:var(--cv-space-2) 0 0;">
                        <a class="cv-btn" href="/admin/whatsapp/connect">🔗 <?= $hasMetaToken ? 'Reconnect with Facebook' : 'Connect with Facebook' ?></a>
                        <?php if ($hasMetaToken): ?>
                            <form method="post" action="/admin/whatsapp/disconnect" data-confirm="Remove the saved Meta connection (token and phone number)?">
                                <?= csrf_field() ?>
                                <button class="cv-btn cv-btn--secondary" type="submit">Disconnect</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php else: ?>
                <div class="cv-alert cv-alert--info" style="margin-bottom:var(--cv-space-3);">
                    <?php if ($metaConnectReady): ?>
                        <strong>⚡ One-click connect</strong> — your Meta app is linked. Click the button, grant access in the
                        Facebook window, and the token <em>and</em> your WhatsApp phone number are discovered and saved automatically.
                        <?php if ($metaTokenExpires > 0): ?>
                            <p style="margin:var(--cv-space-2) 0;">✓ <strong>Connected</strong> — access token valid until <?= date('j M Y', $metaTokenExpires) ?>. When it nears expiry (or Meta ever rejects it), reconnect here in one click.</p>
                        <?php elseif ($hasMetaToken): ?>
                            <p style="margin:var(--cv-space-2) 0;">✓ <strong>Connected</strong> — a token is saved (expiry unknown; reconnect to refresh it).</p>
                        <?php else: ?>
                            <p style="margin:var(--cv-space-2) 0;">Not connected yet — click below and accept Facebook's grant screen.</p>
                        <?php endif; ?>
                        <div style="display:flex;gap:var(--cv-space-3);align-items:center;flex-wrap:wrap;margin:var(--cv-space-2) 0 0;">
                            <a class="cv-btn" href="/admin/whatsapp/connect">🔗 <?= $hasMetaToken ? 'Reconnect with Facebook' : 'Connect with Facebook' ?></a>
                            <?php if ($hasMetaToken): ?>
                                <form method="post" action="/admin/whatsapp/disconnect" data-confirm="Remove the saved Meta connection (token and phone number)?">
                                    <?= csrf_field() ?>
                                    <button class="cv-btn cv-btn--secondary" type="submit">Disconnect</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <strong>⚡ One-click connect</strong> — three quick steps on Meta's site (do them once, ≈3 minutes),
                        then this page connects everything in one click:
                        <ol style="margin:var(--cv-space-2) 0 0;padding-left:1.4rem;line-height:1.8;">
                            <li>
                                Create a <strong>Business</strong>-type app at
                                <a href="https://developers.facebook.com/apps" target="_blank" rel="noopener">developers.facebook.com/apps</a>
                                and add the <strong>WhatsApp</strong> product to it (App Dashboard → Add Product).
                            </li>
                            <li>
                                In the same app open <strong>Facebook Login for Business → Settings</strong>, click
                                <strong>Create configuration</strong>, add the permissions
                                <code>whatsapp_business_messaging</code>, <code>whatsapp_business_management</code> and
                                <code>business_management</code>, and copy the <strong>Config ID</strong>.
                            </li>
                            <li>
                                Copy the <strong>App ID</strong> and <strong>App Secret</strong> (App Settings → Basic).
                                Paste all three into the Advanced section below, and add the callback URL
                                <input class="cv-input" type="text" value="<?= e($metaRedirectUri) ?>" readonly style="max-width:34rem;margin:6px 0;font-family:monospace;font-size:var(--cv-text-xs);">
                                as a <strong>Valid OAuth Redirect URI</strong> on that same configuration screen.
                            </li>
                        </ol>
                        <p style="margin:var(--cv-space-2) 0 0;">Save the form — the blue <strong>Connect with Facebook</strong> button appears right here. Works immediately for your own account; Meta may later ask for business verification before high-volume sending (their rule for every WhatsApp sender).</p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <details style="margin-top:var(--cv-space-2);">
                <summary style="cursor:pointer;font-weight:600;">Advanced — use your own Meta app or paste a token manually</summary>
                <div style="margin-top:var(--cv-space-2);">
                    <?php if ($metaAppPreset): ?>
                        <p style="color:var(--cv-text-secondary);font-size:var(--cv-text-xs);margin:0 0 var(--cv-space-2);">
                            The server's pre-configured Meta app is used until you save your own values here.
                        </p>
                    <?php endif; ?>
                    <div class="cv-field">
                        <label class="cv-label">Meta App ID</label>
                        <input class="cv-input" type="text" name="meta_app_id" value="<?= e($metaAppId) ?>" placeholder="1234567890123456 (App Settings → Basic)">
                    </div>
                    <div class="cv-field">
                        <label class="cv-label">Meta App Secret</label>
                        <input class="cv-input" type="password" name="meta_app_secret" value="" placeholder="<?= $hasMetaAppSecret ? '••••••••  (leave blank to keep the saved one)' : 'from App Settings → Basic' ?>">
                    </div>
                    <div class="cv-field">
                        <label class="cv-label">Facebook Login for Business Config ID</label>
                        <input class="cv-input" type="text" name="meta_config_id" value="<?= e($metaConfigId) ?>" placeholder="123456789012345 (Facebook Login for Business → Settings)">
                    </div>

                    <p style="color:var(--cv-text-secondary);font-size:var(--cv-text-xs);margin:var(--cv-space-3) 0 var(--cv-space-2);">
                        <strong>Manual paste (alternative)</strong> — Connect fills both of these automatically; you only need them if
                        you prefer minting a System User token by hand:
                    </p>
                    <div class="cv-field">
                        <label class="cv-label">Access token</label>
                        <input class="cv-input" type="password" name="meta_token" value="" placeholder="<?= $hasMetaToken ? '••••••••  (leave blank to keep the saved one)' : 'paste the token from Business Settings → System Users' ?>">
                    </div>
                    <div class="cv-field">
                        <label class="cv-label">WhatsApp phone number ID</label>
                        <input class="cv-input" type="text" name="meta_phone_id" value="<?= e($metaPhoneNumberId) ?>" placeholder="123456789012345 (Meta → WhatsApp → API Setup)">
                    </div>
                </div>
            </details>
        </div>

        <div id="wa-provider-twilio" class="wa-provider"<?= $driver === 'twilio' ? '' : ' style="display:none;"' ?>>
            <h3 style="margin:var(--cv-space-3) 0;">Twilio — setup guide</h3>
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
                    <strong>Save your credentials here</strong>: paste the Account SID and Auth Token in the fields below, set the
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
            <div class="cv-alert cv-alert--warning" style="margin-top:var(--cv-space-3);">
                <strong>About Meta's 24-hour rule (why a test can fail with "ContentSid Required"):</strong> WhatsApp lets a
                business send free-form messages only within 24 hours of the contact's last message to you. Outside that
                window Twilio REJECTS the send (error 21654/63016) unless it goes through an approved <strong>template</strong>.
                The quick test fix: send any WhatsApp message from the recipient phone to your sender number, then test again.
                The permanent fix: paste one approved template's Content SID into the
                <strong>"WhatsApp template Content SID"</strong> field below — one generic Utility template (approved in
                minutes) and every alert delivers at any time.
            </div>
            <p style="color:var(--cv-text-secondary);font-size:var(--cv-text-xs);margin:var(--cv-space-3) 0 0;">
                <strong>Credentials</strong> — paste the values from Twilio's dashboard here (all pay-as-you-go, no monthly fee):
            </p>
            <div class="cv-field">
                <label class="cv-label">Twilio Account SID</label>
                <input class="cv-input" type="text" name="account_sid" value="<?= e($accountSid) ?>" placeholder="ACxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx">
            </div>
            <div class="cv-field">
                <label class="cv-label">Twilio Auth Token</label>
                <input class="cv-input" type="password" name="auth_token" value="" placeholder="<?= $hasToken ? '••••••••  (leave blank to keep the saved one)' : 'your Twilio Auth Token' ?>">
            </div>
            <div class="cv-field">
                <label class="cv-label">WhatsApp template Content SID (optional — makes alerts deliverable at any time)</label>
                <input class="cv-input" type="text" name="twilio_content_sid" value="<?= e($twilioContentSid) ?>" placeholder="HXxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx (Twilio → Messaging → Content Template Builder)">
                <p style="color:var(--cv-text-secondary);font-size:var(--cv-text-xs);">
                    WhatsApp rejects business-initiated free-form messages outside 24 hours of the phone's last message to you
                    (Twilio error 21654 "ContentSid Required" — Meta's rule, enforced by Twilio since April 2025, even on the Sandbox).
                    Create ONE generic template in Twilio (Messaging → Content Template Builder → new WhatsApp content, category
                    <strong>Utility</strong>, body: <code>Hello! Update regarding your account: {{1}} — reply to this message to continue.</code>),
                    submit it for approval (most pass within minutes), and paste its <strong>Content SID</strong> (<code>HX…</code>) here.
                    WHMP then sends every alert through it — the full alert text rides as variable {{1}} — deliverable at any time.
                    Leave blank to send free-form only (works while the phone's 24-hour window is open).
                </p>
            </div>
        </div>

        <div id="wa-provider-telnyx" class="wa-provider"<?= $driver === 'telnyx' ? '' : ' style="display:none;"' ?>>
            <h3 style="margin:var(--cv-space-3) 0;">Telnyx — setup guide</h3>
            <ol style="color:var(--cv-text-secondary);line-height:1.9;">
                <li>
                    <strong>Create a Telnyx account</strong> at <strong>telnyx.com</strong> (pay-as-you-go — fund it with a card,
                    no monthly platform fee). Generate an API key under <strong>Developer Center → API Keys → Create API Key</strong>.
                </li>
                <li>
                    <strong>Connect WhatsApp</strong>: Telnyx Portal → <strong>Messaging → WhatsApp → Connect WhatsApp Business
                    Account</strong> — the embedded signup walks your Meta Business Manager login and gives you a WhatsApp-enabled
                    number (or bring your own). Meta business verification may be requested for volume.
                </li>
                <li>
                    <strong>Save your credentials here</strong>: paste the API key below, set the
                    <strong>sender number</strong> (global field below) to your Telnyx WhatsApp number, tick
                    <strong>Enable WhatsApp notifications</strong>, then <strong>Save WhatsApp Settings</strong>.
                </li>
                <li>
                    <strong>Prove it works</strong>: <strong>📤 Send test WhatsApp</strong>. Same Meta 24-hour rule as every
                    provider: free-form text needs the phone to have messaged you within 24 hours; outside that window an
                    approved template is required (Telnyx → Messaging → WhatsApp → message templates).
                </li>
            </ol>
            <p style="color:var(--cv-text-secondary);font-size:var(--cv-text-xs);margin:var(--cv-space-3) 0 0;">
                <strong>Credentials</strong> — one secret plus the sender number:
            </p>
            <div class="cv-field">
                <label class="cv-label">Telnyx API key</label>
                <input class="cv-input" type="password" name="telnyx_api_key" value="" placeholder="<?= $hasTelnyxApiKey ? '••••••••  (leave blank to keep the saved one)' : 'from Developer Center → API Keys (KEY…)'; ?>">
            </div>
        </div>

        <div id="wa-provider-vonage" class="wa-provider"<?= $driver === 'vonage' ? '' : ' style="display:none;"' ?>>
            <h3 style="margin:var(--cv-space-3) 0;">Vonage — setup guide</h3>
            <ol style="color:var(--cv-text-secondary);line-height:1.9;">
                <li>
                    <strong>Create a Vonage account</strong> at <strong>dashboard.vonage.com</strong> (pay-as-you-go credit,
                    no monthly platform fee, inbound messages free). Copy your <strong>API key</strong> and <strong>API secret</strong>
                    from <strong>Dashboard → API settings</strong> (both shown at the top of the page).
                </li>
                <li>
                    <strong>Get a WhatsApp sender</strong>: for instant testing use <strong>Messaging → Messages Sandbox</strong>
                    (scan the QR / send the join message from your phone to the sandbox number <strong>14157386102</strong> —
                    only allow-listed phones can be reached). For production, buy a number and connect a WhatsApp Business
                    Account (Meta business verification takes a day or two).
                </li>
                <li>
                    <strong>Save your credentials here</strong>: paste the API key and secret below, set the
                    <strong>sender number</strong> (global field below) to the sandbox number <strong>14157386102</strong> or
                    your production sender, tick <strong>Enable WhatsApp notifications</strong>, then
                    <strong>Save WhatsApp Settings</strong>.
                </li>
                <li>
                    <strong>Prove it works</strong>: <strong>📤 Send test WhatsApp</strong>. Same Meta 24-hour rule: free-form
                    text needs the phone to have messaged you within 24 hours; outside that window an approved template is
                    required (Vonage → Messages → Templates).
                </li>
            </ol>
            <p style="color:var(--cv-text-secondary);font-size:var(--cv-text-xs);margin:var(--cv-space-3) 0 0;">
                <strong>Credentials</strong> — key + secret plus the sender number:
            </p>
            <div class="cv-field">
                <label class="cv-label">Vonage API key</label>
                <input class="cv-input" type="text" name="vonage_api_key" value="<?= e($vonageApiKey) ?>" placeholder="a1b2c3d4 (Dashboard → API settings)">
            </div>
            <div class="cv-field">
                <label class="cv-label">Vonage API secret</label>
                <input class="cv-input" type="password" name="vonage_api_secret" value="" placeholder="<?= $hasVonageApiSecret ? '••••••••  (leave blank to keep the saved one)' : 'from Dashboard → API settings'; ?>">
            </div>
        </div>

        <div id="wa-provider-infobip" class="wa-provider"<?= $driver === 'infobip' ? '' : ' style="display:none;"' ?>>
            <h3 style="margin:var(--cv-space-3) 0;">Infobip — setup guide</h3>
            <ol style="color:var(--cv-text-secondary);line-height:1.9;">
                <li>
                    <strong>Create an Infobip account</strong> at <strong>portal.infobip.com</strong> (free trial credits, then
                    pay-as-you-go per message — no monthly platform fee). Copy your <strong>API key</strong>
                    (Portal → <strong>API Keys</strong> — create one with the WhatsApp <code>message:send</code> scope) and your
                    <strong>base URL</strong>, shown right beside the key (it is account-specific, e.g. <code>abc123.api.infobip.com</code>).
                </li>
                <li>
                    <strong>Get a WhatsApp sender</strong>: Infobip Portal → <strong>Channels → WhatsApp</strong> — add and verify
                    a number, or use the shared number for quick testing.
                </li>
                <li>
                    <strong>Save your credentials here</strong>: paste the API key and the base URL below, set the
                    <strong>sender number</strong> (global field below) to your Infobip WhatsApp sender, tick
                    <strong>Enable WhatsApp notifications</strong>, then <strong>Save WhatsApp Settings</strong>.
                </li>
                <li>
                    <strong>Prove it works</strong>: <strong>📤 Send test WhatsApp</strong>. Same Meta 24-hour rule: free-form
                    text needs the phone to have messaged you within 24 hours; outside that window an approved template is
                    required (Infobip → WhatsApp → Templates).
                </li>
            </ol>
            <p style="color:var(--cv-text-secondary);font-size:var(--cv-text-xs);margin:var(--cv-space-3) 0 0;">
                <strong>Credentials</strong> — API key + your account's base URL plus the sender number:
            </p>
            <div class="cv-field">
                <label class="cv-label">Infobip API key</label>
                <input class="cv-input" type="password" name="infobip_api_key" value="" placeholder="<?= $hasInfobipApiKey ? '••••••••  (leave blank to keep the saved one)' : 'App key from Portal → API Keys'; ?>">
            </div>
            <div class="cv-field">
                <label class="cv-label">Infobip base URL (account-specific)</label>
                <input class="cv-input" type="text" name="infobip_base_url" value="<?= e($infobipBaseUrl) ?>" placeholder="abc123.api.infobip.com">
            </div>
        </div>

        <div class="cv-field">
            <label class="cv-label">WhatsApp sender number (your provider's WhatsApp number)</label>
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
        Proves the credentials end to end: the message goes out through your selected provider exactly as the real alerts do.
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

