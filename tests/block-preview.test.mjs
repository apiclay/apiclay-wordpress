import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

test('The editor preview runs only when "Run preview" is pressed, with the settings of that moment', () => {
	let edit = null;
	let state;
	const el = (type, props, ...children) => ({ type, props: props || {}, children: children.flat() });
	const wp = {
		blocks: { registerBlockType: (name, settings) => { edit = settings.edit; } },
		element: {
			createElement: el,
			Fragment: 'Fragment',
			useState: (initial) => [state === undefined ? initial : state, (next) => { state = next; }],
		},
		blockEditor: { InspectorControls: 'InspectorControls', useBlockProps: (p) => p },
		components: new Proxy({}, { get: (_, name) => String(name) }),
		serverSideRender: 'ServerSideRender',
	};
	const src = fs.readFileSync(new URL('../blocks/apiclay-data/index.js', import.meta.url), 'utf8');
	vm.runInNewContext(src, { window: { wp }, JSON });

	const find = (node, type) => {
		if (!node || typeof node !== 'object') return [];
		return [...(node.type === type ? [node] : []), ...(node.children || []).flatMap((c) => find(c, type))];
	};
	const render = (attributes) => edit({ attributes, setAttributes() {} });

	const first = { mode: 'gateway', vendor: 'weather', path: 'forecast' };
	assert.equal(find(render(first), 'ServerSideRender').length, 0);
	find(render(first), 'Button')[0].props.onClick();
	assert.deepEqual(find(render(first), 'ServerSideRender')[0].props.attributes, first);

	const typed = { ...first, path: 'forecast/x' };
	const afterTyping = render(typed);
	assert.deepEqual(find(afterTyping, 'ServerSideRender')[0].props.attributes, first);
	assert.match(JSON.stringify(afterTyping), /settings have changed/);
	find(afterTyping, 'Button')[0].props.onClick();
	const again = find(render(typed), 'ServerSideRender')[0].props;
	assert.deepEqual(again.attributes, typed);
	assert.equal(again.key, 'run-2');
});
