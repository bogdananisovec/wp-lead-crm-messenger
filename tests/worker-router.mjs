import assert from 'node:assert/strict';
import * as router from '../cloudflare/router.mjs';
import worker from '../cloudflare/worker-handler.mjs';
import { drainSite } from '../cloudflare/relay-drain.mjs';
import { executeProvider, executeTelegramManagement } from '../cloudflare/providers.mjs';

const { getRouteKey, getStartPayload, getCallbackSiteKey } = router;

assert.equal(typeof router.parseRegistrationToken, 'function', 'Worker exposes registration token verification');
assert.equal(typeof router.signRelayRequest, 'function', 'Worker exposes Relay request signing');
assert.equal(typeof router.deriveGudokToken, 'function', 'Worker exposes per-site Gudok webhook tokens');
assert.equal(typeof router.deriveTelegramWebhookSecret, 'function', 'Worker exposes per-site Telegram webhook secrets');
if (typeof router.parseRegistrationToken === 'function') {
	assert.deepEqual(
		await router.parseRegistrationToken(
			'lcsite1.eyJ2IjoxLCJzaXRlX2tleSI6Im1haW4iLCJzaXRlX3VybCI6Imh0dHBzOi8vZGl6YWluaW50ZXJpZXJhLnJ1In0.579ba1a24ee4e8275701f386634f8ea1d2334ff3b75658b2bc37c94b7e70b362',
			'test-registration-secret-1234567890'
		),
		{ v: 1, site_key: 'main', site_url: 'https://dizaininteriera.ru' },
		'Worker registration vector matches PHP'
	);
	assert.equal(await router.deriveSiteSecret('test-registration-secret-1234567890', 'main', 'https://dizaininteriera.ru/'), 'd07e3c1a88ae2c15f4d8a23f3f83c3ce33c1543d0fcfbd2a30205ba7bccec196');
	assert.equal(await router.deriveGudokToken('test-registration-secret-1234567890', 'main', 'https://dizaininteriera.ru/'), '21b1d9fd0ef71f835919b8a3e20961929445bef5172e3106b866f70feba9d979');
	assert.match(await router.deriveTelegramWebhookSecret('test-registration-secret-1234567890', 'powermassage'), /^[a-f0-9]{64}$/);
	const signed = await router.signRelayRequest('d07e3c1a88ae2c15f4d8a23f3f83c3ce33c1543d0fcfbd2a30205ba7bccec196', 'main', 1723300000, 'POST', '/wp-json/lead-crm/v1/relay/lease', '{"limit":20}');
	assert.equal(signed['X-Lead-CRM-Signature'], '5b44f208d175220812e9a65f2f2a91a875c9725cce998bce6adfbf31929a222f');
}

assert.equal(getStartPayload({ message: { text: '/start@crm_bot moskva_l42_abc123' } }), 'moskva_l42_abc123');
assert.equal(getStartPayload({ message: { text: 'hello' } }), '');
assert.equal(getCallbackSiteKey({ callback_query: { data: 'lc1|claim|krasnodar|42|abcdef123456' } }), 'krasnodar');
assert.equal(getCallbackSiteKey({ callback_query: { data: 'invalid' } }), '');
assert.equal(getRouteKey({ message: { text: '/start main_l9_token' } }, 'telegram'), 'main');
assert.equal(getRouteKey({ callback_query: { data: 'lc1|status_new|moskva|9|abcdef123456' } }, 'telegram'), 'moskva');
assert.equal(getRouteKey({ update_type: 'bot_started', payload: 'krasnodar_l7_token' }, 'max'), 'krasnodar');
assert.equal(getRouteKey({ message: { text: 'ordinary manager reply', message_thread_id: 77 } }, 'telegram'), '');
assert.equal(
	router.getBindingKey?.({ message: { chat: { id: 501, type: 'private' }, text: 'hello' } }, 'telegram'),
	'telegram:client:501',
	'private Telegram messages use a stable client binding'
);
assert.equal(
	router.getBindingKey?.({ message: { chat: { id: 501, type: 'private' }, text: 'hello' } }, 'telegram', 'powermassage'),
	'telegram:powermassage:client:501',
	'site-specific Telegram bots isolate client bindings'
);
assert.equal(
	router.getBindingKey?.({ message: { chat: { id: -100777, type: 'supergroup' }, text: 'reply', message_thread_id: 9 } }, 'telegram'),
	'telegram:group:-100777',
	'Telegram manager topics use a stable group binding'
);
assert.equal(
	router.getBindingKey?.({ update_type: 'message_created', message: { recipient: { chat_id: 808 } } }, 'max'),
	'max:client:808',
	'MAX messages use a stable client binding'
);
assert.equal(
	router.getConnectSiteKey?.({ message: { chat: { type: 'supergroup' }, text: '/crm_connect local' } }),
	'local',
	'group connection command exposes its site key'
);
assert.equal(
	router.getRouteAuthorization?.('local', '{"local":"Basic MTExMTE6MTExMTE="}'),
	'Basic MTExMTE6MTExMTE=',
	'local route receives its configured Basic Authorization header'
);
assert.equal(router.getRouteAuthorization?.('main', '{"local":"Basic MTExMTE6MTExMTE="}'), '', 'other routes do not receive local credentials');

const originalFetch = globalThis.fetch;
const records = new Map();
const namespace = {
	getByName(key) {
		return {
			read: async () => records.get(key) ?? null,
			write: async (value) => records.set(key, value),
		};
	},
};
const env = {
	DEFAULT_SITE_KEY: 'local',
	DEBUG_UPSTREAM_STATUS: '1',
	REGISTRATION_SECRET: 'registry-secret',
	TELEGRAM_WEBHOOK_SECRET: 'telegram-secret',
	SITE_ROUTES_JSON: '{}',
	SITE_AUTH_HEADERS_JSON: '{"local":"Basic MTExMTE6MTExMTE="}',
	ROUTE_RECORDS: namespace,
};
const forwarded = [];
try {
	globalThis.fetch = async (url, init) => {
		forwarded.push({ url: String(url), authorization: init.headers.authorization });
		return new Response(null, { status: 204 });
	};

	const registrationResponse = await worker.fetch(
		new Request('https://worker.example/sites/register', {
			method: 'POST',
			headers: { authorization: 'Bearer registry-secret', 'content-type': 'application/json' },
			body: JSON.stringify({
				site_key: 'local',
				telegram_url: 'https://local.example/wp-json/lead-crm/v1/telegram?key=test',
				max_url: 'https://local.example/wp-json/lead-crm/v1/max',
			}),
		}),
		env
	);
	assert.equal(registrationResponse.status, 201, 'site registers without editing Worker configuration');
	assert.deepEqual(records.get('site:local'), {
		telegram_url: 'https://local.example/wp-json/lead-crm/v1/telegram?key=test',
		max_url: 'https://local.example/wp-json/lead-crm/v1/max',
	});

	const startResponse = await worker.fetch(
		new Request('https://worker.example/telegram', {
			method: 'POST',
			headers: { 'x-telegram-bot-api-secret-token': 'telegram-secret' },
			body: JSON.stringify({ message: { chat: { id: 501, type: 'private' }, text: '/start local_l9_token' } }),
		}),
		env
	);
	assert.equal((await startResponse.json()).routed, 'local');
	assert.equal(records.get('telegram:client:501'), 'local', 'start binds the client to one site');
	assert.equal(forwarded[0].authorization, 'Basic MTExMTE6MTExMTE=', 'Worker forwards protected-origin authorization');

	const messageResponse = await worker.fetch(
		new Request('https://worker.example/telegram', {
			method: 'POST',
			headers: { 'x-telegram-bot-api-secret-token': 'telegram-secret' },
			body: JSON.stringify({ message: { chat: { id: 501, type: 'private' }, text: 'ordinary reply' } }),
		}),
		env
	);
	assert.equal((await messageResponse.json()).routed, 'local', 'ordinary reply uses the saved client route');
	assert.equal(forwarded.length, 2, 'ordinary reply is delivered to exactly one site');

	const unknownResponse = await worker.fetch(
		new Request('https://worker.example/telegram', {
			method: 'POST',
			headers: { 'x-telegram-bot-api-secret-token': 'telegram-secret' },
			body: JSON.stringify({ message: { chat: { id: 999, type: 'private' }, text: 'unknown client' } }),
		}),
		env
	);
	assert.equal((await unknownResponse.json()).routed, 'unrouted', 'unknown messages are never broadcast');
	assert.equal(forwarded.length, 2, 'unknown messages are not forwarded to any WordPress site');

	records.set('site:powermassage', {
		telegram_url: 'https://powermassage.example/wp-json/lead-crm/v1/telegram',
	});
	const massageWebhookSecret = await router.deriveTelegramWebhookSecret('registry-secret', 'powermassage');
	const massageResponse = await worker.fetch(
		new Request('https://worker.example/telegram/powermassage', {
			method: 'POST',
			headers: { 'x-telegram-bot-api-secret-token': massageWebhookSecret },
			body: JSON.stringify({ message: { chat: { id: 501, type: 'private' }, text: '/start powermassage_l10_token' } }),
		}),
		env
	);
	assert.equal((await massageResponse.json()).routed, 'powermassage', 'site-specific bot routes only to its assigned site');
	assert.equal(records.get('telegram:powermassage:client:501'), 'powermassage', 'site-specific bot keeps an isolated client binding');
	assert.equal(records.get('telegram:client:501'), 'local', 'site-specific bot does not overwrite the default bot binding');
	assert.equal(forwarded.at(-1).url, 'https://powermassage.example/wp-json/lead-crm/v1/telegram');

	const mismatchedResponse = await worker.fetch(
		new Request('https://worker.example/telegram/powermassage', {
			method: 'POST',
			headers: { 'x-telegram-bot-api-secret-token': massageWebhookSecret },
			body: JSON.stringify({ message: { chat: { id: 502, type: 'private' }, text: '/start main_l10_token' } }),
		}),
		env
	);
	assert.equal(mismatchedResponse.status, 422, 'site-specific bot rejects payloads for another site');

	const legacyEnv = {
		DEFAULT_SITE_KEY: 'main',
		DEBUG_UPSTREAM_STATUS: '1',
		SITE_ROUTES_JSON: JSON.stringify({
			main: 'https://legacy.example/wp-json/design-interera/v1/telegram-webhook?key=test',
		}),
	};
	const legacyMaxResponse = await worker.fetch(
		new Request('https://worker.example/max', {
			method: 'POST',
			body: JSON.stringify({ update_type: 'bot_started', payload: 'main_l7_token', chat_id: 707 }),
		}),
		legacyEnv
	);
	assert.equal((await legacyMaxResponse.json()).routed, 'main');
	assert.equal(
		forwarded.at(-1).url,
		'https://legacy.example/wp-json/design-interera/v1/max-webhook?key=test',
		'legacy static routes preserve their MAX webhook endpoint'
	);
} finally {
	globalThis.fetch = originalFetch;
}

console.log('PASS: Worker registers sites and isolates every client/group route');

const relayRecords = new Map();
const relayNamespace = {
	getByName(key) {
		return {
			read: async () => relayRecords.get(key) ?? null,
			write: async (value) => relayRecords.set(key, value),
		};
	},
};
const relayEnv = {
	REGISTRATION_SECRET: 'test-registration-secret-1234567890',
	TELEGRAM_WEBHOOK_SECRET: 'telegram-secret',
	TELEGRAM_BOT_TOKEN: 'telegram-token',
	SITE_ROUTES_JSON: '{}',
	ROUTE_RECORDS: relayNamespace,
};
const background = [];
const relayFetches = [];
try {
	globalThis.fetch = async (url, init = {}) => {
		relayFetches.push({ url: String(url), init });
		if (String(url).includes('api.telegram.org')) {
			return new Response(JSON.stringify({ ok: true, result: { message_id: 1 } }), { status: 200, headers: { 'content-type': 'application/json' } });
		}
		if (String(url).endsWith('/relay/lease')) {
			return new Response(JSON.stringify({ ok: true, jobs: [] }), { status: 200, headers: { 'content-type': 'application/json' } });
		}
		return new Response(JSON.stringify({ ok: true }), { status: 200, headers: { 'content-type': 'application/json' } });
	};
	const registrationUpdate = {
		message: {
			chat: { id: -100777, type: 'supergroup', title: 'CRM Managers' },
			text: '/crm_register lcsite1.eyJ2IjoxLCJzaXRlX2tleSI6Im1haW4iLCJzaXRlX3VybCI6Imh0dHBzOi8vZGl6YWluaW50ZXJpZXJhLnJ1In0.579ba1a24ee4e8275701f386634f8ea1d2334ff3b75658b2bc37c94b7e70b362',
		},
	};
	const registered = await worker.fetch(new Request('https://worker.example/telegram', {
		method: 'POST',
		headers: { 'x-telegram-bot-api-secret-token': 'telegram-secret' },
		body: JSON.stringify(registrationUpdate),
	}), relayEnv, { waitUntil: (promise) => background.push(Promise.resolve(promise)) });
	assert.equal(registered.status, 201, 'signed group command registers Relay site');
	assert.equal(relayRecords.get('telegram:group:-100777'), 'main', 'registration binds exactly one manager group');
	assert.deepEqual(relayRecords.get('registry:sites'), ['main'], 'registration adds one scheduled site');
	assert.equal(relayRecords.get('site:main').relay_secret, 'd07e3c1a88ae2c15f4d8a23f3f83c3ce33c1543d0fcfbd2a30205ba7bccec196'); // gitleaks:allow -- synthetic test fixture
	const wordpressForward = relayFetches.find((entry) => entry.url === 'https://dizaininteriera.ru/wp-json/lead-crm/v1/telegram');
	assert.ok(wordpressForward, 'registration is forwarded to WordPress');
	assert.equal(wordpressForward.init.headers['X-Lead-CRM-Site'], 'main', 'forwarded registration is Relay-signed');

	const gudokToken = await router.deriveGudokToken('test-registration-secret-1234567890', 'main', 'https://dizaininteriera.ru');
	const gudokResponse = await worker.fetch(new Request(`https://worker.example/gudok/main/${gudokToken}`, {
		method: 'POST',
		headers: { 'content-type': 'application/json' },
		body: JSON.stringify({ id: 721, project_id: 11, src: '74951234567', dst: '74950000000', callstatus: 'ANSWERED' }),
	}), relayEnv, { waitUntil: (promise) => background.push(Promise.resolve(promise)) });
	assert.equal(gudokResponse.status, 200, 'signed Gudok webhook is accepted');
	assert.equal((await gudokResponse.json()).routed, 'main', 'Gudok call is routed to exactly one site');
	const gudokForward = relayFetches.find((entry) => entry.url === 'https://dizaininteriera.ru/wp-json/lead-crm/v1/gudok');
	assert.ok(gudokForward, 'Gudok call is forwarded to the WordPress Gudok endpoint');
	assert.equal(gudokForward.init.headers['X-Lead-CRM-Site'], 'main', 'Gudok forwarding is Relay-signed');
	const gudokFormResponse = await worker.fetch(new Request(`https://worker.example/gudok/main/${gudokToken}`, {
		method: 'POST',
		headers: { 'content-type': 'application/x-www-form-urlencoded' },
		body: 'id=722&project_id=11&src=74951234568&dst=74950000000&callstatus=NO+ANSWER',
	}), relayEnv, { waitUntil: (promise) => background.push(Promise.resolve(promise)) });
	assert.equal(gudokFormResponse.status, 200, 'Gudok form-encoded webhook is accepted');
	const formForward = relayFetches.filter((entry) => entry.url === 'https://dizaininteriera.ru/wp-json/lead-crm/v1/gudok').at(-1);
	assert.equal(JSON.parse(formForward.init.body).callstatus, 'NO ANSWER', 'Gudok form data is normalized to JSON for WordPress');
	const gudokTestResponse = await worker.fetch(new Request(`https://worker.example/gudok/main/${gudokToken}`, { method: 'POST' }), relayEnv);
	assert.deepEqual(await gudokTestResponse.json(), { ok: true, routed: 'main', test: true }, 'empty Gudok connection test succeeds without creating a lead');
	const gudokPartialTestResponse = await worker.fetch(new Request(`https://worker.example/gudok/main/${gudokToken}`, {
		method: 'POST',
		headers: { 'content-type': 'application/x-www-form-urlencoded' },
		body: 'test=1&event=webhook_check',
	}), relayEnv);
	assert.deepEqual(await gudokPartialTestResponse.json(), { ok: true, routed: 'main', test: true }, 'partial Gudok connection test succeeds without reaching WordPress');

	const conflicting = structuredClone(registrationUpdate);
	conflicting.message.chat.id = -100778;
	const conflictResponse = await worker.fetch(new Request('https://worker.example/telegram', {
		method: 'POST', headers: { 'x-telegram-bot-api-secret-token': 'telegram-secret' }, body: JSON.stringify(conflicting),
	}), relayEnv, { waitUntil() {} });
	assert.equal(conflictResponse.status, 409, 'one Site key cannot silently move to another group');

	const wakeResponse = await worker.fetch(new Request('https://worker.example/wake', {
		method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ site_key: 'main' }),
	}), relayEnv, { waitUntil: (promise) => background.push(Promise.resolve(promise)) });
	assert.equal(wakeResponse.status, 202, 'browser wake is accepted without exposing queue data');
	assert.deepEqual(await wakeResponse.json(), { ok: true, accepted: true });
	await Promise.all(background);
} finally {
	globalThis.fetch = originalFetch;
}

let providerCalls = 0;
let resultCalls = 0;
let drainLeaseCalls = 0;
const leasedJob = { uuid: '11111111-1111-4111-8111-111111111111', channel: 'telegram', operation: 'sendMessage', payload: { chat_id: '42', text: 'Hello' }, attempts: 0 };
relayRecords.set('site:drain-test', {
	site_key: 'drain-test', site_url: 'https://wordpress.example', relay_secret: 'a'.repeat(64),
});
const drainFetch = async (url, init = {}) => {
	if (String(url).endsWith('/relay/lease')) {
		assert.ok(init.headers['X-Lead-CRM-Signature'], 'lease request is signed');
		drainLeaseCalls += 1;
		const jobs = drainLeaseCalls === 1 || drainLeaseCalls === 3 ? [leasedJob] : [];
		return new Response(JSON.stringify({ ok: true, jobs }), { status: 200, headers: { 'content-type': 'application/json' } });
	}
	if (String(url).includes('api.telegram.org')) {
		providerCalls += 1;
		return new Response(JSON.stringify({ ok: true, result: { message_id: 99 } }), { status: 200, headers: { 'content-type': 'application/json' } });
	}
	if (String(url).endsWith('/relay/result')) {
		resultCalls += 1;
		return new Response(JSON.stringify({ ok: true }), { status: 200, headers: { 'content-type': 'application/json' } });
	}
	throw new Error(`Unexpected URL ${url}`);
};
await drainSite('drain-test', { ...relayEnv, TELEGRAM_BOT_TOKEN: 'token' }, { fetchImpl: drainFetch });
await drainSite('drain-test', { ...relayEnv, TELEGRAM_BOT_TOKEN: 'token' }, { fetchImpl: drainFetch });
assert.equal(providerCalls, 1, 'completed job UUID is never sent to provider twice');
assert.equal(resultCalls, 2, 'stored provider result can be acknowledged again');
assert.deepEqual(await executeProvider({ channel: 'telegram', operation: 'deleteWebhook', payload: {} }, relayEnv, drainFetch), { ok: false, error: 'telegram_operation_not_allowed' });

let sanitizedTelegramUrl = '';
await executeProvider(
	{ channel: 'telegram', operation: 'sendMessage', payload: { chat_id: '42', text: 'Hello' } },
	{ TELEGRAM_BOT_TOKEN: '\uFEFFtelegram-token ' },
	async (url) => {
		sanitizedTelegramUrl = String(url);
		return new Response(JSON.stringify({ ok: true, result: { message_id: 100 } }), { status: 200, headers: { 'content-type': 'application/json' } });
	}
);
assert.ok(sanitizedTelegramUrl.includes('/bottelegram-token/sendMessage'), 'Telegram provider strips BOM and surrounding whitespace from secrets');

let scopedTelegramUrl = '';
await executeProvider(
	{ channel: 'telegram', operation: 'sendMessage', payload: { chat_id: '42', text: 'Massage' } },
	{ TELEGRAM_BOT_TOKEN: 'default-token', TELEGRAM_BOT_TOKENS_JSON: JSON.stringify({ powermassage: 'massage-token' }) },
	async (url) => {
		scopedTelegramUrl = String(url);
		return new Response(JSON.stringify({ ok: true, result: { message_id: 101 } }), { status: 200, headers: { 'content-type': 'application/json' } });
	},
	{ siteKey: 'powermassage' }
);
assert.ok(scopedTelegramUrl.includes('/botmassage-token/sendMessage'), 'Telegram provider selects the bot assigned to the site');
assert.deepEqual(
	await executeTelegramManagement('deleteWebhook', {}, relayEnv, drainFetch, 'powermassage'),
	{ ok: false, error: 'telegram_management_operation_not_allowed' },
	'Telegram management rejects non-approved operations'
);

let sanitizedMaxAuthorization = '';
await executeProvider(
	{ channel: 'max', operation: 'sendMessage', payload: { chat_id: '42', text: 'Hello' } },
	{ MAX_BOT_TOKEN: '\uFEFFmax-token ' },
	async (url, init) => {
		sanitizedMaxAuthorization = init.headers.authorization;
		return new Response(JSON.stringify({ message: { body: { mid: '1' } } }), { status: 200, headers: { 'content-type': 'application/json' } });
	}
);
assert.equal(sanitizedMaxAuthorization, 'max-token', 'MAX provider strips BOM and surrounding whitespace from secrets');

let metrikaAuthorization = '';
let metrikaCsv = '';
const metrikaOutcome = await executeProvider(
	{ channel: 'metrika', operation: 'offlineConversion', payload: { counter_id: '111067447', client_id: '12345.67890', target: 'lead_crm_in_work', date_time: 1723300000 } },
	{ YANDEX_METRIKA_WRITE_TOKEN: '\uFEFFwrite-token ' },
	async (url, init) => {
		assert.ok(String(url).includes('/counter/111067447/offline_conversions/upload'), 'Metrika provider targets the configured counter');
		metrikaAuthorization = init.headers.authorization;
		metrikaCsv = await init.body.get('file').text();
		return new Response(JSON.stringify({ uploading: { id: 77, status: 'UPLOADED', source_quantity: 1, line_quantity: 1 } }), { status: 200, headers: { 'content-type': 'application/json' } });
	}
);
assert.equal(metrikaAuthorization, 'OAuth write-token', 'Metrika write token is sanitized and stays in Worker');
assert.ok(metrikaCsv.includes('12345.67890,lead_crm_in_work,1723300000'), 'Metrika provider uploads ClientID and CRM status as CSV');
assert.deepEqual(metrikaOutcome, { ok: true, result: { upload_id: 77, status: 'UPLOADED', source_quantity: 1, line_quantity: 1 } });

let createdGoals = 0;
let updatedGoals = 0;
const metrikaRecords = new Map();
const metrikaNamespace = {
	getByName(key) {
		return {
			read: async () => metrikaRecords.get(key) ?? null,
			write: async (value) => metrikaRecords.set(key, value),
		};
	},
};
try {
	globalThis.fetch = async (url, init = {}) => {
		if (String(url).includes('?field=goals')) {
			return new Response(JSON.stringify({ counter: {
				id: 111067447,
				name: 'Moscow',
				permission: 'own',
				goals: [{ id: 1, name: 'CRM: ?????', type: 'action', conditions: [{ type: 'exact', url: 'lead_crm_new' }] }],
			} }), { status: 200, headers: { 'content-type': 'application/json' } });
		}
		if (String(url).endsWith('/goal/1') && init.method === 'PUT') {
			assert.equal(init.headers.authorization, 'OAuth write-token');
			const payload = JSON.parse(init.body);
			assert.equal(payload.goal.id, 1);
			assert.equal(payload.goal.name, 'CRM: Новая');
			assert.deepEqual(payload.goal.conditions, [{ type: 'exact', url: 'lead_crm_new' }]);
			updatedGoals += 1;
			return new Response(JSON.stringify({ goal: payload.goal }), { status: 200, headers: { 'content-type': 'application/json' } });
		}
		if (String(url).endsWith('/goals')) {
			assert.equal(init.headers.authorization, 'OAuth write-token');
			createdGoals += 1;
			return new Response(JSON.stringify({ goal: { id: 100 + createdGoals } }), { status: 200, headers: { 'content-type': 'application/json' } });
		}
		throw new Error(`Unexpected URL ${url}`);
	};
	const checkResponse = await worker.fetch(new Request('https://worker.example/metrika/check', {
		method: 'POST',
		headers: { 'content-type': 'application/json', origin: 'https://dizaininteriera.ru' },
		body: JSON.stringify({
			registration_token: 'lcsite1.eyJ2IjoxLCJzaXRlX2tleSI6Im1haW4iLCJzaXRlX3VybCI6Imh0dHBzOi8vZGl6YWluaW50ZXJpZXJhLnJ1In0.579ba1a24ee4e8275701f386634f8ea1d2334ff3b75658b2bc37c94b7e70b362',
			counter_id: '111067447',
			goals: { new: 'lead_crm_new', in_work: 'lead_crm_in_work', processed: 'lead_crm_processed', bad_fit: 'lead_crm_bad_fit' },
		}),
	}), {
		REGISTRATION_SECRET: 'test-registration-secret-1234567890',
		YANDEX_METRIKA_READ_TOKEN: 'read-token',
		YANDEX_METRIKA_WRITE_TOKEN: 'write-token',
		ROUTE_RECORDS: metrikaNamespace,
	});
	assert.equal(checkResponse.status, 200, 'Metrika connection check accepts a signed site registration');
	const checkData = await checkResponse.json();
	assert.equal(checkData.counter_id, '111067447');
	assert.equal(checkData.goals.length, 4);
	assert.equal(createdGoals, 3, 'Metrika check creates only missing CRM goals');
	assert.equal(updatedGoals, 1, 'Metrika check repairs an existing CRM goal name without replacing its ID');
	assert.equal(checkData.goals[0].state, 'updated');
	assert.equal(metrikaRecords.get('site:main').site_url, 'https://dizaininteriera.ru', 'Metrika check registers the site for Relay queue draining');
	assert.deepEqual(metrikaRecords.get('registry:sites'), ['main'], 'Metrika-enabled site joins the scheduled Relay registry without a Telegram group');
} finally {
	globalThis.fetch = originalFetch;
}

console.log('PASS: Relay registration, wake, signed drain, and idempotency');
