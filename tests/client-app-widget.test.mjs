import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const widget = require('../assets/js/client-app-widget.js');

function createMockStorage() {
	const store = new Map();
	return {
		getItem(key) {
			return store.has(key) ? store.get(key) : null;
		},
		setItem(key, value) {
			store.set(key, String(value));
		},
		removeItem(key) {
			store.delete(key);
		},
		_store: store,
	};
}

function createMockElement(tagName, ownerDocument) {
	const attrs = new Map();
	const children = [];
	const el = {
		tagName: tagName.toUpperCase(),
		className: '',
		ownerDocument,
		children,
		_textContent: '',
		get textContent() {
			if (children.length === 0) return this._textContent;
			return children.map((c) => c.textContent).join('');
		},
		set textContent(val) {
			children.length = 0;
			this._textContent = String(val);
		},
		get firstChild() {
			return children[0] || null;
		},
		appendChild(child) {
			children.push(child);
			return child;
		},
		removeChild(child) {
			const idx = children.indexOf(child);
			if (idx >= 0) children.splice(idx, 1);
			return child;
		},
		setAttribute(k, v) {
			attrs.set(k, String(v));
		},
		getAttribute(k) {
			return attrs.has(k) ? attrs.get(k) : null;
		},
		querySelector(selector) {
			if (selector === '.apiclay-widget-body') {
				return children.find((c) => c.className === 'apiclay-widget-body') || null;
			}
			return null;
		},
	};
	return el;
}

function createMockDocument() {
	const doc = {
		createElement(tag) {
			return createMockElement(tag, doc);
		},
	};
	return doc;
}

function makeJsonResponse(status, body, contentType = 'application/json') {
	const text = typeof body === 'string' ? body : JSON.stringify(body);
	return {
		ok: status >= 200 && status < 300,
		status,
		headers: {
			get(name) {
				return name.toLowerCase() === 'content-type' ? contentType : null;
			},
		},
		async json() {
			return JSON.parse(text);
		},
		async text() {
			return text;
		},
	};
}

beforeEach(() => {
	widget.resetSharedClients();
});

test('validateAppId accepts public app_* IDs and strictly rejects secret apiclay_* keys', () => {
	assert.equal(widget.validateAppId('app_recipes_web_01'), 'app_recipes_web_01');
	assert.throws(() => widget.validateAppId('apiclay_live_secret_123'), /Secret API keys/);
	assert.throws(() => widget.validateAppId('APICLAY_UPPER'), /Secret API keys/);
	assert.throws(() => widget.validateAppId('invalid_id'), /must match/);
	assert.throws(() => widget.validateAppId(''), /must match/);
});

test('validateRoute blocks traversal, query injection, percent-encoded bypasses, and apiclay/* platform routes', () => {
	assert.equal(widget.validateRoute('/recipeapi/search/'), 'recipeapi/search');
	assert.throws(() => widget.validateRoute('recipeapi/../admin/secret'), /traversal/);
	assert.throws(() => widget.validateRoute('recipeapi/%2e%2e/secret'), /disallowed/);
	assert.throws(() => widget.validateRoute('recipeapi/search?foo=bar'), /must not contain/);
	assert.throws(() => widget.validateRoute('recipeapi/search#frag'), /must not contain/);
	assert.throws(() => widget.validateRoute('single'), /vendor\/path/);
	assert.throws(() => widget.validateRoute('apiclay/extract'), /vendor APIs only/);
	assert.throws(() => widget.validateRoute('APICLAY/runs/123'), /vendor APIs only/);
});

test('validateBaseUrl enforces HTTPS and rejects credentials or query params', () => {
	assert.equal(widget.validateBaseUrl('https://api.apiclay.com/'), 'https://api.apiclay.com');
	assert.throws(() => widget.validateBaseUrl('http://api.apiclay.com'), /https:\/\//);
	assert.throws(() => widget.validateBaseUrl('https://user:pass@api.apiclay.com'), /credentials/);
});

test('createBrowserClient registers device pass, caches in storage, and sends Bearer pass to /v1/api/<route>', async () => {
	const calls = [];
	const storage = createMockStorage();
	let nowMs = 1_700_000_000_000;

	const fetchImpl = async (url, init) => {
		calls.push({ url, init });
		if (url.endsWith('/v1/client-apps/device')) {
			return makeJsonResponse(200, {
				pass: 'pass_jwt_1',
				device_id: 'dev_1',
				expires_at: Math.floor(nowMs / 1000) + 7 * 86400,
				per_second_limit: 5,
			});
		}
		if (url.includes('/v1/api/recipeapi/search')) {
			assert.equal(init.headers.Authorization, 'Bearer pass_jwt_1');
			assert.equal(init.headers['X-ApiClay-App-Version'], 'wp-1.0.0');
			return makeJsonResponse(200, { results: [{ title: 'Paneer Tikka' }] });
		}
		throw new Error(`Unexpected URL: ${url}`);
	};

	const client = widget.createBrowserClient({
		appId: 'app_recipes_1',
		appVersion: 'wp-1.0.0',
		fetchImpl,
		storage,
		clockMs: () => nowMs,
	});

	const first = await client.call('recipeapi/search', { q: 'paneer' });
	assert.deepEqual(first, { results: [{ title: 'Paneer Tikka' }] });
	assert.equal(calls.length, 2);
	assert.equal(calls[0].url, 'https://api.apiclay.com/v1/client-apps/device');
	assert.equal(calls[0].init.headers['X-ApiClay-App-Id'], 'app_recipes_1');
	assert.equal(calls[1].url, 'https://api.apiclay.com/v1/api/recipeapi/search?q=paneer');

	// Second call reuses cached pass without re-registering device.
	nowMs += 1000;
	await client.call('recipeapi/search', { q: 'dal' });
	assert.equal(calls.length, 3);
	assert.equal(calls[2].url, 'https://api.apiclay.com/v1/api/recipeapi/search?q=dal');
});

test('createBrowserClient swaps pass within 24h of expiry and recovers from PASS_EXPIRED', async () => {
	const storage = createMockStorage();
	let nowMs = 1_700_000_000_000;
	let swapped = false;
	let dataAttempt = 0;

	// Seed a pass expiring in 12 hours (< 24h swap window).
	storage.setItem(
		'apiclay_pass_v1:app_swap_1@https://api.apiclay.com',
		JSON.stringify({
			pass: 'old_pass',
			deviceId: 'dev_old',
			expiresAt: Math.floor(nowMs / 1000) + 12 * 3600,
			perSecondLimit: 5,
		})
	);

	const fetchImpl = async (url, init) => {
		if (url.endsWith('/v1/client-apps/swap')) {
			swapped = true;
			assert.equal(init.headers.Authorization, 'Bearer old_pass');
			return makeJsonResponse(200, {
				pass: 'swapped_pass',
				device_id: 'dev_old',
				expires_at: Math.floor(nowMs / 1000) + 7 * 86400,
				per_second_limit: 5,
			});
		}
		if (url.endsWith('/v1/client-apps/device')) {
			return makeJsonResponse(200, {
				pass: 'fresh_pass',
				device_id: 'dev_new',
				expires_at: Math.floor(nowMs / 1000) + 7 * 86400,
				per_second_limit: 5,
			});
		}
		if (url.includes('/v1/api/weather/now')) {
			dataAttempt++;
			if (dataAttempt === 1) {
				assert.equal(init.headers.Authorization, 'Bearer swapped_pass');
				return makeJsonResponse(401, { code: 'PASS_EXPIRED', message: 'Expired' });
			}
			assert.equal(init.headers.Authorization, 'Bearer fresh_pass');
			return makeJsonResponse(200, { temp: 24 });
		}
		throw new Error(`Unexpected URL: ${url}`);
	};

	const client = widget.createBrowserClient({
		appId: 'app_swap_1',
		fetchImpl,
		storage,
		clockMs: () => nowMs,
	});

	const data = await client.call('weather/now');
	assert.equal(swapped, true);
	assert.equal(dataAttempt, 2);
	assert.deepEqual(data, { temp: 24 });
});

test('mountWidget renders XSS payloads safely via textContent and handles INSUFFICIENT_BALANCE', async () => {
	const doc = createMockDocument();
	const container = doc.createElement('div');
	const bodyEl = doc.createElement('div');
	bodyEl.className = 'apiclay-widget-body';
	container.appendChild(bodyEl);

	container.setAttribute('data-apiclay-app-id', 'app_widget_xss');
	container.setAttribute('data-apiclay-route', 'news/headlines');
	container.setAttribute('data-apiclay-field', 'items');
	container.setAttribute('data-apiclay-template', 'list');

	const fetchImpl = async (url) => {
		if (url.endsWith('/v1/client-apps/device')) {
			return makeJsonResponse(200, {
				pass: 'pass_ok',
				device_id: 'dev_x',
				expires_at: Math.floor(Date.now() / 1000) + 86400 * 7,
				per_second_limit: 10,
			});
		}
		return makeJsonResponse(200, {
			items: [{ title: '<script>alert(1)</script>Headline' }],
		});
	};

	const res = await widget.mountWidget(container, {
		document: doc,
		fetchImpl,
		storage: createMockStorage(),
		disableInterval: true,
	});
	assert.equal(res.ok, true);
	assert.equal(bodyEl.children[0].tagName, 'UL');
	assert.equal(bodyEl.children[0].children[0].tagName, 'LI');
	assert.equal(bodyEl.children[0].children[0].textContent, '<script>alert(1)</script>Headline');

	// Verify 402 INSUFFICIENT_BALANCE yields friendly non-leaky message.
	const container2 = doc.createElement('div');
	const bodyEl2 = doc.createElement('div');
	bodyEl2.className = 'apiclay-widget-body';
	container2.appendChild(bodyEl2);
	container2.setAttribute('data-apiclay-app-id', 'app_widget_402');
	container2.setAttribute('data-apiclay-route', 'news/headlines');

	const res2 = await widget.mountWidget(container2, {
		document: doc,
		fetchImpl: async (url) => {
			if (url.endsWith('/v1/client-apps/device')) {
				return makeJsonResponse(200, {
					pass: 'pass_402',
					device_id: 'dev_402',
					expires_at: Math.floor(Date.now() / 1000) + 86400 * 7,
					per_second_limit: 10,
				});
			}
			return makeJsonResponse(402, { code: 'INSUFFICIENT_BALANCE', message: 'Low credits' });
		},
		storage: createMockStorage(),
		disableInterval: true,
	});
	assert.equal(res2.ok, false);
	assert.equal(res2.error.code, 'INSUFFICIENT_BALANCE');
	assert.equal(bodyEl2.textContent, 'Service temporarily unavailable');
});

test('mountWidget refuses secret apiclay_* keys before any network request', async () => {
	const doc = createMockDocument();
	const container = doc.createElement('div');
	const bodyEl = doc.createElement('div');
	bodyEl.className = 'apiclay-widget-body';
	container.appendChild(bodyEl);
	container.setAttribute('data-apiclay-app-id', 'apiclay_leaked_secret');
	container.setAttribute('data-apiclay-route', 'news/top');

	let fetchCalled = false;
	const res = await widget.mountWidget(container, {
		document: doc,
		fetchImpl: async () => {
			fetchCalled = true;
			throw new Error('Should never fetch with secret key');
		},
		storage: createMockStorage(),
		disableInterval: true,
	});

	assert.equal(res.ok, false);
	assert.equal(fetchCalled, false);
	assert.match(bodyEl.textContent, /Secret API keys/);
});

test('createBrowserClient enforces 256 KB body limit and mountWidget ignores array data-apiclay-params', async () => {
	let fetchCalled = false;
	const client = widget.createBrowserClient({
		appId: 'app_limit_check',
		fetchImpl: async () => {
			fetchCalled = true;
			throw new Error('Should reject oversized body before fetch');
		},
		storage: createMockStorage(),
	});

	await assert.rejects(
		() => client.call('vendor/upload', { blob: 'a'.repeat(256 * 1024 + 10) }, { method: 'POST' }),
		(err) => err && err.code === 'BODY_TOO_LARGE' && err.status === 413
	);
	assert.equal(fetchCalled, false);

	// Verify mountWidget ignores JSON array in data-apiclay-params and calls cleanly without ?0=...
	const doc = createMockDocument();
	const container = doc.createElement('div');
	const bodyEl = doc.createElement('div');
	bodyEl.className = 'apiclay-widget-body';
	container.appendChild(bodyEl);
	container.setAttribute('data-apiclay-app-id', 'app_array_params');
	container.setAttribute('data-apiclay-route', 'weather/now');
	container.setAttribute('data-apiclay-params', '["not","an","object"]');

	let requestedUrl = '';
	const res = await widget.mountWidget(container, {
		document: doc,
		fetchImpl: async (url) => {
			if (url.endsWith('/v1/client-apps/device')) {
				return makeJsonResponse(200, {
					pass: 'pass_arr',
					device_id: 'dev_arr',
					expires_at: Math.floor(Date.now() / 1000) + 86400 * 7,
					per_second_limit: 10,
				});
			}
			requestedUrl = url;
			return makeJsonResponse(200, { ok: true });
		},
		storage: createMockStorage(),
		disableInterval: true,
	});
	assert.equal(res.ok, true);
	assert.equal(requestedUrl, 'https://api.apiclay.com/v1/api/weather/now');
});

test('createBrowserClient delegates to vendored @apiclay/web for ATTESTATION_REQUIRED handling, DEVICE_UNKNOWN recovery, fatal swap 403, and 503 retries', async () => {
	assert.equal(widget.SDK_VERSION, '1.0.3');

	// 1. ATTESTATION_REQUIRED clears stored pass and surfaces ATTESTATION_REQUIRED cleanly in browsers.
	const storage1 = createMockStorage();
	let nowMs = 1_700_000_000_000;
	const client1 = widget.createBrowserClient({
		appId: 'app_attest_wp',
		fetchImpl: async (url) => {
			if (url.endsWith('/v1/client-apps/device')) {
				return makeJsonResponse(200, {
					pass: 'pass_stale',
					device_id: 'dev_1',
					expires_at: Math.floor(nowMs / 1000) + 7 * 86400,
					per_second_limit: 20,
				});
			}
			return makeJsonResponse(403, { code: 'ATTESTATION_REQUIRED', message: 'Re-attest required' });
		},
		storage: storage1,
		clockMs: () => nowMs,
	});
	await assert.rejects(
		() => client1.call('vendor/ping'),
		(err) => err && err.code === 'ATTESTATION_REQUIRED' && err.status === 403
	);
	assert.equal(storage1.getItem('apiclay_pass_v1:app_attest_wp@https://api.apiclay.com'), null);
	client1.stop();

	// 2. DEVICE_UNKNOWN triggers clear + automatic /v1/client-apps/device re-registration recovery.
	let deviceCalls = 0;
	let routeCalls = 0;
	const client1b = widget.createBrowserClient({
		appId: 'app_recover_wp',
		fetchImpl: async (url) => {
			if (url.endsWith('/v1/client-apps/device')) {
				deviceCalls += 1;
				return makeJsonResponse(200, {
					pass: `pass_${deviceCalls}`,
					device_id: `dev_${deviceCalls}`,
					expires_at: Math.floor(nowMs / 1000) + 7 * 86400,
					per_second_limit: 20,
				});
			}
			routeCalls += 1;
			if (routeCalls === 1) {
				return makeJsonResponse(401, { code: 'DEVICE_UNKNOWN', message: 'Unknown device' });
			}
			return makeJsonResponse(200, { recovered: true });
		},
		storage: createMockStorage(),
		clockMs: () => nowMs,
	});
	const recovered = await client1b.call('vendor/ping');
	assert.deepEqual(recovered, { recovered: true });
	assert.equal(deviceCalls, 2);
	client1b.stop();

	// 2. Fatal 403 APP_PAUSED on swap propagates immediately instead of silently swallowing.
	const storage2 = createMockStorage();
	storage2.setItem(
		'apiclay_pass_v1:app_paused_wp@https://api.apiclay.com',
		JSON.stringify({
			pass: 'expiring_pass',
			deviceId: 'dev_old',
			expiresAt: Math.floor(nowMs / 1000) + 3600,
			perSecondLimit: 10,
		})
	);
	const client2 = widget.createBrowserClient({
		appId: 'app_paused_wp',
		fetchImpl: async (url) => {
			if (url.endsWith('/v1/client-apps/swap')) {
				return makeJsonResponse(403, { code: 'APP_PAUSED', message: 'App is paused' });
			}
			throw new Error(`Unexpected call after APP_PAUSED: ${url}`);
		},
		storage: storage2,
		clockMs: () => nowMs,
	});
	await assert.rejects(
		() => client2.call('vendor/ping'),
		(err) => err && err.code === 'APP_PAUSED' && err.status === 403
	);
	client2.stop();

	// 3. Transient 503 on GET retries automatically via @apiclay/web.
	let retryAttempts = 0;
	const client3 = widget.createBrowserClient({
		appId: 'app_retry_wp',
		fetchImpl: async (url) => {
			if (url.endsWith('/v1/client-apps/device')) {
				return makeJsonResponse(200, {
					pass: 'pass_retry',
					device_id: 'dev_retry',
					expires_at: Math.floor(nowMs / 1000) + 7 * 86400,
					per_second_limit: 50,
				});
			}
			retryAttempts += 1;
			if (retryAttempts === 1) {
				return makeJsonResponse(503, { code: 'UPSTREAM_UNAVAILABLE', message: 'Try again' });
			}
			return makeJsonResponse(200, { retried: true });
		},
		storage: createMockStorage(),
		clockMs: () => nowMs,
		random: () => 0,
	});
	const retryRes = await client3.call('vendor/ping');
	assert.deepEqual(retryRes, { retried: true });
	assert.equal(retryAttempts, 2);
	client3.stop();
});

test('mountWidget neutrally masks owner-only APP_PAUSED and ACCOUNT_INACTIVE errors for site visitors', async () => {
	for (const code of ['APP_PAUSED', 'ACCOUNT_INACTIVE']) {
		const doc = createMockDocument();
		const container = doc.createElement('div');
		const bodyEl = doc.createElement('div');
		bodyEl.className = 'apiclay-widget-body';
		container.appendChild(bodyEl);
		container.setAttribute('data-apiclay-app-id', 'app_masked_err');
		container.setAttribute('data-apiclay-route', 'news/headlines');

		const res = await widget.mountWidget(container, {
			document: doc,
			fetchImpl: async (url) => {
				if (url.endsWith('/v1/client-apps/device')) {
					return makeJsonResponse(403, { code, message: 'Internal owner account detail' });
				}
				throw new Error(`Unexpected URL: ${url}`);
			},
			storage: createMockStorage(),
			disableInterval: true,
		});
		assert.equal(res.ok, false);
		assert.equal(bodyEl.textContent, 'Service temporarily unavailable');
	}
});

test('mountWidget reads JSON that an API labels as plain text, and leaves real text alone', async () => {
	const mount = async (body, template, text) => {
		widget.resetSharedClients();
		const doc = createMockDocument();
		doc.createElement = (tag) => {
			const el = createMockElement(tag, doc);
			el.replaceChildren = function () { this.children.length = 0; };
			return el;
		};
		const el = doc.createElement('div');
		el.setAttribute('data-apiclay-app-id', 'app_weather_web_01');
		el.setAttribute('data-apiclay-route', 'weatherapi/weather');
		el.setAttribute('data-apiclay-template', template);
		el.setAttribute('data-apiclay-text', text);
		const result = await widget.mountWidget(el, {
			document: doc,
			storage: null,
			disableInterval: true,
			fetchImpl: async (url) => url.endsWith('/v1/client-apps/device')
				? makeJsonResponse(200, { pass: 'p', device_id: 'd', expires_at: Math.floor(Date.now() / 1000) + 7 * 86400, per_second_limit: 5 })
				: makeJsonResponse(200, body, 'text/plain; charset=utf-8'),
		});
		assert.equal(result.ok, true);
		return el.textContent;
	};
	const weather = { current_condition: [{ temp_C: '5', weatherDesc: [{ value: 'Partly cloudy' }] }] };
	assert.equal(await mount(weather, 'template', 'It is {current_condition.0.temp_C} °C. {current_condition.0.weatherDesc.0.value}.'), 'It is 5 °C. Partly cloudy.');
	assert.equal(await mount('Partly cloudy', 'auto', ''), 'Partly cloudy');
	assert.equal(await mount('[not json', 'auto', ''), '[not json');
});
