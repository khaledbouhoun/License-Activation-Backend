# Cloudflare tunnels

The admin desktop app can give a client PC a public address (for example
`https://shop.example.com`) without opening ports on the client's router.
The backend creates a **remotely managed Cloudflare Tunnel** for the client,
publishes one or more hostnames on it, and gives the admin the one-line
command to install `cloudflared` as a Windows service on the client PC.

The Cloudflare API token lives only in the backend `.env`. The desktop app
never sees it. Tunnel tokens are not stored in the database: the backend asks
Cloudflare for the token each time the install command is shown.

## Setup

1. In the Cloudflare dashboard, create an API token (My Profile › API Tokens ›
   Create Token › Custom token) with these permissions:
   - Account › Cloudflare Tunnel › Edit
   - Zone › DNS › Edit
   - Zone › Zone › Read

   Limit "Zone Resources" to the domains you will use for client addresses.
2. Add to the backend `.env` (never commit it):

   ```
   CLOUDFLARE_API_TOKEN=...
   CLOUDFLARE_ACCOUNT_ID=...   # dashboard › any domain › Overview › Account ID
   ```
3. Run the migration that creates `cloudflare_tunnels` and
   `cloudflare_tunnel_routes`. It only adds new tables and touches no licence data:

   ```
   php artisan migrate --force
   ```
4. `php artisan config:cache` if config caching is used.

Without these variables the licence API works as before. The Cloudflare admin
endpoints answer 503 "Cloudflare is not configured".

## Data model

- `cloudflare_tunnels`: one row per tunnel. Columns: `client_id` (a client
  with tunnels cannot be deleted), optional `application_id`, Cloudflare's
  `cf_tunnel_id`, a unique `name`, and the last known `status`.
- `cloudflare_tunnel_routes`: the public hostnames of a tunnel (many per
  tunnel). Each row holds `hostname` (unique), `zone_id`/`zone_name`, the
  local `service_url` on the client PC, and the id of the DNS record we created.

## Admin API

All endpoints need the `X-Desktop-App-Key` header.

| Method | Path | What it does |
|---|---|---|
| GET | `/api/cloudflare/zones` | Domains in the account (cached 10 min) |
| GET | `/api/cloudflare/tunnels?client_id=&refresh=1` | List, with fresh status from Cloudflare |
| POST | `/api/cloudflare/tunnels` | `{client_id, application_id?, name}` creates the tunnel |
| GET | `/api/cloudflare/tunnels/{id}` | Details, status and active connections |
| GET | `/api/cloudflare/tunnels/{id}/install` | Download link and `cloudflared.exe service install <token>` (not cached) |
| DELETE | `/api/cloudflare/tunnels/{id}` | Deletes our DNS records, then the tunnel |
| POST | `/api/cloudflare/tunnels/{id}/routes` | `{subdomain, zone_id, service_url}` adds a hostname |
| PUT | `/api/cloudflare/tunnels/{id}/routes/{route}` | Changes a hostname |
| DELETE | `/api/cloudflare/tunnels/{id}/routes/{route}` | Removes a hostname and its DNS record |

`service_url` must look like `http://localhost:8080` or
`https://192.168.1.10:8443`: http or https, a host, an optional port, no
credentials and no path.

## Safety rules the code follows

- The tunnel ingress always ends with the catch-all `http_status:404` rule, so
  only the listed hostnames reach the client PC.
- A hostname is refused if it is already used by another route or if a DNS
  record with that name already exists in the zone. Existing records are never
  overwritten.
- On delete, a DNS record is removed only if it still points to this tunnel
  (`<tunnel-id>.cfargotunnel.com`). Other Cloudflare resources are never touched.
- If saving to the database fails right after Cloudflare created the tunnel,
  the new tunnel is deleted again so nothing is left orphaned.
- Error messages from Cloudflare are passed on, but the API token never is.

## Installing on the client PC

In the desktop app open the tunnel, press **Get install command**, then on the
client PC:

1. Download `cloudflared-windows-amd64.exe`, rename it to `cloudflared.exe`
   and put it in a folder such as `C:\cloudflared`.
2. Open Command Prompt **as administrator** in that folder.
3. Paste the command and press Enter. The tunnel now runs as a Windows service
   and starts with the PC.
4. The status in the desktop app turns **Healthy** within a few seconds.

To remove it from the PC: `cloudflared.exe service uninstall`.

The install command contains the tunnel token. Treat it like a password.
