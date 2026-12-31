import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

/*
 * Runs the real tools.js with a small page and a small store. The PHP side is played by `answer()`:
 * its own rules are tested in run-tests.php.
 */

class Node {
	constructor(tag) {
		this.tagName = tag.toUpperCase();
		this.childNodes = [];
		this.attrs = {};
		this.dataset = {};
		this.listeners = {};
		this.parentNode = null;
		this.hidden = false;
		this.disabled = false;
		this.className = '';
		this.classList = { remove() {}, add() {} };
		this.own = '';
		this.raw = '';
	}
	get children() { return this.childNodes.filter((c) => c instanceof Node); }
	get textContent() { return this.childNodes.length ? this.childNodes.map((c) => (c instanceof Node ? c.textContent : c)).join('') : this.own; }
	set textContent(v) { this.childNodes = []; this.own = String(v); }
	get value() {
		if (this.tagName === 'OPTION') return this.raw;
		if (this.tagName !== 'SELECT') return this.raw;
		const picked = this.children.find((o) => o.picked) || this.children[0];
		return picked ? picked.raw : '';
	}
	set value(v) {
		if (this.tagName === 'SELECT') this.children.forEach((o) => { o.picked = o.raw === String(v); });
		else this.raw = String(v);
	}
	setAttribute(name, value) {
		if (name === 'hidden') this.hidden = true;
		else if (name === 'selected') this.picked = true;
		else if (name === 'class') this.className = value;
		else this.attrs[name] = String(value);
	}
	getAttribute(name) { return name in this.attrs ? this.attrs[name] : null; }
	removeAttribute(name) { delete this.attrs[name]; }
	append(...nodes) {
		for (const n of nodes) {
			if (n instanceof Node) n.parentNode = this;
			this.childNodes.push(n instanceof Node ? n : String(n));
		}
	}
	replaceChildren(...nodes) { this.childNodes = []; this.append(...nodes); }
	before(node) {
		node.parentNode = this.parentNode;
		if (this.parentNode) this.parentNode.childNodes.splice(this.parentNode.childNodes.indexOf(this), 0, node);
	}
	remove() { if (this.parentNode) this.parentNode.childNodes = this.parentNode.childNodes.filter((c) => c !== this); }
	addEventListener(name, fn) { (this.listeners[name] ||= []).push(fn); }
	dispatchEvent(ev) { for (const fn of this.listeners[ev.type] || []) fn({ ...ev, currentTarget: this, preventDefault() {} }); }
	all() { return this.children.flatMap((c) => [c, ...c.all()]); }
	querySelectorAll(sel) {
		const data = /^\[data-(\w+)\]$/.exec(sel);
		return this.all().filter((n) => (data ? n.dataset[data[1]] !== undefined || n.attrs['data-' + data[1]] !== undefined : false));
	}
	focus() {}
	scrollIntoView() {}
	closest() { return this; }
	getBoundingClientRect() { return { left: 0 }; }
}

const page = { features: { cost: true, barcode: true, brand: true, undo: false } };

async function open(answer, features = page.features) {
	const panel = new Node('div');
	const tab = new Node('button');
	new Node('div').append(tab);
	tab.dataset.tab = 'store';
	tab.setAttribute('aria-selected', 'true');
	const calls = [];
	const pickers = [];
	class FormData {
		constructor() { this.map = {}; }
		append(k, v) { this.map[k] = v; }
	}
	const context = {
		document: {
			createElement: (tag) => new Node(tag),
			getElementById: (id) => (id === 'ac-panel-store' ? panel : null),
			querySelectorAll: () => [tab],
			addEventListener() {},
			documentElement: { dir: 'ltr' },
			hidden: false,
		},
		FormData,
		fetch: async (_url, { body }) => {
			const tool = body.map.tool;
			const input = JSON.parse(body.map.input);
			calls.push({ tool, input });
			const base = { fill_jobs: { jobs: [] }, prices: { min_cost_per_request: 0.001, options: [] }, status: { balance: null, used: null, monitors: null } };
			let out;
			try {
				out = { success: true, data: tool in base ? base[tool] : await answer(tool, input, calls) };
			} catch (err) {
				if (err.network) throw err;
				out = { success: false, data: { code: err.code || '', message: err.message } };
			}
			return { json: async () => JSON.parse(JSON.stringify(out)) };
		},
		location: { href: 'https://shop.test/wp-admin/admin.php?page=apiclay' },
		history: { replaceState() {} },
		URL, Event: class { constructor(type) { this.type = type; } },
		CustomEvent: class {}, setTimeout, clearTimeout, console,
	};
	context.window = {
		apiclayTools: { nonce: 'n', ajaxUrl: '/ajax', connected: true, store: true, currency: 'USD', decimals: 2, capBytes: 1000000, postTypes: [], terms: { category: [['7', 'Tools']], tag: [], brand: [] }, undo: 0, update: features },
		wp: { i18n: {
			__: (t) => t,
			_n: (one, many, n) => (n === 1 ? one : many),
			sprintf: (t, ...args) => { let i = 0; return t.replace(/%(?:(\d+)\$)?[sd]/g, (_all, at) => String(args[at ? at - 1 : i++])); },
		} },
		ApiClayPicker: { attach: (o) => pickers.push(o) },
	};
	vm.runInNewContext(fs.readFileSync(new URL('../assets/js/tools.js', import.meta.url), 'utf8'), context);
	const card = panel.children.find((c) => c.children[0]?.textContent === 'Update existing products');
	assert.ok(card, 'the card is in the WooCommerce tab');
	const visible = (n) => { for (let at = n; at && at !== card; at = at.parentNode) if (at.hidden) return false; return true; };
	const settle = async () => {
		for (let quiet = 0; quiet < 5;) {
			await new Promise((r) => setTimeout(r, 1));
			quiet = card.all().some((n) => n.getAttribute('aria-busy') === 'true') ? 0 : quiet + 1;
		}
	};
	const ui = {
		card, calls, visible,
		used: (tool) => calls.filter((c) => c.tool === tool),
		button: (start) => card.all().find((n) => n.tagName === 'BUTTON' && n.textContent.startsWith(start) && visible(n)),
		async press(start) {
			const b = ui.button(start);
			assert.ok(b, `button "${start}" is shown`);
			assert.equal(b.disabled, false, `button "${start}" is enabled`);
			b.dispatchEvent({ type: 'click' });
			await settle();
		},
		fields: (label) => card.all().filter((n) => n.className.startsWith('ac-field') && !n.className.startsWith('ac-fields') && n.children[0].textContent === label && visible(n)).map((n) => n.children[1]),
		set(label, value, at = 0) {
			const f = ui.fields(label)[at];
			assert.ok(f, `field "${label}" is shown`);
			if (f.tagName === 'SELECT') assert.ok(f.children.some((o) => o.value === value), `"${label}" offers ${value}: ${f.children.map((o) => o.value)}`);
			f.value = value;
			f.dispatchEvent({ type: 'change' });
		},
		route(at, choice) { pickers.filter((p) => card.all().includes(p.input))[at].input.value = `${choice.vendor}/${choice.path}`; pickers.filter((p) => card.all().includes(p.input))[at].onPick(choice); },
		text: () => card.all().filter((n) => !n.children.length && visible(n)).map((n) => n.textContent).join('\n'),
		ticks: () => Object.fromEntries(card.all().filter((n) => n.className === 'ac-row').map((li) => [li.children[1].children[0].textContent, li.children[0].checked])),
	};
	await settle();
	return ui;
}

const OK = { method: 'GET', vendor: 'supplier', path: 'prices', fields: [], inputs: {}, body: null };

// A store with these codes. Plays update_find, and update_check with "new" as it was sent.
function store(codes, more = {}) {
	return (tool, input, calls) => {
		if (more[tool]) return more[tool](input, calls);
		if (tool === 'update_find') {
			const wanted = input.codes.map((c) => c.toLowerCase());
			return { found: codes.filter((c) => wanted.includes(c.code.toLowerCase())).map((c) => ({ parent: 0, sku: c.code, chosen: true, ...c })) };
		}
		if (tool === 'update_no_sku') return { total: 25, titles: ['Mug'] };
		if (tool === 'update_check') {
			return { items: input.items.map((i) => ({ id: i.id, title: 'P' + i.id, note: '', changes: i.values.map(([line, raw]) => ({ line, old: '1', new: String(raw), exact: String(raw), same: false, far: false })) })) };
		}
		if (tool === 'update_save') return { items: input.items.map((i) => ({ id: i.id, saved: i.values.length, problems: [] })) };
		throw new Error('unexpected ' + tool);
	};
}

async function listOf(products, codes, more = {}) {
	const ui = await open(store(codes, { call: () => ({ data: { currency: 'EUR', products } }), ...more }));
	ui.route(0, OK);
	await ui.press('Get data');
	return ui;
}

test('One list: codes match in any case, and what cannot be matched is listed and never sent', async () => {
	const ui = await listOf([
		{ sku: ' abc-1 ', cost: 10 }, { sku: 'GONE', cost: 1 }, { sku: 'TWO', cost: 2 }, { sku: 'DUP', cost: 3 }, { sku: 'dup', cost: 4 },
		{ sku: 'SAME', cost: 5 }, { sku: 'same', cost: 5 }, { cost: 6 }, { sku: 'NOCOST', cost: '' }, { sku: 77, cost: 7 },
	], [{ id: 1, code: 'ABC-1' }, { id: 2, code: 'two' }, { id: 3, code: 'TWO' }, { id: 4, code: 'DUP' }, { id: 5, code: 'SAME' }, { id: 6, code: 'NOCOST' }, { id: 7, code: '77' }]);
	assert.equal(ui.fields('Field with the SKU or barcode')[0].value, '["sku"]', 'the SKU field is found by its name');
	ui.set('From the answer', '["cost"]');
	ui.set('Save to', 'cost');
	await ui.press('Show old and new values');

	const [check] = ui.used('update_check');
	assert.deepEqual(check.input.lines, [{ target: 'cost', key: '', rule: { percent: '', amount: '', rate: '', ending: '' } }]);
	assert.deepEqual(check.input.items, [
		{ id: 1, values: [[0, 10, 'EUR']] }, { id: 5, values: [[0, 5, 'EUR']] }, { id: 7, values: [[0, 7, 'EUR']] },
	]);
	const text = ui.text();
	for (const words of ['Not in your store (1)', 'On more than one product in your store (1)', 'More than once in the new data, with different values (1)', 'Without a SKU or barcode (26)', 'No value in the new data (1)', 'And 24 more.']) {
		assert.ok(text.includes(words), words);
	}
	assert.equal(ui.used('call').length, 1);
});

test('Changing the lines or reading the same list again makes no second paid call, until the answers are forgotten', async () => {
	const ui = await listOf([{ sku: 'A', cost: 1, name: 'Cup' }], [{ id: 1, code: 'A' }]);
	ui.set('From the answer', '["cost"]');
	ui.set('Save to', 'cost');
	await ui.press('Show old and new values');
	ui.set('From the answer', '["name"]');
	ui.set('Save to', 'title');
	await ui.press('Show old and new values');
	await ui.press('Get data');
	assert.equal(ui.used('call').length, 1);
	assert.match(ui.text(), /not charged again/);
	await ui.press('Forget the answers');
	await ui.press('Reading them again uses credits');
	await ui.press('Get data');
	assert.equal(ui.used('call').length, 2);
});

test('Lines: each place once, each with its own price rule, and names with spaces work', async () => {
	const ui = await listOf([{ sku: 'A', 'Unit Price': '10', rrp: { amount: 20, currency: 'usd' } }], [{ id: 1, code: 'A' }]);
	ui.set('From the answer', '["Unit Price"]');
	ui.set('Save to', 'cost');
	await ui.press('Add another value');
	ui.set('From the answer', '["Unit Price"]', 1);
	ui.set('Save to', 'cost', 1);
	await ui.press('Show old and new values');
	assert.match(ui.text(), /"Buy price" is used in two lines/);
	assert.equal(ui.used('update_check').length, 0);

	ui.set('Save to', 'price', 1);
	ui.set('From the answer', '["rrp","amount"]', 1);
	ui.set('Add percent', '40', 1);
	ui.set('Price ending', '0.99', 1);
	await ui.press('Show old and new values');
	const { lines, items } = ui.used('update_check')[0].input;
	assert.equal(lines[0].rule.percent, '');
	assert.deepEqual([lines[1].target, lines[1].rule.percent, lines[1].rule.ending], ['price', '40', '0.99']);
	assert.deepEqual(items[0].values, [[0, '10', 'EUR'], [1, 20, 'USD']]);
});

test('A title from sizes goes to the product only when all sizes agree', async () => {
	const ui = await listOf([
		{ sku: 'S', name: 'Shirt', price: 1 }, { sku: 'M', name: ' Shirt', price: 2 },
		{ sku: 'R', name: 'Red cap', price: 3 }, { sku: 'B', name: 'Blue cap', price: 4 },
		{ sku: 'OWN', name: 'Bag', price: 5 }, { sku: 'OWN-1', name: 'Bag, small', price: 6 },
	], [{ id: 11, parent: 10, code: 'S' }, { id: 12, parent: 10, code: 'M' }, { id: 21, parent: 20, code: 'R' }, { id: 22, parent: 20, code: 'B' }, { id: 30, code: 'OWN' }, { id: 31, parent: 30, code: 'OWN-1' }]);
	ui.set('From the answer', '["name"]');
	ui.set('Save to', 'title');
	await ui.press('Add another value');
	ui.set('From the answer', '["price"]', 1);
	ui.set('Save to', 'price', 1);
	await ui.press('Show old and new values');
	const sent = Object.fromEntries(ui.used('update_check')[0].input.items.map((i) => [i.id, i.values.map((v) => v.slice(0, 2))]));
	assert.deepEqual(sent, { 10: [[0, 'Shirt']], 11: [[1, 1]], 12: [[1, 2]], 21: [[1, 3]], 22: [[1, 4]], 30: [[1, 5], [0, 'Bag']], 31: [[1, 6]] });
	assert.match(ui.text(), /Title: R, B/);
});

test('The table ticks real changes only, and saving sends exact values with one number for each table', async () => {
	let fail = false;
	const ui = await listOf([{ sku: 'A', p: 1 }, { sku: 'B', p: 2 }, { sku: 'C', p: 3 }, { sku: 'D', p: 4 }], [{ id: 1, code: 'A' }, { id: 2, code: 'B' }, { id: 3, code: 'C' }, { id: 4, code: 'D' }], {
		update_check: () => ({ items: [
			{ id: 1, title: 'Fine', note: '', changes: [{ line: 0, old: '9,00', new: '10,00', exact: '10.00', same: false, far: false }] },
			{ id: 2, title: 'Same', note: '', changes: [{ line: 0, old: '10,00', new: '10,00', exact: '10.00', same: true, far: false }] },
			{ id: 3, title: 'Far', note: '', changes: [{ line: 0, old: '1,00', new: '10,00', exact: '10.00', same: false, far: true }] },
			{ id: 4, title: 'Other money', note: '', changes: [{ line: 0, note: 'Enter an exchange rate.' }] },
		] }),
		update_save: (input) => {
			if (fail) { fail = false; throw Object.assign(new Error('gone'), { network: true }); }
			return { items: input.items.map((i) => ({ id: i.id, saved: 1, problems: [] })) };
		},
	});
	ui.set('From the answer', '["p"]');
	ui.set('Save to', 'price');
	await ui.press('Show old and new values');
	assert.deepEqual(ui.ticks(), { Fine: true, Far: false, 'Other money': false });
	assert.match(ui.text(), /1 has these values already/);
	assert.match(ui.text(), /Less than half or more than double/);

	fail = true;
	await ui.press('Save the ticked products');
	assert.deepEqual(ui.ticks().Fine, true, 'a row without an answer stays ticked');
	await ui.press('Save the ticked products');
	const saves = ui.used('update_save').map((c) => c.input);
	assert.deepEqual(saves[0].items, [{ id: 1, values: [{ target: 'price', key: '', value: '10.00' }] }]);
	assert.deepEqual(saves[1], saves[0], 'the second try sends the same number and the same values');
	assert.equal(ui.ticks().Fine, false);
	assert.match(ui.text(), /1 of 1 products saved/);

	await ui.press('Show old and new values');
	await ui.press('Save the ticked products');
	assert.equal(ui.used('update_save').length, 2, 'the kept old values are not forgotten without a warning');
	assert.match(ui.text(), /old values of your last update are still kept/);
	await ui.press('Save the ticked products');
	assert.notEqual(ui.used('update_save')[2].input.run, saves[0].run, 'a new table is a new update');
});

test('The old values can be put back after a reload, in parts', async () => {
	const parts = [{ back: 25, left: 3, skipped: [] }, { back: 2, left: 0, skipped: ['Cup: the price was changed since then'] }];
	const ui = await open(store([], { update_undo: () => parts.shift() }), { ...page.features, undo: true });
	await ui.press('Put the old values back');
	assert.equal(ui.used('update_undo').length, 0, 'it asks first');
	await ui.press('Undo the last update?');
	assert.equal(ui.used('update_undo').length, 2);
	assert.match(ui.text(), /27 products have their old values again/);
	assert.match(ui.text(), /Cup: the price was changed/);
	assert.equal(ui.button('Put the old values back'), undefined);
});

test('A page for each product: the first is tried, the rest shows its number and cost, and each link is paid once', async () => {
	let broken = true;
	const has = (id, link) => ({ id, parent: 0, title: 'P' + id, has: { link } });
	const ui = await open(store([], {
		update_list: ({ page: at }) => (at === 1
			? { items: [has(1, 'https://s.test/1'), has(2, 'https://s.test/2'), has(3, '')], next_page: 2 }
			: { items: [has(4, 'https://s.test/2'), has(5, 'https://s.test/5')], next_page: 0 }),
		update_page: ({ url }) => {
			if (url.endsWith('/5') && broken) { broken = false; throw new Error('No answer'); }
			return { data: { title: 'T', price: 5, currency: 'USD', cost: '3' } };
		},
	}));
	ui.set('Where is the new data?', 'each_page');
	await ui.press('Add a value with a CSS selector');
	ui.set('Name of the value', 'cost');
	ui.set('CSS selector', 'meta.cost@content');
	await ui.press('Try the first product');
	assert.equal(ui.used('update_page').length, 1);
	assert.deepEqual(ui.used('update_page')[0].input.fields, [{ name: 'cost', css: 'meta.cost', attr: 'content' }]);
	assert.ok(ui.button('Get 2 more answers (from 0.002 credits)'));
	await ui.press('Get 2 more answers');
	assert.equal(ui.used('update_page').length, 3, 'two products with one link share one read');
	assert.match(ui.text(), /1 of 2 read/);
	await ui.press('Get 1 more answer');
	assert.equal(ui.used('update_page').length, 4, 'only the failed page is read again');

	ui.set('From the answer', '["cost"]');
	ui.set('Save to', 'cost');
	await ui.press('Show old and new values');
	assert.deepEqual(ui.used('update_check')[0].input.items.map((i) => i.id), [1, 2, 4, 5]);
	assert.equal(ui.used('update_page').length, 4);
	assert.match(ui.text(), /Left out, because the product lacks .* \(1\)/);
});

test('A link pattern escapes the SKU, and pasted lines are matched by SKU', async () => {
	const ui = await open(store([{ id: 9, code: 'X/1' }], {
		update_list: ({ options }) => ({ items: options ? [{ id: 2, parent: 1, title: 'V', has: { sku: 'a b/ü' } }] : [], next_page: 0 }),
		update_page: () => ({ data: { price: 5 } }),
	}));
	ui.set('Where is the new data?', 'each_page');
	ui.set('Which link?', 'pattern');
	ui.set('Link', 'https://s.test/p/');
	await ui.press('Try the first product');
	assert.match(ui.text(), /have \{sku\} in it/);
	ui.set('Link', 'https://s.test/p/{sku}');
	const box = ui.card.all().find((n) => n.className === 'ac-check' && ui.visible(n));
	box.children[0].checked = true;
	await ui.press('Try the first product');
	assert.equal(ui.used('update_page')[0].input.url, 'https://s.test/p/a%20b%2F%C3%BC');

	ui.set('Which link?', 'lines');
	ui.set('SKU and link', 'x/1, https://s.test/x\nnope\nGONE;https://s.test/g');
	await ui.press('Try the first product');
	assert.equal(ui.used('update_page')[1].input.url, 'https://s.test/x');
	assert.match(ui.text(), /Lines that could not be read \(1\)/);
	assert.match(ui.text(), /Not in your store \(1\)/);
});

test('An API call for each product fills its inputs, and only the pasted SKUs are used', async () => {
	const ui = await open(store([{ id: 4, code: 'K1' }], {
		update_list: ({ ids }) => ({ items: ids.map((id) => ({ id, parent: 0, title: 'P' + id, has: { sku: 'K 1' } })), next_page: 0 }),
		call: () => ({ data: { price: 5 } }),
		describe: () => ({ pricing: { credits_per_call: 0.01 } }),
	}));
	ui.set('Which products?', 'skus');
	ui.set('SKUs', 'k1\nK2\n');
	ui.set('Where is the new data?', 'each_api');
	ui.route(1, { ...OK, path: 'item/{sku}', fields: [{ name: 'sku' }, { name: 'lang' }], inputs: { lang: 'en' } });
	await ui.press('Try the first product');
	assert.deepEqual(ui.used('update_list')[0].input, { needs: ['sku'], options: false, ids: [4] });
	assert.deepEqual(ui.used('call')[0].input, { route: 'supplier/item/{sku}', method: 'GET', params: { sku: 'K 1', lang: 'en' } });
	assert.match(ui.text(), /Not in your store \(1\)/);
});

test('Buy price is shown but cannot be chosen while WooCommerce has it turned off', async () => {
	const ui = await open(store([], { call: () => ({ data: [{ sku: 'A', cost: 1 }] }) }), { cost: false, barcode: false, brand: false, undo: false });
	ui.route(0, OK);
	await ui.press('Get data');
	const cost = ui.fields('Save to')[0].children.find((o) => o.value === 'cost');
	assert.equal(cost.disabled, true);
	assert.match(cost.textContent, /WooCommerce > Settings > Advanced > Features/);
	assert.equal(ui.fields('Save to')[0].children.some((o) => o.value === 'barcode'), false);
});
