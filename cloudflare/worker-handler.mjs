import {
	deriveGudokToken,
	deriveSiteSecret,
	deriveTelegramWebhookSecret,
	getBindingKey,
	getMaxStartPayload,
	getRegistrationToken,
	getRouteAuthorization,
	getRouteKey,
	getStartPayload,
	normalizeSiteUrl,
	parseRegistrationToken,
	signRelayRequest,
} from './router.mjs';
import { drainRegisteredSites, drainSite } from './relay-drain.mjs';
import { executeProvider, executeTelegramManagement } from './providers.mjs';

const REQUEST_TIMEOUT_MS = 8500;
const MAX_REGISTRATION_BODY_BYTES = 16384;

const handler = {
	async fetch(request, env, ctx = { waitUntil() {} }) {
		const url = new URL(request.url);
		const staticRoutes = parseRoutes(env.SITE_ROUTES_JSON || '{}');

		if (request.method === 'GET' && url.pathname === '/') {
			return jsonResponse({
				ok: true,
				service: 'lead-crm-messenger-relay',
				version: '1.4.0',
				dynamic_registry: Boolean(env.ROUTE_RECORDS),
				static_sites: Object.keys(staticRoutes),
				relay: true,
			});
		}

		if (url.pathname === '/wake') {
			return wake(request, env, ctx);
		}
		if (url.pathname === '/sites/register') {
			return registerSite(request, env);
		}
		if (url.pathname === '/relay/provider-health') {
			return providerHealth(request, env);
		}
		if (url.pathname === '/telegram/webhook/configure') {
			return configureTelegramWebhook(request, url, env);
		}
		if (url.pathname === '/metrika/check') {
			return metrikaCheck(request, env);
		}
		if (url.pathname.startsWith('/gudok/')) {
			return gudokWebhook(request, url, env, staticRoutes, ctx);
		}
		if (url.pathname.startsWith('/max-api/')) {
			return proxyMaxApi(request, url);
		}
		const telegramSiteKey = getTelegramWebhookSiteKey(url.pathname);
		if (request.method !== 'POST' || (!telegramSiteKey && !['/telegram', '/max'].includes(url.pathname))) {
			return jsonResponse({ ok: false, error: 'not_found' }, 404);
		}

		const channel = url.pathname === '/max' ? 'max' : 'telegram';
		if (!(await validWebhookSecret(request, env, channel, telegramSiteKey))) {
			return jsonResponse({ ok: false, error: 'unauthorized' }, 401);
		}
		const rawBody = await request.text();
		let update;
		try {
			update = JSON.parse(rawBody);
		} catch {
			return jsonResponse({ ok: false, error: 'bad_json' }, 400);
		}

		if (channel === 'telegram') {
			const registrationToken = getRegistrationToken(update);
			if (registrationToken) {
				return registerFromGroup(update, rawBody, registrationToken, env, ctx, telegramSiteKey);
			}
		}

		const payloadSiteKey = getRouteKey(update, channel);
		if (telegramSiteKey && payloadSiteKey && telegramSiteKey !== payloadSiteKey) {
			return jsonResponse({ ok: false, error: 'site_mismatch' }, 422);
		}
		const explicitSiteKey = telegramSiteKey || payloadSiteKey;
		const bindingKey = getBindingKey(update, channel, telegramSiteKey);
		let siteKey = explicitSiteKey;
		if (!siteKey && bindingKey) {
			siteKey = await readRecord(env, bindingKey) || '';
		}
		const startPayload = channel === 'max' ? getMaxStartPayload(update) : getStartPayload(update);
		if (!siteKey && startPayload) {
			siteKey = env.DEFAULT_SITE_KEY || 'main';
		}
		const route = siteKey ? await getSiteRoute(env, siteKey, staticRoutes) : null;
		const targetUrl = targetForChannel(route, channel);
		if (!siteKey || !targetUrl) {
			return jsonResponse({ ok: true, routed: 'unrouted' });
		}
		if (bindingKey && explicitSiteKey) {
			await writeRecord(env, bindingKey, siteKey);
		}
		const upstream = await forwardUpdate(
			targetUrl,
			rawBody,
			siteKey,
			route,
			channel === 'max' ? request.headers.get('x-max-bot-api-secret') || '' : '',
			getRouteAuthorization(siteKey, env.SITE_AUTH_HEADERS_JSON)
		);
		if (route?.relay_secret) {
			ctx.waitUntil(drainSite(siteKey, env, { route }));
		}
		const response = { ok: true, routed: siteKey };
		if (env.DEBUG_UPSTREAM_STATUS === '1') {
			response.upstream_status = upstream ? upstream.status : 0;
		}
		return jsonResponse(response);
	},

	async scheduled(controller, env, ctx) {
		ctx.waitUntil(logDrain('scheduled', '*', drainRegisteredSites(env)));
	},
};

export default handler;

async function registerFromGroup(update, rawBody, token, env, ctx, telegramSiteKey = '') {
	if (!env.ROUTE_RECORDS || !env.REGISTRATION_SECRET) {
		return jsonResponse({ ok: false, error: 'registry_unavailable' }, 503);
	}
	const registration = await parseRegistrationToken(token, env.REGISTRATION_SECRET);
	const chat = update?.message?.chat || {};
	if (!registration || chat.type !== 'supergroup' || chat.id === undefined) {
		return jsonResponse({ ok: false, error: 'invalid_registration' }, 422);
	}
	const siteKey = registration.site_key;
	if (telegramSiteKey && telegramSiteKey !== siteKey) {
		return jsonResponse({ ok: false, error: 'site_mismatch' }, 422);
	}
	const groupId = String(chat.id);
	const existing = await readRecord(env, `site:${siteKey}`);
	if (existing?.telegram_group_id && String(existing.telegram_group_id) !== groupId) {
		await sendTelegramNotice(env, groupId, '❌ Этот Site key уже подключён к другой группе.', telegramSiteKey);
		return jsonResponse({ ok: false, error: 'group_conflict' }, 409);
	}
	const relaySecret = await deriveSiteSecret(env.REGISTRATION_SECRET, siteKey, registration.site_url);
	const route = {
		site_key: siteKey,
		site_url: registration.site_url,
		telegram_url: `${registration.site_url}/wp-json/lead-crm/v1/telegram`,
		max_url: `${registration.site_url}/wp-json/lead-crm/v1/max`,
		gudok_url: `${registration.site_url}/wp-json/lead-crm/v1/gudok`,
		relay_secret: relaySecret,
		telegram_group_id: groupId,
		registered_at: existing?.registered_at || new Date().toISOString(),
	};
	await writeRecord(env, `site:${siteKey}`, route);
	await writeRecord(env, getBindingKey(update, 'telegram', telegramSiteKey), siteKey);
	await addRegisteredSite(env, siteKey);
	const upstream = await forwardUpdate(route.telegram_url, rawBody, siteKey, route, '', getRouteAuthorization(siteKey, env.SITE_AUTH_HEADERS_JSON));
	await sendTelegramNotice(env, groupId, upstream?.ok ? `✅ CRM-группа подключена к сайту ${siteKey}.` : `⚠️ Сайт ${siteKey} зарегистрирован, но WordPress пока не подтвердил подключение.`, telegramSiteKey);
	ctx.waitUntil(logDrain('registration', siteKey, drainSite(siteKey, env, { route })));

	return jsonResponse({ ok: true, routed: siteKey, registered: true }, 201);
}

async function wake(request, env, ctx) {
	const cors = {
		'access-control-allow-origin': '*',
		'access-control-allow-methods': 'POST, OPTIONS',
		'access-control-allow-headers': 'content-type',
	};
	if (request.method === 'OPTIONS') {
		return new Response(null, { status: 204, headers: cors });
	}
	if (request.method !== 'POST') {
		return jsonResponse({ ok: false, error: 'method_not_allowed' }, 405, cors);
	}
	let body;
	try {
		body = await request.json();
	} catch {
		return jsonResponse({ ok: false, error: 'bad_json' }, 400, cors);
	}
	const siteKey = typeof body?.site_key === 'string' ? body.site_key.trim().toLowerCase() : '';
	if (!/^[a-z0-9-]{1,50}$/.test(siteKey)) {
		return jsonResponse({ ok: false, error: 'invalid_site' }, 422, cors);
	}
	const route = await readRecord(env, `site:${siteKey}`);
	if (!route?.relay_secret) {
		return jsonResponse({ ok: true, accepted: false }, 202, cors);
	}
	const lastWake = Number(await readRecord(env, `wake:${siteKey}`) || 0);
	const now = Date.now();
	if (now - lastWake >= 5000) {
		await writeRecord(env, `wake:${siteKey}`, now);
		ctx.waitUntil(logDrain('wake', siteKey, drainSite(siteKey, env, { route })));
	}
	return jsonResponse({ ok: true, accepted: true }, 202, cors);
}

async function logDrain(trigger, siteKey, promise) {
	try {
		const result = await promise;
		console.log(JSON.stringify({ event: 'relay_drain', trigger, site_key: siteKey, result }));
		return result;
	} catch (error) {
		console.error(JSON.stringify({
			event: 'relay_drain_error',
			trigger,
			site_key: siteKey,
			error: error instanceof Error ? error.message : String(error),
		}));
		throw error;
	}
}

async function registerSite(request, env) {
	if (request.method !== 'POST') {
		return jsonResponse({ ok: false, error: 'method_not_allowed' }, 405);
	}
	if (!env.ROUTE_RECORDS || !env.REGISTRATION_SECRET) {
		return jsonResponse({ ok: false, error: 'registry_unavailable' }, 503);
	}
	const authorization = request.headers.get('authorization') || '';
	if (!(await timingSafeEqual(authorization, `Bearer ${env.REGISTRATION_SECRET}`))) {
		return jsonResponse({ ok: false, error: 'unauthorized' }, 401);
	}
	if (Number(request.headers.get('content-length') || 0) > MAX_REGISTRATION_BODY_BYTES) {
		return jsonResponse({ ok: false, error: 'payload_too_large' }, 413);
	}
	let body;
	try {
		body = await request.json();
	} catch {
		return jsonResponse({ ok: false, error: 'bad_json' }, 400);
	}
	const siteKey = typeof body?.site_key === 'string' ? body.site_key.trim().toLowerCase() : '';
	const telegramUrl = validEndpoint(body?.telegram_url);
	const maxUrl = validEndpoint(body?.max_url);
	const gudokUrl = body?.gudok_url ? validEndpoint(body.gudok_url) : '';
	if (!/^[a-z0-9-]{1,50}$/.test(siteKey) || !telegramUrl || !maxUrl || (body?.gudok_url && !gudokUrl)) {
		return jsonResponse({ ok: false, error: 'invalid_site' }, 422);
	}
	await writeRecord(env, `site:${siteKey}`, { telegram_url: telegramUrl, max_url: maxUrl, ...(gudokUrl ? { gudok_url: gudokUrl } : {}) });
	return jsonResponse({ ok: true, site_key: siteKey, mode: 'legacy' }, 201);
}

async function gudokWebhook(request, url, env, staticRoutes, ctx) {
	if (!['GET', 'POST'].includes(request.method)) {
		return jsonResponse({ ok: false, error: 'method_not_allowed' }, 405);
	}
	if (!env.REGISTRATION_SECRET) {
		return jsonResponse({ ok: false, error: 'registry_unavailable' }, 503);
	}
	const match = url.pathname.match(/^\/gudok\/([a-z0-9-]{1,50})\/([a-f0-9]{64})$/i);
	if (!match) {
		return jsonResponse({ ok: false, error: 'not_found' }, 404);
	}
	if (Number(request.headers.get('content-length') || 0) > 65536) {
		return jsonResponse({ ok: false, error: 'payload_too_large' }, 413);
	}
	const siteKey = match[1].toLowerCase();
	const route = await getSiteRoute(env, siteKey, staticRoutes);
	if (!route || typeof route !== 'object' || !route.site_url || !route.relay_secret) {
		return jsonResponse({ ok: false, error: 'site_not_registered' }, 404);
	}
	const expected = await deriveGudokToken(env.REGISTRATION_SECRET, siteKey, route.site_url);
	if (!expected || !(await timingSafeEqual(match[2].toLowerCase(), expected))) {
		return jsonResponse({ ok: false, error: 'unauthorized' }, 401);
	}
	const contentType = (request.headers.get('content-type') || '').toLowerCase();
	let rawBody = '';
	let payload = Object.fromEntries(url.searchParams.entries());
	if ('POST' === request.method && contentType.includes('multipart/form-data')) {
		try {
			const form = await request.formData();
			for (const [key, value] of form.entries()) {
				if (typeof value === 'string') {
					payload[key] = value;
				}
			}
		} catch {
			return jsonResponse({ ok: false, error: 'bad_form' }, 400);
		}
	} else if ('POST' === request.method) {
		rawBody = await request.text();
	}
	if (rawBody.length > 65536) {
		return jsonResponse({ ok: false, error: 'payload_too_large' }, 413);
	}
	if (rawBody.trim()) {
		if (contentType.includes('application/json') || /^[\[{]/.test(rawBody.trim())) {
			try {
				const decoded = JSON.parse(rawBody);
				if (!decoded || typeof decoded !== 'object' || Array.isArray(decoded)) {
					return jsonResponse({ ok: false, error: 'bad_json' }, 400);
				}
				payload = { ...payload, ...decoded };
			} catch {
				return jsonResponse({ ok: false, error: 'bad_json' }, 400);
			}
		} else {
			payload = { ...payload, ...Object.fromEntries(new URLSearchParams(rawBody).entries()) };
		}
	}
	if (0 === Object.keys(payload).length) {
		return jsonResponse({ ok: true, routed: siteKey, test: true }, 200);
	}
	if (!payload.id || !payload.project_id || !payload.src) {
		return jsonResponse({ ok: true, routed: siteKey, test: true }, 200);
	}
	const normalizedBody = JSON.stringify(payload);
	const targetUrl = validEndpoint(route.gudok_url || `${route.site_url}/wp-json/lead-crm/v1/gudok`);
	if (!targetUrl) {
		return jsonResponse({ ok: false, error: 'site_not_registered' }, 404);
	}
	const upstream = await forwardUpdate(
		targetUrl,
		normalizedBody,
		siteKey,
		route,
		'',
		getRouteAuthorization(siteKey, env.SITE_AUTH_HEADERS_JSON)
	);
	if (!upstream) {
		return jsonResponse({ ok: false, error: 'upstream_unreachable' }, 502);
	}
	if (!upstream.ok) {
		return jsonResponse({ ok: false, error: 'upstream_rejected', upstream_status: upstream.status }, upstream.status);
	}
	ctx.waitUntil(logDrain('gudok', siteKey, drainSite(siteKey, env, { route })));

	return jsonResponse({ ok: true, routed: siteKey, upstream_status: upstream.status }, 200);
}

async function providerHealth(request, env) {
	if (request.method !== 'GET') {
		return jsonResponse({ ok: false, error: 'method_not_allowed' }, 405);
	}
	const authorization = request.headers.get('authorization') || '';
	if (!env.REGISTRATION_SECRET || !(await timingSafeEqual(authorization, `Bearer ${env.REGISTRATION_SECRET}`))) {
		return jsonResponse({ ok: false, error: 'unauthorized' }, 401);
	}
	const rawToken = String(env.TELEGRAM_BOT_TOKEN || '');
	const token = rawToken.replace(/^\uFEFF/, '').trim();
	const rawMaxToken = String(env.MAX_BOT_TOKEN || '');
	const maxToken = rawMaxToken.replace(/^\uFEFF/, '').trim();
	let telegram = { ok: false, error: 'token_missing' };
	let max = { ok: false, error: 'token_missing' };
	try {
		if (token) {
			const response = await fetch(`https://api.telegram.org/bot${token}/getMe`);
			const data = await response.json().catch(() => null);
			telegram = {
				ok: Boolean(response.ok && data?.ok),
				status: response.status,
				username: data?.result?.username || '',
				error: data?.ok ? '' : String(data?.description || `telegram_http_${response.status}`).slice(0, 200),
				token_length: token.length,
				raw_token_length: rawToken.length,
				token_fingerprint: await secretFingerprint(token),
			};
		}
	} catch (error) {
		telegram = { ok: false, error: error instanceof Error ? error.message : String(error) };
	}
	try {
		if (maxToken) {
			const response = await fetch('https://platform-api.max.ru/subscriptions', { headers: { authorization: maxToken } });
			const data = await response.json().catch(() => null);
			const subscriptions = Array.isArray(data?.subscriptions) ? data.subscriptions : (Array.isArray(data) ? data : []);
			max = {
				ok: response.ok,
				status: response.status,
				subscription_count: subscriptions.length,
				error: response.ok ? '' : String(data?.message || data?.error || `max_http_${response.status}`).slice(0, 200),
				token_length: maxToken.length,
				raw_token_length: rawMaxToken.length,
				token_fingerprint: await secretFingerprint(maxToken),
			};
		}
	} catch (error) {
		max = { ok: false, error: error instanceof Error ? error.message : String(error) };
	}
	return jsonResponse({ ok: true, telegram, max });
}

async function configureTelegramWebhook(request, url, env) {
	if (request.method !== 'POST') {
		return jsonResponse({ ok: false, error: 'method_not_allowed' }, 405);
	}
	if (!env.REGISTRATION_SECRET) {
		return jsonResponse({ ok: false, error: 'registry_unavailable' }, 503);
	}
	if (Number(request.headers.get('content-length') || 0) > MAX_REGISTRATION_BODY_BYTES) {
		return jsonResponse({ ok: false, error: 'payload_too_large' }, 413);
	}
	let body;
	try {
		body = await request.json();
	} catch {
		return jsonResponse({ ok: false, error: 'bad_json' }, 400);
	}
	const registration = await parseRegistrationToken(body?.registration_token, env.REGISTRATION_SECRET);
	if (!registration) {
		return jsonResponse({ ok: false, error: 'invalid_registration' }, 401);
	}
	const siteKey = registration.site_key;
	const webhookUrl = `${url.origin}/telegram/${siteKey}`;
	const webhookSecret = await deriveTelegramWebhookSecret(env.REGISTRATION_SECRET, siteKey);
	const configured = await executeTelegramManagement('setWebhook', {
		url: webhookUrl,
		secret_token: webhookSecret,
		allowed_updates: ['message', 'callback_query'],
		drop_pending_updates: true,
	}, env, fetch, siteKey);
	if (!configured.ok) {
		return jsonResponse({ ok: false, error: configured.error || 'telegram_webhook_failed' }, 502);
	}
	const info = await executeTelegramManagement('getWebhookInfo', {}, env, fetch, siteKey);
	return jsonResponse({
		ok: Boolean(info.ok && info.result?.url === webhookUrl),
		site_key: siteKey,
		webhook_url: info.result?.url || webhookUrl,
		pending_update_count: Number(info.result?.pending_update_count || 0),
		last_error_message: String(info.result?.last_error_message || '').slice(0, 300),
	}, info.ok ? 200 : 502);
}

async function metrikaCheck(request, env) {
	const cors = {
		'access-control-allow-origin': '*',
		'access-control-allow-methods': 'POST, OPTIONS',
		'access-control-allow-headers': 'content-type',
	};
	if (request.method === 'OPTIONS') {
		return new Response(null, { status: 204, headers: cors });
	}
	if (request.method !== 'POST') {
		return jsonResponse({ ok: false, error: 'method_not_allowed' }, 405, cors);
	}
	if (!env.REGISTRATION_SECRET) {
		return jsonResponse({ ok: false, error: 'registry_unavailable' }, 503, cors);
	}
	if (Number(request.headers.get('content-length') || 0) > MAX_REGISTRATION_BODY_BYTES) {
		return jsonResponse({ ok: false, error: 'payload_too_large' }, 413, cors);
	}
	let body;
	try {
		body = await request.json();
	} catch {
		return jsonResponse({ ok: false, error: 'bad_json' }, 400, cors);
	}
	const registration = await parseRegistrationToken(body?.registration_token, env.REGISTRATION_SECRET);
	const counterId = String(body?.counter_id || '').trim();
	if (!registration || !/^\d{5,12}$/.test(counterId)) {
		return jsonResponse({ ok: false, error: 'invalid_registration' }, 401, cors);
	}
	const requestOrigin = request.headers.get('origin') || '';
	if (requestOrigin && requestOrigin !== new URL(registration.site_url).origin) {
		return jsonResponse({ ok: false, error: 'origin_mismatch' }, 403, cors);
	}
	if (!env.ROUTE_RECORDS) {
		return jsonResponse({ ok: false, error: 'registry_unavailable' }, 503, cors);
	}
	const existingRoute = await readRecord(env, `site:${registration.site_key}`);
	const relaySecret = await deriveSiteSecret(env.REGISTRATION_SECRET, registration.site_key, registration.site_url);
	await writeRecord(env, `site:${registration.site_key}`, {
		...(existingRoute && typeof existingRoute === 'object' ? existingRoute : {}),
		site_key: registration.site_key,
		site_url: registration.site_url,
		telegram_url: `${registration.site_url}/wp-json/lead-crm/v1/telegram`,
		max_url: `${registration.site_url}/wp-json/lead-crm/v1/max`,
		gudok_url: `${registration.site_url}/wp-json/lead-crm/v1/gudok`,
		relay_secret: relaySecret,
		registered_at: existingRoute?.registered_at || new Date().toISOString(),
	});
	await addRegisteredSite(env, registration.site_key);

	const readToken = cleanSecret(env.YANDEX_METRIKA_READ_TOKEN);
	const writeToken = cleanSecret(env.YANDEX_METRIKA_WRITE_TOKEN);
	if (!readToken || !writeToken) {
		return jsonResponse({ ok: false, error: 'metrika_tokens_missing' }, 503, cors);
	}
	const counterResponse = await fetch(`https://api-metrika.yandex.net/management/v1/counter/${counterId}?field=goals`, {
		headers: { authorization: `OAuth ${readToken}` },
	});
	const counterData = await safeJson(counterResponse);
	if (!counterResponse.ok || !counterData?.counter) {
		return jsonResponse({ ok: false, error: metrikaApiError(counterData, counterResponse.status, 'metrika_read_failed') }, counterResponse.status || 502, cors);
	}

	const existing = Array.isArray(counterData.counter.goals) ? counterData.counter.goals : [];
	const requested = normalizeMetrikaGoals(body?.goals);
	const goals = [];
	for (const [status, target] of Object.entries(requested)) {
		const found = existing.find((goal) => goal?.type === 'action' && Array.isArray(goal.conditions) && goal.conditions.some((condition) => condition?.type === 'exact' && condition?.url === target));
		if (found) {
			const goalId = Number(found.id || 0);
			const name = metrikaGoalName(status);
			let state = 'exists';
			if (goalId > 0 && String(found.name || '') !== name) {
				const updatedResponse = await fetch(`https://api-metrika.yandex.net/management/v1/counter/${counterId}/goal/${goalId}`, {
					method: 'PUT',
					headers: { authorization: `OAuth ${writeToken}`, 'content-type': 'application/json; charset=utf-8' },
					body: JSON.stringify({ goal: metrikaGoalPayload(found, goalId, name, target) }),
				});
				const updatedData = await safeJson(updatedResponse);
				if (!updatedResponse.ok || !updatedData?.goal) {
					return jsonResponse({ ok: false, error: metrikaApiError(updatedData, updatedResponse.status, 'metrika_goal_update_failed') }, updatedResponse.status || 502, cors);
				}
				state = 'updated';
			}
			goals.push({ status, target, id: goalId, state });
			continue;
		}
		const createdResponse = await fetch(`https://api-metrika.yandex.net/management/v1/counter/${counterId}/goals`, {
			method: 'POST',
			headers: { authorization: `OAuth ${writeToken}`, 'content-type': 'application/json; charset=utf-8' },
			body: JSON.stringify({ goal: { name: metrikaGoalName(status), type: 'action', conditions: [{ type: 'exact', url: target }] } }),
		});
		const createdData = await safeJson(createdResponse);
		if (!createdResponse.ok || !createdData?.goal) {
			return jsonResponse({ ok: false, error: metrikaApiError(createdData, createdResponse.status, 'metrika_goal_create_failed') }, createdResponse.status || 502, cors);
		}
		goals.push({ status, target, id: Number(createdData.goal.id || 0), state: 'created' });
	}

	return jsonResponse({
		ok: true,
		site_key: registration.site_key,
		counter_id: String(counterData.counter.id || counterId),
		counter_name: String(counterData.counter.name || ''),
		permission: String(counterData.counter.permission || ''),
		goals,
	}, 200, cors);
}

function normalizeMetrikaGoals(value) {
	const source = value && typeof value === 'object' && !Array.isArray(value) ? value : {};
	const result = {};
	for (const status of ['new', 'in_work', 'processed', 'bad_fit']) {
		const target = String(source[status] || `lead_crm_${status}`).trim();
		if (/^[A-Za-z0-9_-]{1,100}$/.test(target)) {
			result[status] = target;
		}
	}
	return result;
}

function metrikaGoalName(status) {
	return ({
		new: 'CRM: Новая',
		in_work: 'CRM: В работе',
		processed: 'CRM: Обработана',
		bad_fit: 'CRM: Не целевая',
	})[status] || `CRM: ${status}`;
}

function metrikaGoalPayload(found, goalId, name, target) {
	const goal = {
		id: goalId,
		name,
		type: 'action',
		conditions: [{ type: 'exact', url: target }],
	};
	if (Number.isFinite(found?.default_price)) {
		goal.default_price = found.default_price;
	}
	if (typeof found?.is_favorite === 'boolean') {
		goal.is_favorite = found.is_favorite;
	}
	if (typeof found?.flag === 'string' && found.flag) {
		goal.flag = found.flag;
	}
	return goal;
}

function metrikaApiError(data, status, fallback) {
	const first = Array.isArray(data?.errors) ? data.errors[0] : null;
	return String(first?.message || data?.message || data?.error || `${fallback}_${status}`).slice(0, 300);
}

function cleanSecret(value) {
	return String(value || '').replace(/^\uFEFF/, '').trim();
}

async function safeJson(response) {
	try {
		return await response.json();
	} catch {
		return null;
	}
}

async function secretFingerprint(value) {
	const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(value));
	return Array.from(new Uint8Array(digest)).slice(0, 6).map((byte) => byte.toString(16).padStart(2, '0')).join('');
}

async function validWebhookSecret(request, env, channel, telegramSiteKey = '') {
	if (channel === 'telegram' && telegramSiteKey) {
		const expected = await deriveTelegramWebhookSecret(env.REGISTRATION_SECRET, telegramSiteKey);
		return expected
			? timingSafeEqual(request.headers.get('x-telegram-bot-api-secret-token') || '', expected)
			: false;
	}
	if (channel === 'telegram' && env.TELEGRAM_WEBHOOK_SECRET) {
		return timingSafeEqual(request.headers.get('x-telegram-bot-api-secret-token') || '', env.TELEGRAM_WEBHOOK_SECRET);
	}
	if (channel === 'max' && env.MAX_WEBHOOK_SECRET) {
		return timingSafeEqual(request.headers.get('x-max-bot-api-secret') || '', env.MAX_WEBHOOK_SECRET);
	}
	return true;
}

async function sendTelegramNotice(env, chatId, text, siteKey = '') {
	const outcome = await executeProvider({ channel: 'telegram', operation: 'sendMessage', payload: { chat_id: chatId, text } }, env, fetch, { siteKey });
	return Boolean(outcome.ok);
}

function getTelegramWebhookSiteKey(pathname) {
	const match = String(pathname || '').match(/^\/telegram\/([a-z0-9-]{1,50})$/);
	return match ? match[1] : '';
}

async function addRegisteredSite(env, siteKey) {
	const current = await readRecord(env, 'registry:sites');
	const sites = Array.isArray(current) ? current.filter((key) => typeof key === 'string') : [];
	if (!sites.includes(siteKey)) {
		sites.push(siteKey);
		await writeRecord(env, 'registry:sites', sites.slice(-100));
	}
}

function validEndpoint(value) {
	if (typeof value !== 'string' || value.length > 2048) {
		return '';
	}
	try {
		const url = new URL(value);
		return url.protocol === 'https:' ? url.toString() : '';
	} catch {
		return '';
	}
}

async function getSiteRoute(env, siteKey, staticRoutes) {
	const dynamic = await readRecord(env, `site:${siteKey}`);
	return dynamic || staticRoutes[siteKey] || null;
}

async function readRecord(env, key) {
	if (!env.ROUTE_RECORDS || !key) {
		return null;
	}
	return env.ROUTE_RECORDS.getByName(key).read();
}

async function writeRecord(env, key, value) {
	if (env.ROUTE_RECORDS && key) {
		await env.ROUTE_RECORDS.getByName(key).write(value);
	}
}

function parseRoutes(value) {
	try {
		const parsed = JSON.parse(value);
		return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : {};
	} catch {
		return {};
	}
}

function targetForChannel(route, channel) {
	if (typeof route === 'string') {
		return channel === 'max'
			? route.replace(/\/(?:telegram-webhook|telegram)(?=\?|$)/, (endpoint) => endpoint === '/telegram-webhook' ? '/max-webhook' : '/max')
			: route;
	}
	if (!route || typeof route !== 'object') {
		return '';
	}
	return channel === 'max' ? route.max_url || '' : route.telegram_url || '';
}

async function forwardUpdate(targetUrl, rawBody, siteKey, route, maxSecret, authorization = '') {
	const controller = new AbortController();
	const timeout = setTimeout(() => controller.abort(), REQUEST_TIMEOUT_MS);
	try {
		const headers = { 'content-type': 'application/json', 'user-agent': 'lead-crm-messenger-relay/1.4' };
		if (route?.relay_secret) {
			Object.assign(headers, await signRelayRequest(route.relay_secret, siteKey, Math.floor(Date.now() / 1000), 'POST', new URL(targetUrl).pathname, rawBody));
		} else if (maxSecret) {
			headers['x-max-bot-api-secret'] = maxSecret;
		}
		if (authorization) {
			headers.authorization = authorization;
		}
		return await fetch(targetUrl, { method: 'POST', headers, body: rawBody, signal: controller.signal });
	} catch {
		return null;
	} finally {
		clearTimeout(timeout);
	}
}

async function proxyMaxApi(request, url) {
	if (!['GET', 'POST', 'DELETE', 'PATCH'].includes(request.method)) {
		return jsonResponse({ ok: false, error: 'method_not_allowed' }, 405);
	}
	const authorization = request.headers.get('authorization') || '';
	if (!authorization) {
		return jsonResponse({ ok: false, error: 'unauthorized' }, 401);
	}
	const apiPath = url.pathname.slice('/max-api'.length);
	if (!/^\/(subscriptions|messages)(?:\/[^/]+)?$/.test(apiPath)) {
		return jsonResponse({ ok: false, error: 'max_api_path_not_allowed' }, 403);
	}
	const targetUrl = new URL(`https://platform-api.max.ru${apiPath}`);
	targetUrl.search = url.search;
	const init = { method: request.method, headers: { Authorization: authorization, 'Content-Type': 'application/json; charset=utf-8' } };
	if (!['GET', 'HEAD'].includes(request.method)) {
		init.body = await request.text();
	}
	try {
		const response = await fetch(targetUrl.toString(), init);
		return new Response(response.body, { status: response.status, headers: { 'Content-Type': response.headers.get('content-type') || 'application/json; charset=utf-8' } });
	} catch {
		return jsonResponse({ ok: false, error: 'max_api_unreachable' }, 502);
	}
}

async function timingSafeEqual(left, right) {
	const encoder = new TextEncoder();
	const [leftHash, rightHash] = await Promise.all([
		crypto.subtle.digest('SHA-256', encoder.encode(left)),
		crypto.subtle.digest('SHA-256', encoder.encode(right)),
	]);
	const leftBytes = new Uint8Array(leftHash);
	const rightBytes = new Uint8Array(rightHash);
	let difference = 0;
	for (let index = 0; index < leftBytes.length; index += 1) {
		difference |= leftBytes[index] ^ rightBytes[index];
	}
	return difference === 0;
}

function jsonResponse(data, status = 200, extraHeaders = {}) {
	return new Response(JSON.stringify(data), {
		status,
		headers: { 'content-type': 'application/json; charset=utf-8', 'cache-control': 'no-store', ...extraHeaders },
	});
}
