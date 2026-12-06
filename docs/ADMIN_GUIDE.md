# CodeVault Admin Guide

A day-to-day operations reference for whoever runs the admin panel (`/admin`). For setup/deployment, see the root [`README.md`](../README.md).

## Core billing

- **Cancellations** — a client cancelling a service chooses the option themselves: **⚡ Cancel immediately** (the service ends right away, unused time is not refunded) or **📅 Cancel at the end of the billing period** (keeps what they paid for; it does not renew). Every end-of-period request lands in **Admin → Cancellations** for review, where the admin can switch the option either way: **⚡ Cancel Immediately Instead** is available both on pending requests (before approval) and on approved ones still waiting for their scheduled date (after approval) — it cancels the service right then, marks the request completed, and notifies the client. Cancelling a service cancels its unpaid invoices; cPanel/CyberPanel accounts are terminated on the server, and InterServer VPS/dedicated servers are cancelled through the provider's API — immediately on approval, or by the cron on the scheduled date. A failed API cancellation emails the admins for manual review (the request still completes, so billing stops). Nocix publishes no cancellation endpoint, so those servers are only marked cancelled here — cancel them in the Nocix portal.
- **White-labelled client surfaces** — clients never see the name of any upstream API provider — server providers (Nocix, InterServer, WholesaleInternet) or registrar API providers (Upperlink/GO54, ConnectReseller, ResellerClub, Namecheap) — anywhere on the website or in email. Client-area toasts and domain-page flashes, the domain-search availability messages, staff support replies (web and the reply email), the domain-registered client email, and auto-opened ticket bodies all pass through a white-label scrubber that rewrites provider names to "the server provider" / "the registrar": a client whose registrar lock toggle fails during an outage reads "Could not reach the registrar API." To a client, this platform **is** the registrar and the server company. Admin pages, admin emails and the activity log deliberately keep the real names so staff can operate.
- **When the database is in forced-recovery mode** — if the error log fills with `SQLSTATE[HY000]: General error: 1881 Operation not allowed when innodb_force_recovery > 0`, MySQL was **started** in recovery mode (nearly always after a crash/corruption scare) and refuses **every InnoDB write**: registrations, OTP codes, payments, everything that writes. No application change can lift it. Recovery runbook: (1) take a full filesystem backup of the datadir before touching anything; (2) `CHECK TABLE` the critical tables (clients, invoices, transactions, client_registration_otps) and dump + re-import any that report corruption; (3) restart MySQL with `innodb_force_recovery=0` (remove the setting). While the server is degraded, visitors now get a calm "temporarily unavailable — please try again" page instead of a raw fatal, registration/resend and password-reset failures are logged with the real cause instead of blanking the page, and the 1881 log line itself carries the runbook text.
- **Orders / Invoices / Services** — orders land `pending`; accept them from the Orders queue. Invoices generate automatically ahead of a service's due date (recurring billing cron) or on-demand (billable items, upgrade/downgrade proration). **Admin → Invoices** also offers one-click cleanups above the list: zero-value unpaid invoices can be settled in bulk, and a red callout appears whenever unpaid invoices are attached to **cancelled or terminated services** ("Cancel N Invoice(s)") — those debts can never be collected, so cancelling them stops reminders and overdue totals from chasing money that will never arrive. Only unpaid invoices linked to a dead service are touched; paid, refunded and unlinked invoices are never affected.
- **Products** — organized into Product Groups, each product has per-billing-cycle pricing (Products → a product → Pricing) and optional Configurable Options. A product flagged `is_upsell` shows as a cart add-on suggestion.
- **Product Add-ons** (Admin → Products → Product Add-ons) — link any product as a recurring add-on to a parent product (optionally pin it to one billing cycle, or leave it available on any). Clients then see an **Add-ons** button on that service and can add/remove the linked add-ons themselves. Each add-on is billed as its own child service: setup fee + first period are invoiced immediately, and the recurring billing engine handles every later period on the parent's cycle. Removing an add-on stops it renewing; the parent service is never touched.
- **Tax Rules** — country/state-specific rates; a client's tax is resolved by their billing address, `tax_exempt` clients are never taxed regardless of a matching rule.
- **Bulk Price Updates** (Admin → Bulk Price Updates, under Provisioning and Domains) — reprice many items in one pass: pick **products by their category** (with per-product narrowing) and choose which billing cycles to touch (setup fees optional), and/or pick **domain extensions by TLD** with the register/transfer/renew fields, then apply a percentage or flat increase/decrease (never below zero). Only existing price rows are adjusted — a cycle a product doesn't offer is never created here. After applying, every client who **subscribes to an affected product at one of the changed cycles or holds a domain under an affected extension** is emailed a `price_update_notice` price review listing only the lines that affect them (one email per client even when both product and domain prices moved); subscribers whose own cycle/extension didn't change get nothing. Delivery is queued like every outbound email. Both halves are permission-split (`products.manage` / `domains.manage`).
- **Payment Gateways** — the built-in Manual gateway (bank transfer, staff mark-paid) always works with zero configuration; add real gateway modules by implementing the `GatewayModule` SDK interface. Each gateway card also carries a **Resellers: On/Off** toggle: switching a gateway off for resellers hides it from clients of reseller storefronts only (their invoice and payment pages) and rejects their payment attempts, while the platform's own site keeps offering it. The flag is independent of the global enable toggle — a globally disabled gateway is hidden from everyone regardless.
- **Instant invoice lists** — the admin invoices page and the client **My Invoices** page filter without reloads: the status tabs (admin: All / **Paid Today** / Unpaid / Paid; client: All / Unpaid / Paid / Cancelled / Refunded) are prefetched on page load and swap instantly on click, the search box takes **any word or number** (invoice number, client name, email, amount, status, date — "3545", "INV-3545", "#3545", "19.99", "Ada", "overdue") and re-renders the rows in place as you type, and pagination is fetched the same way. The URL bar tracks the active tab/search so refresh and back/forward behave. Site-wide, internal links are prefetch/prerendered on hover (Speculation Rules) so whole-page navigation paints instantly in supporting browsers, with side-effectful URLs (payment callbacks, logouts, downloads/PDFs/exports, API) excluded; other browsers navigate as before.
- **BlockPayne crypto** (Admin → Payment Gateways → BlockPayne Crypto) — automated cryptocurrency checkout (BTC, BCH, LTC, ETH, USDT TRC-20/ERC-20) running in an on-page popup: paste your **API Key** (`bp_live_…`), **Webhook Secret**, pick the **Checkout Rail**, and add the shown **Webhook URL** in your BlockPayne dashboard, then enable the gateway. The rail options are **Direct to your wallet** (non-custodial — payments settle to your own wallet-derived addresses, 1.00% platform fee, the default) and **Processed (custodial, pilot)** (settled by BlockPayne's processed provider, BTC and USDT-TRC20 only, 0.50% — pilot-gated on BlockPayne's side, so if your account isn't approved yet invoice creation fails with a clear error and you can switch back to Direct). Clients pay an invoice by clicking **Pay with …**: the server creates the BlockPayne invoice, the popup lets them pick a coin, and the payment is recorded **only** after the signed webhook (`invoice.confirmed`, HMAC-SHA256 over the raw body) or the authenticated invoice poll reports status `confirmed` — a `detected` sighting, an expiry, or an underpayment never marks an invoice paid. Invoices are created in the invoice's own currency where supported (USD, NGN, EUR, GBP) with the 30-minute default expiry.
- **Manual crypto payments (USDT TRC-20)** — the human-reviewed alternative to the automated BlockPayne crypto gateway: paste your TRON wallet address on the gateway's card (**Admin → Payment Gateways → Crypto — USDT (TRC-20) · Manual review**), enable the gateway, and clients get a "send USDT, upload proof" page whenever they pay an invoice or add wallet funds. The amount is **quoted in USD** (the way crypto is always counted — same default as BlockPayne) no matter what currency the invoice displays: a ₦22,500 naira invoice shows "send $15.00 USDT (TRC-20)", and the figure **locks the moment the client submits** their proof (screenshot/PDF up to 10 MB, optional TXID) — a rate move afterwards never re-prices a submission. Submissions land on **Admin → Billing → Crypto Payments**: view the proof, then **Approve** (records the invoice's remaining balance through the ordinary payment pipeline — the invoice is marked paid, and a deposit invoice becomes wallet credit exactly like a BlockPayne payment; INVOICE_PAID fires, domain renewals renew) or **Reject** with a reason the client sees and can resubmit against. One pending submission per invoice. The card carries two audience toggles — **Available to platform clients** and **Available to resellers** — so you can switch the option on/off for each independently; a reseller's own storefront customers follow the card's normal "Reseller customers" toggle and start OFF (their stores keep accepting orders through your normal gateways either way). No API, no webhook; approvals are idempotent (a second click can never record a second payment). If the invoice was already paid when you approve — another gateway, a manual mark-paid, wallet credit — the submission is **approved automatically** with a clear note and **no second payment recorded**; if the invoice was **cancelled**, the submission closes as **Cancelled** instead of letting you approve onto a dead invoice. Cancelling any invoice (single, bulk, the dead-service sweep, or through a service/order cancellation) also sweeps every pending submission attached to it automatically: they leave the review queue as **Cancelled**, your Slack/Discord/webhook notification channels receive the cancellation ping, and the client's crypto page shows the closure reason.- **Fraud Protection** — every order is scored on placement by all registered `FraudModule`s (max score wins, not average); a hold routes it to the fraud review queue instead of the normal pending queue.
- **Domain TLD pricing** (`/admin/domain-pricing`) — tick the checkboxes (or **select all**) on the TLD
  table and press **Delete selected** to remove many extensions at once; one confirmation covers the
  whole selection and the page reports how many rows went. Clients can no longer order a deleted
  extension until it is added back, so the confirm says so.
- **Domain registration & approval flow** — a bought domain lands `pending` on its order (the order page lists it in its own table, and pending rows on the Orders list are tagged "🌐 N domain registration(s) — approving registers it"). **Accepting the order sends every pending domain on it to its registrar and activates it** (dates, nameservers, renewal billing) in the background job; you get a completion/failure email per domain. The paid invoice links straight to its order. For a domain stuck pending (order already accepted, or a previous attempt failed), **Admin → Domains → the domain → "Approve & Register"** submits it to the registrar immediately — same path, immediate activation. Registrars require an assigned, complete registrant: the page shows the registrant on file and blocks submission with the exact missing fields (name/email/address/city/ZIP/country/phone) instead of letting the API reject the order with an opaque error. ConnectReseller and ResellerClub orders carry a registrant contact resolved automatically — the client's existing contact at the registrar is reused (found by email), or one is created from the domain/client details and linked (`domains.registrar_contact_id`) so later actions never duplicate it. ResellerClub additionally needs a **Default Customer ID** in its registrar config before it can register anything. Upperlink (WHMCS Domains Reseller API) needs no contact record — but its register/transfer calls only recognise a registrant in the role-keyed `contacts[registrant][…]` structure, which the module now sends (it used to send a flat list the API read as "no registrant", failing every registration).
- **Registrant preflight on every registration path** — the "Cannot be submitted yet: the registrant is missing …" block is not just on the domain page: **order acceptance, checkout autosetup, the paid-invoice hook and the admin create-domain form all run the same check first**, so an incomplete client profile can never reach the registrar. This closes the live failure where order acceptance burned an attempt on a profile with no country — ConnectReseller answered HTTP 400 mid-order and left half-created side records (a customer, a country-less contact) on the reseller account. A blocked domain stays pending with the exact missing fields recorded on it; fill them on the Contact page (or the client's profile) and press Register.
- **Registrar API responses are surfaced, not swallowed** — Upperlink (WHMCS Domains Reseller addon) answers some actions with a bare JSON string (`"success"`); that is a real success, not an unreadable body (registrations that DID happen were being recorded as "unreadable response (HTTP 200)"). ConnectReseller's errors now show the API's own sentence: a JSON-string body is quoted verbatim, and a non-JSON body is quoted with a snippet — no more bare "Unexpected response (HTTP 400)". When ConnectReseller creates a registrant contact, its ID is read straight from the create response (falling back to the registrant search, which may lag a fresh contact); if both miss, the message says to retry shortly — the contact already exists and will be found and reused.- **Domain renewals at the registrar** — the renewal invoice generating ahead of expiry is payment-gated:
  the registrar is only asked to renew once the invoice is **paid**, and on success the new expiry date is
  **fetched from the registrar**, not computed locally (Upperlink is re-read right after the renewal;
  ResellerClub's renew answer carries the new `endtime`; Namecheap's carries `ExpirationDate`), so the date
  the client renews against is the registrar's own. When a registrar answers success but carries no date
  yet (registry not propagated), the local date extends the **current** expiry by the renewed years — the
  same arithmetic the registrar itself uses. Responses are parsed tolerantly: a WHMCS-host quirk that wraps
  the addon's success JSON in PHP notices/BOM/HTML no longer records a successful renewal as an error (the
  live symptom was "Unexpected response (HTTP 200)" with the domain actually renewed at Upperlink and the
  local date never moving). A body with no JSON in it at all still fails, but the failure message now quotes
  the actual body. **Fixing already-affected domains:** a domain renewed at the registrar but not dated
  locally needs no second renewal — press **Sync with Registrar** on its page to pull the true expiry.
- **WHMCS-imported domains (sync/renew)** — domains imported through **Admin → WHMCS Import** carry the
  SOURCE system's registrar module name in their registrar field, and in the WHMCS "Domains Reseller"
  ecosystem that name is **provider-branded** (e.g. `DomainsReseller`, the provider's own brand) — it
  names a WHMCS module, not this app's registrar slug. The same applies to statuses: WHMCS tracks Grace,
  Redemption, Pending Transfer and Transferred Away, which the import previously collapsed onto "pending",
  hiding the real state. Both are fixed: imported module names are resolved to the registrar family they
  actually speak (`DomainsReseller`/GO54-branded → the Upperlink module — same API with your reseller
  credentials; WHMCS's built-in Stargate/ResellerID → the ResellerClub module), WHMCS statuses map fully
  onto the local ones, and **Bulk Sync by registrar now sweeps every spelling in that family** — a bulk
  sync filtered on Upperlink no longer silently skips the rows stored as `DomainsReseller`. The daily
  domain-sync job likewise reconciles pending/expired/grace/redemption domains, not only active ones, so
  imported rows are pulled to the registrar's truth (and a pending row that is live at the registrar is
  promoted to active, which re-arms renewal billing for it). Two states still need a human, and now say
  so instead of dead-ending: a registrar name no family claims (fail message: *re-point this domain at
  the registrar that actually manages it — Admin → Domains → the domain → Registrar*, or select several
  rows and use the bulk **re-point** action), and a recognised registrar whose API credentials were never
  filled in (*Admin → Domain Registrars → Configure*).
- **cPanel client tools & Imunify360 WebShield** — the client-area cPanel tool (email/FTP/database/DNS management and quick-login SSO) talks to WHM's JSON API from this billing server. If the hosting server runs Imunify360 with **cPanel account protection** (WebShield "Splash Screen", `WEBSHIELD.panel_protection`), WebShield answers panel-port requests with a JavaScript challenge: real browsers pass it once and get a 24h cookie, but server-to-server API automation cannot run JavaScript, so every tool call and SSO mint fails with an HTML challenge page instead of JSON. The tool detects this and reports it explicitly. Resolution on the WHM server, in order of preference:
  1. **Whitelist this billing server's IP** — `imunify360-agent whitelist ip add <IP>` (Imunify360 → Firewall → WhiteList). This is CloudLinux's documented answer for legitimate automation; the tool's error message includes the resolved outbound IP. Check `/var/log/imunify360-webshield/` if unsure.
  2. **Update WebShield** — builds before 1.31.4 have a bug where the Splash Screen loops forever ("Please wait while your request is being verified") even for real browsers, so clients cannot log in to cPanel at all. `bash imunify-force-update.sh` from the repo.
  3. **Turn off cPanel account protection** — `imunify360-agent config update '{"WEBSHIELD":{"panel_protection":false}}'` or untick it in Imunify360 → WebShield. This restores plain panel logins/SSO but removes the anti-bot challenge on ports 2082/2083 — prefer options 1–2.

  Clients whose IP is greylisted may see the challenge once; after passing it they are cookied for 24h and quick-login works normally.

## Multi-currency

**Admin → Currencies.** Add a currency with a code/symbol/exchange rate (rates are set manually here — there's no live FX feed wired up). The client-facing currency switcher (top of every storefront page, once 2+ currencies exist) lets a client browse in any active currency; their choice is locked onto the order/invoice at checkout time so historical documents never re-price themselves when you later update a rate.

## Localization

**Admin → Languages.** Ships with English (default), Spanish, and Arabic (RTL) pre-seeded. Only *active* languages appear in the switcher; the default language can't be deactivated. **Admin → Languages → Edit Strings** on a language lets you override individual translated strings without touching the file catalogs in `resources/lang/`.

Scope note: the translation catalogs cover the public storefront, cart/checkout, and shared header/footer chrome — not the entire admin panel or every client-area page. Extending coverage means adding keys to `resources/lang/en.php` (and the other catalogs) and calling `$t->get('your.key')` in the relevant view.

## Theme

**Admin → Theme.** Set a brand name, an optional logo URL, and a primary color (hex) — applies to both the client area and the admin panel itself (buttons, links, active-nav highlighting).

## Notifications

**Admin → Notifications.** Add a Slack incoming-webhook or a generic outbound webhook, subscribe it to one or more events (new order, invoice paid, new ticket, order held for fraud). Generic webhooks are HMAC-SHA256 signed (`X-CodeVault-Signature` header) when you set a secret, so the receiving endpoint can verify authenticity.

## Marketing campaigns

**Admin → Campaigns.** Compose a subject + HTML body and pick an audience target: every active client, accounts with no active product/domain (re-engagement), one client group, one individual client, **clients with specific products** (WHMCS-style — tick products in a searchable checkbox list with filter-as-you-type and "Select all" over the filtered rows), or external email addresses. Each recipient gets a unique open-tracking pixel; the campaign's detail page shows send/open status per recipient. Campaigns go through the same async email pipeline (queue + `email_log`) as every other outbound email — check **Admin → Email Log** (via a client's profile, or the raw `email_log` table) if a send looks stuck.

Old campaigns stay usable after sending: **Edit** rewrites a draft's or sent campaign's subject/body (and its audience, which takes effect the next time it sends — paused campaigns are content-only because their remaining recipients are already resolved); **Send Again** re-queues a sent campaign as a new *round* — the audience is resolved fresh at send time, earlier rounds' recipient/open history is kept, and the "only people who haven't received this campaign yet" checkbox limits the resend to new sign-ups (untick it to send everyone another copy); **Delete** removes a draft, paused or sent campaign together with its entire recipient history (a sending campaign must be paused first). The lists' Sent/Opened counts always describe the most recent round; older rounds stay visible on the campaign page.

Lifecycle emails run automatically via cron — currently just the service renewal reminder (7 days before `next_due_date`, once per billing cycle). Dunning (overdue-invoice reminders) is a separate, older engine — see the Billing section.

**Abandoned-cart recovery** — every change to a visitor's cart writes a lightweight snapshot (products, promo, total, timestamp) to `abandoned_carts`. An hourly cron sweep (`AbandonedCartJob`) finds carts untouched for 2+ hours and emails a recovery reminder with a direct checkout link. Guests can opt in on the cart page by entering an email (shown only to non-logged-in visitors); logged-in clients are recovered via their account email. By default each cart is emailed once — set `cart.abandoned_repeat_hours` in the settings table to re-remind every N hours, or `cart.abandoned_idle_minutes` to change the idle threshold. The email body lives in `database/templates/abandoned_cart_reminder_body.php` (editable via **Admin → Email Templates**, key `abandoned_cart_reminder`).

## Backups

**Admin → Backups.** "Run Backup Now" triggers an immediate full DB dump (plain SQL, no `mysqldump` dependency) + a zip of the application files, saved to `storage/backups/`. The automated schedule runs **at most once per day** (General Settings — the frequency field is floored at 24 hours; higher values such as 168 = weekly work too) at the configured daily automation time. **General Settings → "Enable automated backups"** switches the scheduled backup system off entirely while leaving the manual button working. Only one backup can ever run at a time — a run started while another is still going is skipped, not queued on top. **Terminate running backups** (the red button on the Backups page) cleans up after trouble: it closes out every "Running" history entry and deletes its half-written files — the leftovers of a crashed or previously piled-up run. If a backup is genuinely executing at that moment, its entry is removed and its partial files deleted, but the process itself cannot be force-killed from the browser (the page tells you); it simply finishes and the lock frees itself. Completed backups are never touched. The history table shows status/size/duration for every run, including failures with the error message.

## API credentials & the external API

**Admin → API Credentials** (requires `settings.manage`). Issue a scoped key/secret pair for the external REST API under `/api/*`:

- Each credential carries its own **scopes** (e.g. `clients.read`, `invoices.write`, `tickets.read`), so an integration only sees what you grant it. A credential with no matching scope gets a clear 401.
- The plaintext secret is shown **once**, at creation — only its Argon2id hash is stored, so it can't be recovered later. Copy it down immediately.
- Authenticate every request with `Authorization: Bearer <key>.<secret>`. Credentials are validated per request; deactivating one immediately cuts off every integration using it.

Available endpoints (all JSON, wrapped in `{status, data}`):

| Method | Path | Scope |
|---|---|---|
| GET | `/api/clients` / `/api/clients/{id}` | `clients.read` |
| GET | `/api/invoices` / `/api/invoices/{id}` | `invoices.read` |
| POST | `/api/invoices` (create from line items) | `invoices.write` |
| GET | `/api/services` | `services.read` |
| GET | `/api/domains` | `domains.read` |
| GET | `/api/tickets` | `tickets.read` |
| POST | `/api/tickets/{id}/reply` | `tickets.write` |
| GET | `/api/ping` | none (public liveness probe) |

**Uptime monitoring:** `GET /health` returns `{"status":"ok","database":"ok",...}` (200 when healthy, 503 when the DB is unreachable) and deliberately stays up during maintenance mode, so a monitor can tell "maintenance" apart from "down".

## Support

- **Tickets** — auto-escalate and auto-close on configurable timers (cron-driven); a resolved ticket can convert to a billable item. **Merge** folds one ticket's replies/attachments into another; **Split** (✂️ Split Ticket on a ticket page) moves a chosen reply and everything after it into a brand-new ticket with its own subject and department — useful when one ticket has quietly become two conversations. Both sides carry a private note marking where the split happened.
- **Mail Piping** — inbound email-to-ticket via IMAP (spec-correct; live delivery unverified in environments without `ext-imap`).
- **Knowledgebase** — public search includes an AI-synthesized answer (DeepSeek) drawn only from the matching articles' content, when a `DEEPSEEK_API_KEY` is configured.

## Staff / Security

- **Staff / Roles** — granular permission matrix; every admin controller checks a specific permission constant (see `core/Staff/PermissionRegistry.php`) before allowing an action.
- **BruteGuard** (Admin → BruteGuard) — IP/account lockout on repeated failed logins, with a GeoIP-aware allow/deny list.
- Session cookies are `HttpOnly` + `SameSite=Lax`; every response carries a locked-down CSP (`script-src 'self'`, no inline scripts anywhere in the app) plus the standard `X-Frame-Options`/`X-Content-Type-Options`/`Referrer-Policy` headers.

## Reports & Affiliates

- **Reports** — revenue/order/ticket dashboards.
- **AI Insights widget** — the dashboard now includes an **AI Insights** card that summarizes income, new clients, pending orders, overdue totals, open tickets, and renewals in plain language, generated by the configured AI provider. It runs on the shared AI key (**Admin → AI Settings**); when no key is configured (or the provider is unreachable) it falls back to showing the raw figures. The summary is cached hourly, so refreshes stay fast and cheap.
- **Client upgrades** — clients can switch to another plan in the same product group from their service page (**⇅ Upgrade / Downgrade**). Proration mode is chosen at submit (switch now / full credit / prorata); the difference is charged or credited automatically. The same proration engine backs admin-led upgrades.
- **Affiliates** — referral tracking + commission accrual on paid invoices; payout requests go through an admin approval step.

## Reseller programme

Three screens, all under **Admin → Resellers** (Marketing group):

- **Resellers** (`/admin/resellers`) — the discount resellers get off list price (services and domains,
  clamped to 0–100), and the API keys issued to them. A reseller key is created **disabled** and is only
  switched on once the reseller submits the domain they sell from, so a key that never completes that
  step cannot authenticate at all. Authentication is a PAIR — every call sends
  `Authorization: Bearer {API Key}.{Secret Key}`. The Secret Key is revealed exactly once, when the
  key is created or rotated, and only its hash is stored: support cannot re-display it. A reseller
  who has lost theirs (or wants a fresh pair any time) clicks Regenerate in the Reseller Area: the old
  pair dies the instant the new one is issued, and an already-ACTIVE key stays active for its verified
  domain — the reseller just swaps the two values in their integration. A key that never passed the
  domain gate stays disabled after regeneration. The Reseller Area's credentials table and the docs page both
  name the Secret Key and explain this, so a vendor integrating the API is never left looking for a
  field that does not re-appear. The API documentation (`/client/reseller/docs`) is **public** — a
  prospective reseller can read the whole surface before signing up — but the key itself is printed
  there only for a signed-in reseller whose account has been approved; everyone else (guests, and
  signed-in resellers still awaiting their domain approval) sees the docs without it. The base URL and
  every curl example on that page use the portal's own full domain, so examples can be copy-pasted
  straight into a terminal. The page is linked from the main menu ("API") and the site footer
  ("API Docs") for quick access, in BOTH website designs — the classic chrome
  and the premium storefront chrome (Website design), desktop and mobile menus
  alike. Reseller stores never show the link: the platform's API is not theirs
  to advertise. The API itself is rate-limited — 429 with a Retry-After header
  once a source IP passes 300 requests a minute — and its responses are
  sanitized: password hashes, two-factor secrets, recovery codes, security-PIN
  hashes and hosting account passwords are stripped before anything leaves
  through /api, so a leaked API key can never be traded for credential data.
- **Store Cost Billing** (`/admin/resellers/billing`) — what the stores owe us, and how it is billed.
  A customer buying at a store pays **us** at retail; the order records what it cost us (catalogue price
  less the reseller discount) and that is what we invoice the reseller for, as an ordinary invoice on
  their own client account. One invoice per store per closed calendar month. Totals are shown **per
  currency** and never added across currencies. "Bill now" is safe to press twice — each order carries
  the id of the invoice that billed it, so a second press raises nothing.
- **Reseller payout destinations** — a store chooses where its money is sent from its own account page:
  a **bank transfer**, **crypto — USDT (TRC-20)** (a TRON wallet address, validated for shape before it
  is stored), or a **Bybit account** (UID or account email). Crypto and Bybit let resellers operate from
  anywhere in the world. **Crypto and Bybit payouts are always denominated in USD**: whatever currency a
  reseller's account displays (naira included), the request converts their balance to USD at the rate
  locked the moment they asked, the payout row records USD, and the frozen queue wording says "to be
  paid in USDT (USD)" or "to be paid in USD" — so the admin settles it in USD without doing any
  conversion math. Bank payouts keep the reseller's own currency and rate, as before. A reseller can
  switch their display currency freely: local figures re-render, the USD payout figure does not move.
  Saving new details clears any earlier verification, exactly as with bank details.
- **Per-store page** (`/admin/resellers/{clientId}/store`) — branding, the custom domain and the
  go-live checklist, the store's markup and price overrides, and the store's status. Suspending a store
  makes its domain return **503** rather than showing our shop at our prices.

### Making a store live on its own domain

1. The reseller claims the domain and proves control with a **TXT** record at
   `_codevault-verify.<domain>` containing `codevault-store-verify=<token>`, or by pointing the domain
   at the platform host. The nightly `reseller-domain-verification` job picks this up on its own;
   **Verify domain now** does it on demand.
2. **On the server** — this application cannot do any of it, and **DNS alone is not enough**:
   1. **Add the domain to the web server** so the server answers for that hostname. cPanel →
      *Domains → Create A New Domain*, with the **same document root** as the platform's own
      domain. Skip this and a request for the domain never reaches the application at all —
      the server serves its default site instead, which reads to everyone as "the domain does
      not work".
   2. **Point the domain's DNS here** — an `A` record to the server IP, or a `CNAME`.
   3. **Issue a TLS certificate** — cPanel → *SSL/TLS Status → Run AutoSSL*. If the domain is
      behind Cloudflare, set the record to **DNS only (grey cloud)** while AutoSSL runs, or the
      proxy answers the challenge and issuance fails.

   Until all three are done the store is reachable only at `{slug}.{platform host}`.
   Full walkthrough, with a diagnostic for each failure and a reseller-facing version:
   [`RESELLER_DOMAIN_SETUP.md`](RESELLER_DOMAIN_SETUP.md).
3. A custom domain is only ever served once it is verified — that test is in the SQL, so no code path
   can serve an unverified domain. The check is **never** re-run against a verified store, so a resolver
   outage cannot black out a live storefront.
4. If a provider cannot serve the TXT record, an admin can force the verification from the store page.
   It is recorded as **manual** and shown as such, never as a DNS proof; a later real proof replaces it.
   Removing a verification keeps the domain claimed, so it stays reserved to that store.
