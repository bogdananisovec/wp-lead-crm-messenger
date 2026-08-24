import { DurableObject } from 'cloudflare:workers';
import handler from './worker-handler.mjs';

export class RouteRecord extends DurableObject {
	async read() {
		return await this.ctx.storage.get('value') ?? null;
	}

	async write(value) {
		await this.ctx.storage.put('value', value);
		return true;
	}
}

export default handler;
