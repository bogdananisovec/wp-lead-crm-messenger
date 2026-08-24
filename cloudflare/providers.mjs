const TELEGRAM_METHODS = new Set(['createForumTopic', 'sendMessage', 'editMessageText', 'pinChatMessage', 'answerCallbackQuery']);
const TELEGRAM_MANAGEMENT_METHODS = new Set(['setWebhook', 'getWebhookInfo']);

export async function executeProvider(job, env, fetchImpl = fetch, options = {}) {
	try {
		if (job?.channel === 'telegram') {
			return await executeTelegram(job, env, fetchImpl, options.siteKey || '');
		}
		if (job?.channel === 'max') {
			return await executeMax(job, env, fetchImpl);
		}
		if (job?.channel === 'metrika') {
			return await executeMetrika(job, env, fetchImpl);
		}
		return { ok: false, error: 'unsupported_channel' };
	} catch (error) {
		return { ok: false, error: cleanError(error?.message || 'provider_unreachable') };
	}
}

export async function executeTelegramManagement(operation, payload, env, fetchImpl = fetch, siteKey = '') {
	if (!TELEGRAM_MANAGEMENT_METHODS.has(operation)) {
		return { ok: false, error: 'telegram_management_operation_not_allowed' };
	}
	return executeTelegramRequest(operation, payload, env, fetchImpl, siteKey);
}

async function executeTelegram(job, env, fetchImpl, siteKey) {
	if (!TELEGRAM_METHODS.has(job?.operation)) {
		return { ok: false, error: 'telegram_operation_not_allowed' };
	}
	return executeTelegramRequest(job.operation, job.payload || {}, env, fetchImpl, siteKey);
}

async function executeTelegramRequest(operation, payload, env, fetchImpl, siteKey) {
	const token = telegramToken(env, siteKey);
	if (!token) {
		return { ok: false, error: 'telegram_token_missing' };
	}
	const response = await fetchImpl(`https://api.telegram.org/bot${token}/${operation}`, {
		method: 'POST',
		headers: { 'content-type': 'application/json; charset=utf-8' },
		body: JSON.stringify(payload),
	});
	const data = await safeJson(response);
	if (!response.ok || !data?.ok) {
		return { ok: false, error: cleanError(data?.description || `telegram_http_${response.status}`) };
	}
	return { ok: true, result: data.result === undefined ? {} : data.result };
}

function telegramToken(env, siteKey) {
	const normalizedSiteKey = String(siteKey || '').trim().toLowerCase();
	if (normalizedSiteKey && env.TELEGRAM_BOT_TOKENS_JSON) {
		try {
			const tokens = JSON.parse(String(env.TELEGRAM_BOT_TOKENS_JSON));
			if (tokens && typeof tokens === 'object' && !Array.isArray(tokens)) {
				const scoped = cleanToken(tokens[normalizedSiteKey]);
				if (scoped) {
					return scoped;
				}
			}
		} catch {
			// Invalid optional mapping must not break the established default bot.
		}
	}
	return cleanToken(env.TELEGRAM_BOT_TOKEN);
}

async function executeMax(job, env, fetchImpl) {
	if (job?.operation !== 'sendMessage') {
		return { ok: false, error: 'max_operation_not_allowed' };
	}
	const token = cleanToken(env.MAX_BOT_TOKEN);
	if (!token) {
		return { ok: false, error: 'max_token_missing' };
	}
	const chatId = String(job?.payload?.chat_id || '');
	if (!chatId) {
		return { ok: false, error: 'max_chat_missing' };
	}
	const response = await fetchImpl(`https://platform-api.max.ru/messages?chat_id=${encodeURIComponent(chatId)}`, {
		method: 'POST',
		headers: { authorization: token, 'content-type': 'application/json; charset=utf-8' },
		body: JSON.stringify({ text: String(job?.payload?.text || '').slice(0, 4000) }),
	});
	const data = await safeJson(response);
	if (!response.ok) {
		return { ok: false, error: cleanError(data?.message || data?.error || `max_http_${response.status}`) };
	}
	return { ok: true, result: data && typeof data === 'object' ? data : {} };
}

async function executeMetrika(job, env, fetchImpl) {
	if (job?.operation !== 'offlineConversion') {
		return { ok: false, error: 'metrika_operation_not_allowed' };
	}
	const token = cleanToken(env.YANDEX_METRIKA_WRITE_TOKEN);
	if (!token) {
		return { ok: false, error: 'metrika_write_token_missing' };
	}
	const counterId = String(job?.payload?.counter_id || '');
	const clientId = String(job?.payload?.client_id || '');
	const target = String(job?.payload?.target || '');
	const dateTime = Math.floor(Number(job?.payload?.date_time || 0));
	if (!/^\d{5,12}$/.test(counterId) || !/^[A-Za-z0-9._-]{1,128}$/.test(clientId) || !/^[A-Za-z0-9_-]{1,100}$/.test(target)) {
		return { ok: false, error: 'metrika_payload_invalid' };
	}
	if (!Number.isSafeInteger(dateTime) || dateTime < 1 || dateTime > Math.floor(Date.now() / 1000)) {
		return { ok: false, error: 'metrika_datetime_invalid' };
	}

	const csv = `ClientId,Target,DateTime\r\n${clientId},${target},${dateTime}\r\n`;
	const form = new FormData();
	form.append('file', new Blob([csv], { type: 'text/csv;charset=utf-8' }), `lead-crm-${dateTime}.csv`);
	const response = await fetchImpl(
		`https://api-metrika.yandex.net/management/v1/counter/${counterId}/offline_conversions/upload?type=BASIC&comment=LeadCRM`,
		{
			method: 'POST',
			headers: { authorization: `OAuth ${token}` },
			body: form,
		}
	);
	const data = await safeJson(response);
	if (!response.ok || !data?.uploading) {
		return { ok: false, error: metrikaError(data, response.status) };
	}

	return {
		ok: true,
		result: {
			upload_id: Number(data.uploading.id || 0),
			status: String(data.uploading.status || ''),
			source_quantity: Number(data.uploading.source_quantity || 0),
			line_quantity: Number(data.uploading.line_quantity || 0),
		},
	};
}

function cleanToken(value) {
	return String(value || '').replace(/^\uFEFF/, '').trim();
}

async function safeJson(response) {
	try {
		return await response.json();
	} catch {
		return null;
	}
}

function cleanError(value) {
	return String(value).replace(/bot[A-Za-z0-9:_-]+/gi, 'bot[redacted]').slice(0, 1000);
}

function metrikaError(data, status) {
	const first = Array.isArray(data?.errors) ? data.errors[0] : null;
	return cleanError(first?.message || data?.message || data?.error || `metrika_http_${status}`);
}
