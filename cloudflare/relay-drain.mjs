import { signRelayRequest } from './router.mjs';
import { executeProvider } from './providers.mjs';

const MAX_JOBS = 20;
const MAX_ROUNDS = 3;
const MAX_RUNTIME_MS = 20000;

export async function drainSite(siteKey, env, options = {}) {
	const fetchImpl = options.fetchImpl || fetch;
	const execute = options.executeProvider || executeProvider;
	const route = options.route || await readRecord(env, `site:${siteKey}`);
	if (!route?.relay_secret || !route?.site_url) {
		return { ok: false, skipped: 'not_relay' };
	}
	const started = Date.now();
	const leaseId = `worker-${crypto.randomUUID()}`;
	let processed = 0;
	for (let round = 0; round < MAX_ROUNDS && Date.now() - started < MAX_RUNTIME_MS; round += 1) {
		const leaseBody = JSON.stringify({ limit: MAX_JOBS, lease_id: leaseId });
		const leasePath = '/wp-json/lead-crm/v1/relay/lease';
		const leaseResponse = await signedFetch(fetchImpl, route, siteKey, leasePath, leaseBody);
		if (!leaseResponse?.ok) {
			return { ok: false, error: `lease_http_${leaseResponse?.status || 0}`, processed };
		}
		const leased = await safeJson(leaseResponse);
		const jobs = Array.isArray(leased?.jobs) ? leased.jobs.slice(0, MAX_JOBS) : [];
		if (!jobs.length) {
			break;
		}
		for (const job of jobs) {
			if (Date.now() - started >= MAX_RUNTIME_MS) {
				break;
			}
			const completedKey = `job:${siteKey}:${job.uuid}`;
			let outcome = await readRecord(env, completedKey);
			if (!outcome) {
				outcome = await execute(job, env, fetchImpl, { siteKey });
				if (outcome?.ok) {
					await writeRecord(env, completedKey, outcome);
				}
			}
			const resultBody = JSON.stringify({
				uuid: job.uuid,
				lease_id: leaseId,
				ok: Boolean(outcome?.ok),
				result: outcome?.ok && outcome?.result && typeof outcome.result === 'object' ? outcome.result : {},
				error: outcome?.ok ? '' : String(outcome?.error || 'provider_failed'),
			});
			await signedFetch(fetchImpl, route, siteKey, '/wp-json/lead-crm/v1/relay/result', resultBody);
			processed += 1;
		}
	}

	return { ok: true, processed };
}

export async function drainRegisteredSites(env, options = {}) {
	const sites = await readRecord(env, 'registry:sites');
	const keys = Array.isArray(sites) ? sites.slice(0, 100) : [];
	const results = [];
	for (const siteKey of keys) {
		results.push(await drainSite(siteKey, env, options));
	}
	return results;
}

async function signedFetch(fetchImpl, route, siteKey, path, body) {
	const timestamp = Math.floor(Date.now() / 1000);
	const headers = await signRelayRequest(route.relay_secret, siteKey, timestamp, 'POST', path, body);
	headers['content-type'] = 'application/json; charset=utf-8';
	return fetchImpl(`${route.site_url}${path}`, { method: 'POST', headers, body });
}

async function safeJson(response) {
	try {
		return await response.json();
	} catch {
		return null;
	}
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
