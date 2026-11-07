---
status: accepted
date: 2026-11-07
---

# MCP OAuth keeps its own connection store, not Application Passwords

Each approved OAuth connection is stored as its own user meta row, keyed per site. We do not back connections with core Application Passwords, which is what WordPress/mcp-adapter issue #436 and PR #437 propose. The deciding requirement is short-lived access tokens (1 hour, filterable) with rotating refresh tokens (30 days). An Application Password cannot hold that state safely, so the token logic would have to be ours either way.

## Requirements this decision serves

- OAuth only authenticates. The token acts as the WordPress user, and the user's capabilities decide everything. There are no OAuth scopes and no per-connection permissions.
- A token works on the whole REST API of the site, not on one fixed MCP route. Any MCP server built on mcp-adapter must work, whatever its route.
- Access tokens expire after 1 hour (filterable). Refresh tokens last 30 days.
- Refresh tokens rotate on every use, and reuse of an old one revokes the connection. OAuth 2.1 requires this, or sender-constrained tokens, for public clients. Every MCP client is a public client, and none supports sender-constrained tokens.
- PHP 7.4 and plain WordPress APIs, so the code can move to core.

## Why not Application Passwords

1. **The token logic would be ours anyway.** An Application Password is a permanent, reusable password. Expiry, refresh and rotation do not exist in it. At most it could be the connection record that our tokens point to.
2. **It cannot safely be that record.** Core stores all of a user's Application Passwords in one serialized meta value (`_application_passwords`) and rewrites the whole value with `update_user_meta()`, without locking. That happens on create, rename and delete, and on `record_application_password_usage()` (at most once a day per password). Rotation has to detect a reused refresh token with a compare-and-swap. With one shared value, two of the same user's clients refreshing at once, or core recording usage, would collide. A collision looks like reuse and would delete a healthy connection. Otherwise a lost write would undo a rotation. One row per connection avoids both.
3. **They can be switched off.** `wp_is_application_passwords_available` is a common target for security plugins and hosts. Turning it off would silently disable OAuth too.
4. **They are network-wide on multisite.** An Application Password belongs to the network user and authenticates on every site. Our rows are keyed per site, so a connection approved on site A is refused on site B. #437 lists this as an open question.
5. **An Application Password embedded in the token is a reusable credential.** #437's access token carries the raw password and must block it from Basic auth. Our tokens carry only a random secret whose hash we store, and nothing usable elsewhere.

## What we gave up

- Core's Application Passwords screen, which already shows each connection, when it was last used, and a revoke button. We build a small connections list on the profile screen instead, about 100 lines.
- Alignment with the only design proposed upstream so far. If mcp-adapter or core settles on Application Passwords, this decision has to be revisited, and the reasons above are the case to make there.

## Comparison with the upstream proposal

Snapshot: issue #436 (opened 2026-11-03) and PR #437 at head `593a0ed` (updated 2026-11-04, no maintainer review yet).

| | mcp-adapter #436 / #437 | This plugin |
|---|---|---|
| Connection record | One Application Password per connection, `app_id` = client ID, at most 5 per user per client | One user meta row per connection, keyed per site |
| Access token | Encodes user, password UUID and the raw password; checked against core's hash | Signed token carrying a random secret; only its hash is stored |
| Expiry | Never expires (listed as an open question) | 1 hour, filterable |
| Refresh | None. "Next step 2" plans ~1 hour access tokens with rotated refresh tokens and reuse detection, format undecided, "probably uses the Secrets API" | 30-day refresh tokens, rotated on every use, reuse revokes the connection |
| Where a token works | Every REST route, like Application Passwords | Every REST route of the approving site |
| Multisite | Works on every site in the network (open question) | Only on the site where it was approved |
| Revocation | Delete the Application Password, RFC 7009 revoke endpoint, or delete the client | Connections list on the profile screen |
| Client registration | Admin-registered clients (private post type) in v1; CIMD and DCR planned as next steps | CIMD and DCR, no admin setup |
| Scopes | None in v1; scopes or a reduced role per connection planned | None. The user's capabilities decide |
| PHP | 7.4 | 7.4 |

Shared ground: the token acts as the user with the user's capabilities, tokens work across the REST API, no scopes, discovery through the `WWW-Authenticate` challenge plus RFC 9728 and RFC 8414 metadata, PHP 7.4, no custom tables.

Note for any upstream discussion: #437's own planned next step (short-lived tokens with rotating refresh) runs into reason 2 if it keeps Application Passwords as the record.
