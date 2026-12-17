# REST API v1

Base URL: `https://<domain>/api/v1` · JSON in/out · requires the **REST API** module on the organization's plan.

**Auth:** create a key in *API Keys* (shown once). Send `Authorization: Bearer nx_…`.
Requests run as the key's owner: their role permissions and data scope apply. Limit: 120 requests/minute/key.
Records of other organizations return `404`.

| Method | Path | Permission | Notes |
|---|---|---|---|
| GET | `/me` | — | key owner, organization name |
| GET | `/reference` | — | statuses, sources, pipelines + stages, users, products, custom fields |
| GET | `/leads` | leads.view | `status_id, source_id, owner_id, q, updated_since, page, per_page (≤100)` |
| POST | `/leads` | leads.create | auto-assigned by rules if no `owner_id`; `?dedupe=1` → `409` with existing id |
| GET | `/leads/{id}` | leads.view | |
| PUT/POST | `/leads/{id}` | leads.edit | partial update; status/owner changes trigger automations |
| DELETE | `/leads/{id}` | leads.delete | soft delete |
| POST | `/leads/{id}/notes` | leads.edit | `{ "body": "…" }` |
| GET/POST | `/contacts`, GET `/contacts/{id}` | contacts.* | |
| GET/POST | `/deals`, GET/PUT `/deals/{id}` | deals.* | stage moves set probability / won / lost |
| GET/POST | `/tasks` | tasks.* | |

List responses: `{ "data": [...], "meta": { "page": 1, "per_page": 25, "total": 130 } }`.
Errors: `{ "message": "...", "errors": { "field": "..." } }` with 401/403/404/409/422/429.

```bash
curl -X POST https://crm.example.com/api/v1/leads \
  -H "Authorization: Bearer nx_xxx" -H "Content-Type: application/json" \
  -d '{"full_name":"Jane Doe","email":"jane@example.com","phone":"+15550100","custom":{"budget":50000}}'
```

## Website lead form
*Settings → Web form* provides an embeddable HTML form posting to `https://<domain>/f/<key>` (honeypot,
rate-limited, consent checkbox, UTM capture, optional redirect to your own domain).
