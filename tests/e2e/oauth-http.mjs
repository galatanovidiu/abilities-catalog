/**
 * OAuth over real HTTP against a local wp-env site: discovery, dynamic registration,
 * WordPress login, consent, tokens, bearer access on MCP and core REST routes, rotation,
 * reuse revocation and the profile Revoke button. Credentials are never printed.
 */
import assert from 'node:assert/strict';
import { createHash, randomBytes } from 'node:crypto';

const origin = process.env.WP_BASE_URL || 'http://localhost:8890';
const username = process.env.WP_LOGIN_USERNAME || 'admin';
const password = process.env.WP_LOGIN_PASSWORD || 'password';
const searchUrl = `${origin}/wp-json/abilities-catalog/v1/mcp-search`;
const curatedUrl = `${origin}/wp-json/abilities-catalog/v1/mcp`;
const callback = 'http://127.0.0.1:45329/callback';
const cookies = new Map();
let assertions = 0;

const check = (condition, message) => { assert.ok(condition, message); assertions++; };
const decode = value => value.replaceAll('&amp;', '&').replaceAll('&#038;', '&').replaceAll('&#039;', "'").replaceAll('&quot;', '"').replaceAll('&lt;', '<').replaceAll('&gt;', '>');
const verifier = () => randomBytes(40).toString('base64url');
const challenge = value => createHash('sha256').update(value).digest('base64url');
const json = body => ({ method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream' }, body: JSON.stringify(body) });
const form = body => ({ method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(body) });

async function request(url, options = {}, browser = false) {
  const headers = { ...(browser ? { Cookie: [...cookies].map(([key, value]) => `${key}=${value}`).join('; ') } : {}), ...options.headers };
  const response = await fetch(url, { ...options, redirect: 'manual', headers });
  if (browser) {
    for (const cookie of response.headers.getSetCookie()) {
      const part = cookie.split(';')[0];
      const at = part.indexOf('=');
      cookies.set(part.slice(0, at), part.slice(at + 1));
    }
  }
  return response;
}

function hiddenFields(html) {
  const fields = {};
  for (const match of html.matchAll(/<input type="hidden"(?: id="[^"]*")? name="([^"]+)" value="([^"]*)"/g)) fields[match[1]] = decode(match[2]);
  return fields;
}

// The fields a browser would submit with the profile form, in any attribute order.
function profileFields(html) {
  const formHtml = html.slice(html.indexOf('id="your-profile"'), html.indexOf('</form>', html.indexOf('id="your-profile"')));
  const fields = {};
  for (const [tag] of formHtml.matchAll(/<input\b[^>]*>/g)) {
    const attr = name => tag.match(new RegExp(`\\s${name}="([^"]*)"`))?.[1];
    const type = attr('type') || 'text';
    const name = attr('name');
    if (!name || ['submit', 'button', 'password'].includes(type) || (['checkbox', 'radio'].includes(type) && !/\schecked/.test(tag))) continue;
    fields[name] = decode(attr('value') || '');
  }
  return fields;
}

// The first Revoke link on a profile page.
function revokeLink(html) {
  const href = html.match(/<a class="button" href="([^"]*admin-post\.php[^"]*)">Revoke<\/a>/)?.[1];
  return href ? decode(href) : null;
}

const initialize = { jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-11-25', capabilities: {}, clientInfo: { name: 'OAuth HTTP harness', version: '1' } } };

async function mcp(url, access, body = initialize, session = null) {
  const options = json(body);
  options.headers.Authorization = `Bearer ${access}`;
  options.headers['MCP-Protocol-Version'] = '2025-11-25';
  if (session) options.headers['Mcp-Session-Id'] = session;
  const response = await request(url, options);
  return { status: response.status, headers: response.headers, body: response.status === 200 ? await response.json() : null };
}

// Discovery starts from a 401 on whichever MCP route the client was given.
let response = await request(searchUrl, json(initialize));
check(response.status === 401, 'anonymous MCP request is refused');
const challengeHeader = response.headers.get('www-authenticate') || '';
const metadataUrl = challengeHeader.match(/resource_metadata="([^"]+)"/)?.[1];
check(metadataUrl === `${origin}/.well-known/oauth-protected-resource/wp-json/abilities-catalog/v1/mcp-search`, 'challenge names the requested route\'s metadata');
check(challengeHeader.includes('scope="general"'), 'challenge carries the general scope');

response = await request(curatedUrl, json(initialize));
check(response.headers.get('www-authenticate')?.includes('/.well-known/oauth-protected-resource/wp-json/abilities-catalog/v1/mcp"'), 'another adapter route gets its own metadata link');

response = await request(metadataUrl);
check(response.status === 200, 'protected resource metadata is served');
const protectedResource = await response.json();
check(protectedResource.resource === searchUrl, 'metadata names the exact URL the client used');
const issuer = protectedResource.authorization_servers[0];
check(issuer === `${origin}/abilities-catalog/oauth`, 'issuer');

response = await request(`${origin}/.well-known/oauth-authorization-server/abilities-catalog/oauth`);
check(response.status === 200, 'authorization server metadata is served');
const metadata = await response.json();
check(metadata.issuer === issuer, 'metadata issuer matches its URL');
check(JSON.stringify(metadata.token_endpoint_auth_methods_supported) === '["none"]', 'public clients only');
check(JSON.stringify(metadata.code_challenge_methods_supported) === '["S256"]', 'PKCE S256 only');
check(metadata.authorization_response_iss_parameter_supported === true, 'iss in the authorization response');

async function register(method = 'none') {
  const registered = await request(metadata.registration_endpoint, json({ client_name: 'OAuth HTTP harness', redirect_uris: ['http://127.0.0.1:1/callback'], token_endpoint_auth_method: method }));
  check(registered.status === 201, `dynamic registration (${method})`);
  const client = await registered.json();
  check(client.token_endpoint_auth_method === 'none' && !client.client_secret, 'registered as a public client');
  return client.client_id;
}

// Log in through the ordinary WordPress form.
await request(`${origin}/wp-login.php`, {}, true);
response = await request(`${origin}/wp-login.php`, form({ log: username, pwd: password, 'wp-submit': 'Log In', testcookie: '1', redirect_to: `${origin}/wp-admin/` }), true);
check(response.status === 302 && [...cookies.keys()].some(key => key.startsWith('wordpress_logged_in_')), 'WordPress login');

async function consent(clientId, proof, state) {
  const url = new URL(metadata.authorization_endpoint);
  url.search = new URLSearchParams({ response_type: 'code', client_id: clientId, redirect_uri: callback, code_challenge: challenge(proof), code_challenge_method: 'S256', state, resource: searchUrl, scope: 'general offline_access' });
  let page = await request(url, {}, true);
  check(page.status === 302 && page.headers.get('location').startsWith(`${origin}/wp-admin/admin.php?page=abilities-catalog-oauth-authorize&`), 'authorization endpoint forwards to the consent screen');
  page = await request(page.headers.get('location'), {}, true);
  check(page.status === 200, 'consent screen');
  const html = await page.text();
  check(html.includes('Connect OAuth HTTP harness?'), 'consent names the app');
  return hiddenFields(html);
}

async function decide(fields, decision) {
  const decided = await request(`${origin}/wp-admin/admin.php?page=abilities-catalog-oauth-authorize`, form({ ...fields, [decision]: '1' }), true);
  check(decided.status === 303, `${decision} redirects to the app`);
  return new URL(decided.headers.get('location'));
}

async function authorize(clientId) {
  const proof = verifier();
  const state = randomBytes(8).toString('hex');
  const back = await decide(await consent(clientId, proof, state), 'approve');
  check(back.origin + back.pathname === callback && back.searchParams.get('state') === state && back.searchParams.get('iss') === issuer, 'callback carries state and iss');
  return { code: back.searchParams.get('code'), code_verifier: proof };
}

async function token(clientId, params) {
  const issued = await request(metadata.token_endpoint, form({ client_id: clientId, ...params }));
  check(issued.headers.get('cache-control')?.includes('no-store'), 'token responses are not cacheable');
  return { status: issued.status, body: await issued.json() };
}

const started = [];
try {
  // Deny.
  const denyClient = await register();
  const denied = await decide(await consent(denyClient, verifier(), 'deny-state'), 'deny');
  check(denied.searchParams.get('error') === 'access_denied' && denied.searchParams.get('state') === 'deny-state', 'deny returns access_denied');

  // Approve, redeem, and use the token on MCP and core REST routes.
  const client = await register('client_secret_basic');
  started.push(client);
  const grant = await authorize(client);
  const wrong = await token(client, { grant_type: 'authorization_code', code: grant.code, code_verifier: verifier() });
  check(wrong.status === 400 && wrong.body.error === 'invalid_grant', 'wrong PKCE verifier is refused');
  const pair = await token(client, { grant_type: 'authorization_code', ...grant, redirect_uri: callback, resource: searchUrl });
  check(pair.status === 200 && pair.body.token_type === 'Bearer' && pair.body.expires_in === 3600, 'code exchange after a wrong verifier still works');

  let result = await mcp(searchUrl, pair.body.access_token);
  check(result.status === 200 && !result.body.error, 'search server initialize with a bearer token');
  const session = result.headers.get('mcp-session-id');
  result = await mcp(searchUrl, pair.body.access_token, { jsonrpc: '2.0', id: 2, method: 'tools/call', params: { name: 'execute-ability', arguments: { name: 'og-users/get-current-user', input: {} } } }, session);
  const user = result.body?.result?.structuredContent || JSON.parse(result.body?.result?.content?.find(item => item.type === 'text')?.text || '{}');
  check(user.slug === username, 'abilities run as the approving user');
  result = await mcp(curatedUrl, pair.body.access_token);
  check(result.status === 200, 'the same token works on another adapter route');
  response = await request(`${origin}/wp-json/wp/v2/users/me`, { headers: { Authorization: `Bearer ${pair.body.access_token}` } });
  check(response.status === 200 && (await response.json()).slug === username, 'the same token works on core REST routes');

  // A redeemed code coming back means theft: the connection is revoked.
  const replay = await token(client, { grant_type: 'authorization_code', ...grant });
  check(replay.status === 400, 'code replay is refused');
  result = await mcp(searchUrl, pair.body.access_token);
  check(result.status === 401 && result.headers.get('www-authenticate').includes('error="invalid_token"'), 'code replay revokes the connection');

  // Refresh rotation and reuse.
  const pair2 = await token(client, { grant_type: 'authorization_code', ...await authorize(client) });
  const rotated = await token(client, { grant_type: 'refresh_token', refresh_token: pair2.body.refresh_token });
  check(rotated.status === 200 && rotated.body.refresh_token !== pair2.body.refresh_token, 'refresh rotates the refresh token');
  check((await mcp(searchUrl, pair2.body.access_token)).status === 200, 'the previous access token survives a refresh');
  const reused = await token(client, { grant_type: 'refresh_token', refresh_token: pair2.body.refresh_token });
  check(reused.status === 400 && reused.body.error === 'invalid_grant', 'a rotated refresh token is refused');
  check((await mcp(searchUrl, rotated.body.access_token)).status === 401, 'refresh reuse revokes the connection');

  // Concurrent use of one refresh token: one winner, and the connection is revoked.
  const pair3 = await token(client, { grant_type: 'authorization_code', ...await authorize(client) });
  const race = await Promise.all([1, 2].map(() => token(client, { grant_type: 'refresh_token', refresh_token: pair3.body.refresh_token })));
  check(race.filter(item => item.status === 200).length <= 1, 'at most one concurrent refresh wins');

  // Revoke from the profile.
  const pair4 = await token(client, { grant_type: 'authorization_code', ...await authorize(client) });
  check((await mcp(searchUrl, pair4.body.access_token)).status === 200, 'connection to revoke works');
  let profile = await (await request(`${origin}/wp-admin/profile.php`, {}, true)).text();
  check(!!revokeLink(profile) && profile.includes('MCP connections'), 'profile lists the connection');
  // Saving the profile, as pressing Enter in a field does, must not revoke anything.
  response = await request(`${origin}/wp-admin/profile.php`, form({ ...profileFields(profile), submit: 'Update Profile' }), true);
  check(response.status === 302, `profile form submits (HTTP ${response.status})`);
  check((await mcp(searchUrl, pair4.body.access_token)).status === 200, 'saving the profile keeps the connection');
  profile = await (await request(`${origin}/wp-admin/profile.php`, {}, true)).text();
  response = await request(revokeLink(profile), {}, true);
  check(response.status === 302 && response.headers.get('location').endsWith('profile.php#abilities-catalog-oauth'), `Revoke returns to the profile (HTTP ${response.status})`);
  check((await mcp(searchUrl, pair4.body.access_token)).status === 401, 'profile Revoke disconnects the app');
} finally {
  // Revoke whatever this run left connected.
  let leftover = revokeLink(await (await request(`${origin}/wp-admin/profile.php`, {}, true)).text());
  while (leftover) {
    await request(leftover, {}, true);
    const next = revokeLink(await (await request(`${origin}/wp-admin/profile.php`, {}, true)).text());
    leftover = next === leftover ? null : next;
  }
}

console.log(`OAuth HTTP harness passed: ${assertions} assertions.`);
