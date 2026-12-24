# Card payments: the sandbox test, start to end

Run this once the Freemius account and its sandbox exist (owner steps 6 and I in the owner's checklist), before card
payments are opened to anyone. It proves on the real server, with Freemius's test cards, that a purchase switches the
plan on, that a cancel, an expiry and a refund switch it off, and that an unsigned or replayed event changes nothing.
Docs: docs/ADMIN_GUIDE.md, "Card payments (Freemius)". Code: `App\Services\CardPayments`, and the automated tests in
web/tests/Feature/CardPayments (FreemiusReplayTest replays whole Freemius bodies the same way).

- **Owner** marks a step only the owner does: keys, money, opening payments to customers.
- **Deployer** runs the server checks: `php artisan tinker` lines, in the deployed web folder on the server
  (web/DEPLOY.md). They only read.
- **Tester** is anyone with a browser. Use a test account made for this, for example `<tester>+card1@<domain>`, never a
  customer's or the owner's own account. Each purchase below needs its own test account (card1, card2, card3).
- Placeholders: `<server>` (the console), `<tester email>`, `<Pro plan ID>` (the digits Freemius shows for the sandbox
  Pro plan).

## 0. Set up (once)

| Who | What | Done when |
|---|---|---|
| **Owner** | In the Freemius sandbox product: a **Pro** plan, US$ 12 a month, US$ 108 a year, **no free trial**; no Business plan | The Pro plan ID is sent to the team |
| **Owner** | Admin → API Credentials → Freemius: **Product ID**, **Public key**, **Secret key** of the sandbox product (typed by the owner, never pasted in chat) | The page says card payments are set up |
| Deployer | Admin → Plans → Card payments: Pro's **Freemius plan ID** = `<Pro plan ID>`, **Test mode (Freemius sandbox)** on, **Save** | Saved |
| **Owner** | Freemius dashboard → Webhooks: add the address from API Credentials → Webhook URLs, "Freemius webhook (card payments)" (`https://<server>/api/webhooks/freemius`), with the eleven events listed in ADMIN_GUIDE step 4 | Freemius shows the webhook active |
| **Owner** | Freemius checkout settings: the return address from API Credentials, "Freemius return address after checkout" | Saved |
| Deployer | Admin → Interface flags → **card_payments**: opt in the test accounts only. Everyone else stays off | Only the test accounts are listed |

The starting point (expect `0` and `[]` on a server that never took a card payment):

```
php artisan tinker --execute='dump(App\Models\FreemiusLicense::query()->count(), App\Models\WebhookEvent::query()->where("provider", "freemius")->latest("id")->limit(5)->get(["idempotency_key", "status", "error", "created_at"])->toArray());'
```

The test account's plan, used after each step below (put the step's test account in `<tester email>`):

```
php artisan tinker --execute='$u = App\Models\User::query()->where("email", "<tester email>")->firstOrFail(); $w = App\Models\Workspace::query()->findOrFail($u->current_workspace_id); $l = App\Models\FreemiusLicense::query()->where("user_id", $u->id)->latest("id")->first(); dump(["plan" => App\Models\Plan::query()->whereKey($w->plan_id)->value("key"), "plan_ends" => $w->plan_expires_at?->toDateTimeString(), "license" => $l?->only(["fs_license_id", "plan_key", "expiration", "is_cancelled", "sandbox", "ended_at", "last_payment_id", "last_payment_gross"])]);'
```

## 1. Buy: the plan goes on

Tester, signed in as `<tester>+card1`:
1. Settings → Plan & billing → ask for **Pro** → **Pay for Pro** → **Pay by card**.
2. Freemius's checkout opens with the account's email filled in and locked, the price in US dollars. Pay with the test
   card the sandbox checkout offers.
3. Back on **Payment received**, which turns into **You're on Pro** within a few seconds.

| Check | Expected |
|---|---|
| The plan line above | `plan` `pro`; `plan_ends` = the license's `expiration` + 24 hours; `license.sandbox` `true`; `license.is_cancelled` `false` |
| A few seconds later | `last_payment_id` set and `last_payment_gross` `12` (payment.created) |
| Webhook events (starting-point line) | `processed` for license.created and payment.created; `error` empty |
| Admin → Upgrade requests | The request **Approved**, "by Card payment (Freemius)" in the activity log |

## 2. Receipt and notices

| Check | Expected |
|---|---|
| The tester's inbox | Freemius's receipt (sent by Freemius, in US dollars), and our email "You are on Pro now" |
| The tester's bell | The same news as the email |
| Settings → Plan & billing | Pro, until the date above |

## 3. Cancel: the plan stays until its end

**Owner** (or the tester, from the link in Freemius's receipt): cancel the subscription's renewal in the sandbox.

| Check | Expected |
|---|---|
| The plan line | `plan` still `pro`, `plan_ends` unchanged; `license.is_cancelled` `true` |
| Bell and email | Nothing new for the tester (a cancelled renewal changes nothing until the end) |

## 4. Plan off: the license ends

**Owner**, in the sandbox dashboard: set that license's expiration to a time in the past (or delete the license).
Freemius sends license.expired (or license.deleted).

| Check | Expected |
|---|---|
| The plan line | `plan` back to the free plan, `plan_ends` empty; `license.ended_at` set |
| Settings → Plan & billing | The free plan; the tester can ask for Pro again |

## 5. Refunds

Full refund, with `<tester>+card2`: buy as in step 1, then the **Owner** refunds the whole payment in the sandbox
dashboard.

| Check | Expected |
|---|---|
| The plan line | Free plan at once, `license.ended_at` set |
| Staff bell and email | "Card payment refunded: …", saying the card plan ended now |

Partial refund, with `<tester>+card3`: buy, then the **Owner** refunds US$ 5 of it.

| Check | Expected |
|---|---|
| The plan line | Still `pro`, same end |
| Staff bell and email | "Card payment refunded: …", saying it was a partial refund and the plan is unchanged |

If a full refund only says "It could not be told whether the refund was full", the refund event's amount did not match.
End the plan by hand on the customer's page, and send that event's body to the card lane (step 7).

## 6. Refused: unsigned, wrong signature, replayed

From any computer (these send no secret):

```
curl -s -o /dev/null -w '%{http_code}\n' -X POST https://<server>/api/webhooks/freemius -H 'Content-Type: application/json' -d '{"id":"1","type":"license.created","created":"2027-01-01 00:00:00"}'
curl -s -o /dev/null -w '%{http_code}\n' -X POST https://<server>/api/webhooks/freemius -H 'Content-Type: application/json' -H 'x-signature: 0000' -d '{"id":"1","type":"license.created","created":"2027-01-01 00:00:00"}'
```

Both print `401`. Nothing is stored: the starting-point line shows no new event.

Replayed: if the Freemius dashboard offers **Resend** on a delivered event, resend step 1's license.created. Its delivery
log shows `200` with `"duplicate": true`, and the plan line does not change. Without Resend, the automated test covers
it (FreemiusReplayTest: "refuses a replayed, changed, unsigned or re-encoded event").

## 7. Keep the real events

In the Freemius dashboard (Webhooks → Events, or the event's page), copy the JSON body of each event from steps 1 to 5:
license.created, payment.created, license.cancelled, license.expired or license.deleted, payment.refund (full and
partial). Send them to the card lane. They become the fixtures in web/tests/Fixtures/freemius, with only the ids and
emails changed to the made-up ones. Note three things the docs do not settle:

- `environment` on the license and the payment (expected `1` in the sandbox, `0` in production);
- a refund's `gross`: negative, or positive with `type` `refund` (both are handled);
- whether license.deleted carries the license object, or only `data.license_id` (both are handled).

## 8. Clean up, before customers

| Who | What |
|---|---|
| **Owner** | Cancel or refund what is left of the test subscriptions in the sandbox |
| Deployer | Admin → Plans → Card payments: **Test mode** off, **Save** (the time is noted; for 30 days a payment Freemius doesn't mark as live waits for staff) |
| **Owner** | The live product's keys in API Credentials and the live Pro plan ID, when going live (the sandbox keys stop working) |
| Deployer | Interface flags → card_payments: remove the test accounts. **Everyone** only when the owner says so |

Post on the board: each step's result, and the bodies from step 7.
