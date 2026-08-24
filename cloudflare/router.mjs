export function getStartPayload(update) {
	const text = update?.message && typeof update.message.text === 'string' ? update.message.text.trim() : '';
	const match = text.match(/^\/start(?:@\w+)?\s+([A-Za-z0-9_-]+)$/);

	return match ? match[1] : '';
}

export function getMaxStartPayload(update) {
	return update?.update_type === 'bot_started' && typeof update.payload === 'string'
		? update.payload.trim()
		: '';
}

export function getCallbackSiteKey(update) {
	const data = update?.callback_query && typeof update.callback_query.data === 'string'
		? update.callback_query.data
		: '';
	const match = data.match(/^lc1\|[a-z_]+\|([a-z0-9-]+)\|\d+\|[a-f0-9]{12}$/i);

	return match ? match[1].toLowerCase() : '';
}

export function getConnectSiteKey(update) {
	const text = update?.message && typeof update.message.text === 'string' ? update.message.text.trim() : '';
	const chatType = update?.message?.chat?.type || '';
	const match = chatType === 'supergroup' ? text.match(/^\/crm_connect(?:@\w+)?\s+([a-z0-9-]+)$/i) : null;

	return match ? match[1].toLowerCase() : '';
}

export function getRegistrationToken(update) {
	const text = update?.message && typeof update.message.text === 'string' ? update.message.text.trim() : '';
	const chatType = update?.message?.chat?.type || '';
	const match = chatType === 'supergroup' ? text.match(/^\/crm_register(?:@\w+)?\s+(lcsite1\.[A-Za-z0-9_-]+\.[a-f0-9]{64})$/i) : null;

	return match ? match[1] : '';
}

export function getSiteKeyFromPayload(payload) {
	if (!payload) {
		return '';
	}
	const match = payload.match(/^([a-z0-9-]+)_l\d+_[a-z0-9]+$/i);

	return match ? match[1].toLowerCase() : '';
}

export function getRouteKey(update, channel) {
	if (channel === 'max') {
		return getSiteKeyFromPayload(getMaxStartPayload(update));
	}

	return getSiteKeyFromPayload(getStartPayload(update)) || getCallbackSiteKey(update) || getConnectSiteKey(update);
}

export function getBindingKey(update, channel, telegramSiteKey = '') {
	if (channel === 'max') {
		const recipient = update?.message?.recipient || {};
		const id = update?.chat_id ?? recipient.chat_id ?? recipient.user_id ?? update?.user?.user_id;

		return id === undefined || id === null || String(id) === '' ? '' : `max:client:${String(id)}`;
	}

	const chat = update?.message?.chat || update?.callback_query?.message?.chat || {};
	if (chat.id === undefined || chat.id === null || String(chat.id) === '') {
		return '';
	}

	const scope = /^[a-z0-9-]{1,50}$/.test(String(telegramSiteKey || '').trim().toLowerCase())
		? `${String(telegramSiteKey).trim().toLowerCase()}:`
		: '';
	return chat.type === 'supergroup'
		? `telegram:${scope}group:${String(chat.id)}`
		: `telegram:${scope}client:${String(chat.id)}`;
}

export function getRouteAuthorization(siteKey, value) {
	if (!siteKey || !value) {
		return '';
	}
	try {
		const headers = JSON.parse(value);
		return headers && typeof headers === 'object' && !Array.isArray(headers) && typeof headers[siteKey] === 'string'
			? headers[siteKey].trim()
			: '';
	} catch {
		return '';
	}
}

export async function parseRegistrationToken(token, secret) {
	const parts = String(token || '').trim().split('.');
	if (parts.length !== 3 || parts[0] !== 'lcsite1' || !/^[a-f0-9]{64}$/.test(parts[2])) {
		return null;
	}
	const expected = await hmacHex(secret, `${parts[0]}.${parts[1]}`);
	if (!(await timingSafeEqual(expected, parts[2]))) {
		return null;
	}
	let data;
	try {
		data = JSON.parse(new TextDecoder().decode(base64urlDecode(parts[1])));
	} catch {
		return null;
	}
	const siteKey = typeof data?.site_key === 'string' ? data.site_key.trim().toLowerCase() : '';
	const siteUrl = normalizeSiteUrl(data?.site_url);
	if (data?.v !== 1 || !/^[a-z0-9-]{1,50}$/.test(siteKey) || !siteUrl) {
		return null;
	}

	return { v: 1, site_key: siteKey, site_url: siteUrl };
}

export async function deriveSiteSecret(registrationSecret, siteKey, siteUrl) {
	return hmacHex(registrationSecret, `lead-crm-relay\n${String(siteKey).trim().toLowerCase()}\n${normalizeSiteUrl(siteUrl)}`);
}

export async function deriveGudokToken(registrationSecret, siteKey, siteUrl) {
	const normalizedKey = String(siteKey || '').trim().toLowerCase();
	const normalizedUrl = normalizeSiteUrl(siteUrl);
	if (!registrationSecret || !/^[a-z0-9-]{1,50}$/.test(normalizedKey) || !normalizedUrl) {
		return '';
	}

	return hmacHex(registrationSecret, `lead-crm-gudok\n${normalizedKey}\n${normalizedUrl}`);
}

export async function deriveTelegramWebhookSecret(registrationSecret, siteKey) {
	const normalizedKey = String(siteKey || '').trim().toLowerCase();
	if (!registrationSecret || !/^[a-z0-9-]{1,50}$/.test(normalizedKey)) {
		return '';
	}

	return hmacHex(registrationSecret, `lead-crm-telegram-webhook\n${normalizedKey}`);
}

export async function signRelayRequest(siteSecret, siteKey, timestamp, method, path, body = '') {
	const pathname = normalizePath(path);
	const bodyHash = await sha256Hex(body);
	const canonical = `${timestamp}\n${String(method).toUpperCase()}\n${pathname}\n${bodyHash}`;

	return {
		'X-Lead-CRM-Site': siteKey,
		'X-Lead-CRM-Timestamp': String(timestamp),
		'X-Lead-CRM-Signature': await hmacHex(siteSecret, canonical),
	};
}

export function normalizeSiteUrl(value) {
	try {
		const url = new URL(String(value || '').trim());
		if (url.protocol !== 'https:' || url.username || url.password || url.search || url.hash) {
			return '';
		}
		return `${url.origin}${url.pathname.replace(/\/+$/, '')}`;
	} catch {
		return '';
	}
}

async function hmacHex(secret, value) {
	const encoder = new TextEncoder();
	const key = await crypto.subtle.importKey('raw', encoder.encode(String(secret)), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
	const signature = await crypto.subtle.sign('HMAC', key, encoder.encode(String(value)));
	return bytesToHex(new Uint8Array(signature));
}

async function sha256Hex(value) {
	const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(String(value)));
	return bytesToHex(new Uint8Array(digest));
}

async function timingSafeEqual(left, right) {
	const [leftHash, rightHash] = await Promise.all([sha256Hex(left), sha256Hex(right)]);
	let difference = 0;
	for (let index = 0; index < leftHash.length; index += 1) {
		difference |= leftHash.charCodeAt(index) ^ rightHash.charCodeAt(index);
	}
	return difference === 0;
}

function normalizePath(value) {
	try {
		const url = new URL(String(value), 'https://relay.invalid');
		return `/${url.pathname.replace(/^\/+/, '')}`;
	} catch {
		return '/';
	}
}

function base64urlDecode(value) {
	const normalized = String(value).replace(/-/g, '+').replace(/_/g, '/');
	const padded = normalized + '='.repeat((4 - normalized.length % 4) % 4);
	const binary = atob(padded);
	return Uint8Array.from(binary, (character) => character.charCodeAt(0));
}

function bytesToHex(bytes) {
	return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
}
