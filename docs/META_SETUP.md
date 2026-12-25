# Facebook & Instagram Lead Ads — setup and App Review

## How it works

```
Customer submits a Lead Ad form (Facebook or Instagram)
  → Meta POSTs a "leadgen" webhook to https://<domain>/webhooks/meta
  → CRM verifies X-Hub-Signature-256 (HMAC-SHA256 of raw body with the App Secret), stores the event, replies 200
  → after the response: finds every organization that connected that Page (meta_pages.page_id, is_selected)
  → for each one, GET /{leadgen_id} with THAT organization's encrypted page token (+ appsecret_proof)
  → maps fields (standard + per-form mapping to custom fields), dedupes on (organization_id, meta_lead_id)
  → creates the lead (source Facebook Ads / Instagram Ads), runs assignment rules, notifies the owner,
    fires automation triggers lead.created + lead.meta_received
  → failures retry with backoff (1, 5, 30, 120, 360, 720 min); token errors flag the page and notify org admins
Cron every 15 min: reconciliation GET /{form_id}/leads?filtering=time_created>… imports anything a webhook missed.
```

One Meta App (owned by the platform) serves all organizations. Each organization authorizes it with its
own Facebook account, so tokens and pages are never shared across organizations.

## 1. Create the Meta App
1. <https://developers.facebook.com/apps> → *Create app* → type **Business**.
2. *App settings → Basic*: App Domains = your domain; Privacy Policy URL; Terms URL; icon; category.
3. Add product **Facebook Login for Business** (or Facebook Login). In its settings add the
   **Valid OAuth Redirect URI** shown in *Super Admin → Meta App & Webhooks* (`https://<domain>/integrations/meta/callback`).
   Optionally create a *Configuration* with the permissions below and paste its ID in the CRM.
4. Copy **App ID** and **App Secret** into *Super Admin → Meta App & Webhooks* and choose a current Graph API version.

## 2. Webhooks
Add product **Webhooks** → object **Page** → *Subscribe to this object* with the callback URL and verify
token from the CRM screen → subscribe to the field **`leadgen`**. Alternatively tick *“register the leadgen
webhook with Meta now”* and save — the CRM calls `POST /{app-id}/subscriptions` for you.
Per-page subscription (`POST /{page-id}/subscribed_apps?subscribed_fields=leadgen`) happens automatically
when an organization selects a Page.

## 3. Permissions (least privilege)
| Permission | Why |
|---|---|
| `pages_show_list` | list Pages the user manages |
| `pages_read_engagement` | Page metadata needed for forms |
| `pages_manage_metadata` | subscribe the Page to the app's webhook |
| `pages_manage_ads` | read lead-generation forms |
| `leads_retrieval` | read lead data |
| `business_management` *(optional)* | Pages owned via Business Manager |
| `ads_read` *(optional)* | campaign/ad names for attribution |

## 4. App Review & go-live
1. Complete **Business Verification**.
2. Request **Advanced Access** for the permissions above. Record a screencast: CRM login → *Integrations →
   Facebook & Instagram Leads* → *Continue with Facebook* → select Page → submit a test lead with the
   [Lead Ads Testing Tool](https://developers.facebook.com/tools/lead-ads-testing) → lead appears in CRM.
   Explain that each business connects its own Pages and only its own lead data is read.
3. Until approved only app admins/developers/testers can connect; add your test users under *App roles*.
4. Switch the app to **Live**.
5. Page admins may need to allow the app under *Page settings → Lead access (CRM access)*.

## 5. For each organization
*Integrations → Facebook & Instagram Leads* → **Continue with Facebook** → choose Pages → **Save page
selection** → review forms (enable/disable, initial status, assignment rule, product, field mapping).
Use **Check health**, **Reconnect**, **Sync now** (1–90 days) and the **Sync log** as needed.

## Token lifecycle
The user token is exchanged for a ~60-day long-lived token; Page tokens obtained from it don't expire
but are invalidated by password changes, permission removal or app removal. The CRM runs `debug_token`
daily, warns admins 7 days before expiry, and flags pages on error code 190 so admins can reconnect.
All tokens are AES-256-GCM encrypted with `APP_KEY` and never logged or shown.

## WhatsApp inbound messages (Unified Inbox)
1. In the same Meta app, add the **WhatsApp** product and connect the business phone number.
2. *WhatsApp → Configuration → Webhook*: callback URL `https://<your-domain>/webhooks/whatsapp`, verify token = the
   platform's Meta webhook verify token (Super Admin → Meta settings). Subscribe to the **messages** field.
3. In each organization, save the WhatsApp integration (phone number ID + access token) under *Integrations*. Incoming
   messages are routed to the organization whose integration has that phone number ID; every request is checked against
   `X-Hub-Signature-256` with the app secret.
4. Customers can reply **STOP** to opt out of campaigns and **START** to opt back in.
