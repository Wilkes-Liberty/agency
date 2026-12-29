# Agency Triage

Read-only coordinator view of one Jira Service Management support queue.
Enabling the module creates no Jira writes, Drupal drafts or Security-queue
access. Later slices may store reply drafts in Drupal through the Drupal MCP
connector; this slice does not register any draft-write HTTP endpoints.

The page is a client-rendered React island on an administration route. A
Drupal proxy holds the Jira service-account credential and returns
normalized JSON. The browser never receives the token.

## Route and permission

| Item | Value |
| --- | --- |
| Dashboard | `/admin/agency/triage` |
| Queue JSON | `/admin/agency/triage/api/{workspace}/queue` |
| Request JSON | `/admin/agency/triage/api/{workspace}/request/{issue}` |
| SLA JSON | `/admin/agency/triage/api/{workspace}/sla/{issue}` |
| Permission | `view agency triage support queue` |

The permission is restricted and covers this support queue only. The
Security queue is a later slice with its own permission. User 1 still needs
the grant unless a host role already has it.

Request and SLA routes first read the configured queue and return 404 for an
issue it does not list. The check covers the first 200 queue rows, the same
rows the dashboard shows. If the queue cannot be read, the route returns that
error and does not request the issue. Limit the Jira service account to the
intended service desk as well.

All proxy routes are GET. There are no comment, transition or draft routes.

## Workspace identifier

Every queue configuration is keyed by a workspace ID so a later host can
attach more Jira sites without reshaping storage. Slice 1 serves **one**
workspace: the configured default. There is no workspace switcher and no
per-workspace credential.

The shipped default machine name is `default`. A host sets its own id in
config or `$settings` (a short lowercase name such as `ops`). Query keys on
the island include it:

- `['queue', workspaceId, deskId, queueId, filters]`
- `['request', workspaceId, issueKey]`
- `['sla', workspaceId, issueKey]`

Proxy URLs include the same id. A workspace other than the configured
default returns 404 even if extra keys exist in the config map.

## Configuration

Config object: `agency_triage.settings`.

| Key | Purpose |
| --- | --- |
| `workspace_id` | Default workspace machine name |
| `workspaces.{id}.base_url` | Jira Cloud origin, `https://example.atlassian.net` |
| `workspaces.{id}.service_desk_id` | Service desk id (digits) |
| `workspaces.{id}.queue_id` | Queue id (digits) |
| `email` | Shared Jira service-account email |
| `api_token_key` | Optional Key module key id for the API token |

The API token must **not** be stored in exported config. Supply it from
`settings.php`, the environment, or the Key module:

```php
// settings.php — secrets stay off the config export.
$settings['agency_triage'] = [
  'workspace_id' => 'default',
  'email' => getenv('AGENCY_TRIAGE_EMAIL'),
  'api_token' => getenv('AGENCY_TRIAGE_API_TOKEN'),
  'workspaces' => [
    'default' => [
      'base_url' => getenv('AGENCY_TRIAGE_BASE_URL'),
      'service_desk_id' => '1',
      'queue_id' => '1',
    ],
  ],
];
```

Environment fallbacks when the settings bag omits a value:

- `AGENCY_TRIAGE_API_TOKEN`
- `AGENCY_TRIAGE_EMAIL`
- `AGENCY_TRIAGE_BASE_URL`

If Key is installed and `api_token_key` is set, the gateway reads that key
after settings and environment. Settings always win over config.

`service_desk_id` and `queue_id` are host values. This package does not
ship a project key, desk id or queue id for any tenant.

## Frontend island

Source lives in `frontend/`. Vite writes `dist/triage.js` and
`dist/triage.css`, which this package commits so a Drupal site does not
need Node. Rebuild with:

```sh
cd modules/agency_triage/frontend
npm ci
npm test
npm run build
npm run size
```

The island is theme-agnostic: styles are scoped under `.agency-triage` and
inherit color and type from the admin page. Gin is the intended admin
theme; Claro remains supported because the island does not call Gin
internals.

Polling is 60 seconds with a 30 second stale time, refetch on window
focus, and Retry-After backoff on HTTP 429. Query results are not written
to `localStorage` or `sessionStorage`.

## Out of scope in this slice

- Security queue and its permission
- Draft replies, comments, or any Jira write
- Webhooks
- Workspace switching or per-workspace credentials
- Multi-tenant UI
