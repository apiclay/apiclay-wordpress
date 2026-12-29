import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import vm from 'node:vm';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const PLUGIN_ROOT = path.resolve(__dirname, '..');

function walkFiles(dir, extFilter = null) {
	const results = [];
	for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
		const full = path.join(dir, entry.name);
		if (entry.isDirectory()) {
			results.push(...walkFiles(full, extFilter));
		} else if (!extFilter || full.endsWith(extFilter)) {
			results.push(full);
		}
	}
	return results.sort();
}

/**
 * Lightweight PHP lexer checking balanced delimiters, clean PHP open/close tags,
 * unterminated string/comment literals, and PHP 7.4+ compatibility.
 */
function lintPhpSource(source, relPath) {
	const issues = [];
	let i = 0;
	const len = source.length;
	let line = 1;
	let inPhp = false;
	const stack = [];
	const pairs = { '{': '}', '(': ')', '[': ']' };
	const closers = { '}': '{', ')': '(', ']': '[' };

	if (!source.startsWith('<?php')) {
		issues.push(`${relPath}:1 must begin with <?php`);
	}

	while (i < len) {
		const ch = source[i];
		const next = source[i + 1] || '';

		if (!inPhp) {
			if (source.startsWith('<?php', i)) {
				inPhp = true;
				i += 5;
				continue;
			}
			if (source.startsWith('<?=', i)) {
				inPhp = true;
				i += 3;
				continue;
			}
			if (ch === '<' && next === '?' && !source.startsWith('<?xml', i)) {
				issues.push(`${relPath}:${line} disallowed short PHP open tag <?`);
			}
			if (ch === '\n') line++;
			i++;
			continue;
		}

		// Close PHP tag.
		if (ch === '?' && next === '>') {
			inPhp = false;
			i += 2;
			continue;
		}

		// Single-line comments // or #.
		if ((ch === '/' && next === '/') || ch === '#') {
			while (i < len && source[i] !== '\n') {
				if (source[i] === '?' && source[i + 1] === '>') {
					inPhp = false;
					i += 2;
					break;
				}
				i++;
			}
			continue;
		}

		// Multi-line comment /* ... */.
		if (ch === '/' && next === '*') {
			const startLine = line;
			i += 2;
			let closed = false;
			while (i < len) {
				if (source[i] === '*' && source[i + 1] === '/') {
					i += 2;
					closed = true;
					break;
				}
				if (source[i] === '\n') line++;
				i++;
			}
			if (!closed) {
				issues.push(`${relPath}:${startLine} unterminated /* comment`);
			}
			continue;
		}

		// Single-quoted string.
		if (ch === "'") {
			const startLine = line;
			i++;
			let closed = false;
			while (i < len) {
				if (source[i] === '\\' && (source[i + 1] === "'" || source[i + 1] === '\\')) {
					i += 2;
					continue;
				}
				if (source[i] === "'") {
					i++;
					closed = true;
					break;
				}
				if (source[i] === '\n') line++;
				i++;
			}
			if (!closed) {
				issues.push(`${relPath}:${startLine} unterminated single-quoted string`);
			}
			continue;
		}

		// Double-quoted string.
		if (ch === '"') {
			const startLine = line;
			i++;
			let closed = false;
			while (i < len) {
				if (source[i] === '\\') {
					if (source[i + 1] === '\n') line++;
					i += 2;
					continue;
				}
				if (source[i] === '"') {
					i++;
					closed = true;
					break;
				}
				if (source[i] === '\n') line++;
				i++;
			}
			if (!closed) {
				issues.push(`${relPath}:${startLine} unterminated double-quoted string`);
			}
			continue;
		}

		if (pairs[ch]) {
			stack.push({ ch, line });
		} else if (closers[ch]) {
			const top = stack.pop();
			if (!top || top.ch !== closers[ch]) {
				issues.push(`${relPath}:${line} mismatched delimiter '${ch}'`);
			}
		}

		if (ch === '\n') line++;
		i++;
	}

	for (const unclosed of stack) {
		issues.push(`${relPath}:${unclosed.line} unclosed delimiter '${unclosed.ch}'`);
	}

	return issues;
}

test('Required WordPress.org plugin files all exist', () => {
	const requiredFiles = [
		'.gitignore',
		'apiclay.php',
		'uninstall.php',
		'readme.txt',
		'LICENSE',
		'PRIVACY.md',
		'README.md',
		'package-zip.sh',
		'package.json',
		'scripts/sync-sdk.mjs',
		'includes/class-apiclay-client.php',
		'includes/class-apiclay-mcp.php',
		'includes/class-apiclay-settings.php',
		'includes/class-apiclay-shortcodes.php',
		'includes/class-apiclay-blocks.php',
		'includes/class-apiclay-woocommerce.php',
		'includes/class-apiclay-importer.php',
		'includes/class-apiclay-publisher.php',
		'blocks/apiclay-data/block.json',
		'blocks/apiclay-data/index.js',
		'blocks/apiclay-data/index.asset.php',
		'blocks/apiclay-data/editor.css',
		'blocks/apiclay-data/style.css',
		'assets/js/vendor/apiclay-web.js',
		'assets/js/client-app-widget.js',
		'assets/js/admin.js',
		'assets/css/admin.css',
		'assets/css/widget.css',
		'tests/wp-stubs.php',
		'tests/run-tests.php',
	];

	for (const rel of requiredFiles) {
		const full = path.join(PLUGIN_ROOT, rel);
		assert.ok(fs.existsSync(full), `Missing required file: ${rel}`);
	}
});

test('All PHP files pass structural lexer lint and PHP 7.4 compatibility checks', () => {
	const phpFiles = walkFiles(PLUGIN_ROOT, '.php');
	assert.ok(phpFiles.length >= 10, 'Expected at least 10 PHP files');

	const php8OnlyPatterns = [
		{ name: 'str_starts_with', re: /\bstr_starts_with\s*\(/ },
		{ name: 'str_contains', re: /\bstr_contains\s*\(/ },
		{ name: 'str_ends_with', re: /\bstr_ends_with\s*\(/ },
		{ name: 'nullsafe operator ?->', re: /\?->/ },
	];

	for (const file of phpFiles) {
		const rel = path.relative(PLUGIN_ROOT, file);
		const src = fs.readFileSync(file, 'utf8');
		const issues = lintPhpSource(src, rel);
		assert.deepEqual(issues, [], `PHP lint issues in ${rel}: ${issues.join('; ')}`);

		for (const pat of php8OnlyPatterns) {
			assert.equal(pat.re.test(src), false, `${rel} uses PHP 8.0-only ${pat.name} while declaring Requires PHP: 7.4`);
		}
	}
});

test('WordPress.org security & compliance invariants hold across all plugin PHP files', () => {
	const phpFiles = walkFiles(PLUGIN_ROOT, '.php').filter(
		(f) => !path.relative(PLUGIN_ROOT, f).startsWith('tests' + path.sep)
	);

	const forbidden = [
		{ name: 'curl_*', re: /\bcurl_(?:init|exec|setopt)\s*\(/ },
		{ name: 'eval()', re: /\beval\s*\(/ },
		{ name: 'shell_exec/exec/system', re: /\b(?:shell_exec|exec|passthru|system|proc_open)\s*\(/ },
		{ name: 'unserialize()', re: /\bunserialize\s*\(/ },
		{ name: 'remote file_get_contents', re: /file_get_contents\s*\(\s*['"]https?:/i },
	];

	for (const file of phpFiles) {
		const rel = path.relative(PLUGIN_ROOT, file);
		const src = fs.readFileSync(file, 'utf8');

		if (rel === 'uninstall.php') {
			assert.match(src, /WP_UNINSTALL_PLUGIN/, 'uninstall.php must guard WP_UNINSTALL_PLUGIN');
		} else {
			assert.match(src, /defined\s*\(\s*'ABSPATH'\s*\)/, `${rel} must guard direct ABSPATH access`);
		}

		for (const bad of forbidden) {
			assert.equal(bad.re.test(src), false, `${rel} must not use ${bad.name}`);
		}
	}

	// Verify Settings AJAX handlers enforce check_ajax_referer + manage_options.
	const settingsSrc = fs.readFileSync(path.join(PLUGIN_ROOT, 'includes/class-apiclay-settings.php'), 'utf8');
	assert.match(settingsSrc, /check_ajax_referer\s*\(\s*'apiclay_admin_nonce'/);
	assert.match(settingsSrc, /current_user_can\s*\(\s*'manage_options'\s*\)/);
	assert.doesNotMatch(settingsSrc, /value="<\?php echo esc_attr\(\s*\$settings\['api_key'\]/, 'API key must never be echoed in input value');

	// Verify Importer enforces nonce + edit_posts.
	const importerSrc = fs.readFileSync(path.join(PLUGIN_ROOT, 'includes/class-apiclay-importer.php'), 'utf8');
	assert.match(importerSrc, /check_admin_referer\s*\(\s*'apiclay_import_url'/);
	assert.match(importerSrc, /current_user_can\s*\(\s*'edit_posts'\s*\)/);

	// Verify Publisher Bridge uses constant-time hash_equals and explicit permission_callback.
	const publisherSrc = fs.readFileSync(path.join(PLUGIN_ROOT, 'includes/class-apiclay-publisher.php'), 'utf8');
	assert.match(publisherSrc, /hash_equals\s*\(/);
	assert.match(publisherSrc, /'permission_callback'\s*=>\s*array\s*\(\s*\$this,\s*'check_publisher_permission'\s*\)/);
	assert.doesNotMatch(publisherSrc, /__return_true/, 'Publisher REST routes must never use __return_true');

	// Verify WooCommerce integration is strictly gated on class_exists( 'WooCommerce' ).
	const wcSrc = fs.readFileSync(path.join(PLUGIN_ROOT, 'includes/class-apiclay-woocommerce.php'), 'utf8');
	assert.match(wcSrc, /class_exists\s*\(\s*'WooCommerce'\s*\)/);

	// Verify extract_proxy_mode="none" is removed from client and settings UI, and test_connection sends MCP-Protocol-Version.
	const clientSrc = fs.readFileSync(path.join(PLUGIN_ROOT, 'includes/class-apiclay-client.php'), 'utf8');
	assert.match(clientSrc, /rawurlencode\s*\(/, 'Query params must be rawurlencode()-encoded before add_query_arg()');
	assert.match(clientSrc, /ltrim\s*\(\s*\$raw_body\s*\)/, 'JSON sniff must trim leading whitespace');
	assert.match(clientSrc, /'MCP-Protocol-Version'\s*=>\s*'2025-06-18'/, 'test_connection() must send MCP-Protocol-Version: 2025-06-18');
	assert.doesNotMatch(clientSrc, /'none'\s*=>\s*'none'/, 'extract_proxy_mode must not offer guaranteed-400 "none" mode');
	assert.doesNotMatch(settingsSrc, /value="none"/, 'Settings UI must not offer extract_proxy_mode="none"');

	// Verify ApiClay /v1/ REST API endpoints exist in ApiClay_Client.
	for (const apiPath of [
		'/v1/account/status',
		'/v1/pricing/catalog',
		'/v1/import',
		'/v1/apis',
		'/v1/catalog/search',
		'/v1/catalog/',
	]) {
		assert.ok(clientSrc.includes(apiPath), `class-apiclay-client.php missing ApiClay /v1/ REST API endpoint ${apiPath}`);
	}

	// Verify 1-click Publisher Bridge enforces nonce + manage_options, sets valid body_mode='fields', and sends OpenAPI to POST /v1/import -> POST /v1/apis.
	assert.match(publisherSrc, /check_admin_referer\s*\(\s*'apiclay_publisher_publish'/);
	assert.match(publisherSrc, /function publish_to_apiclay\s*\(/);
	assert.match(publisherSrc, /->import_spec\s*\(/);
	assert.match(publisherSrc, /->create_api_listing\s*\(/);
	assert.match(publisherSrc, /'body_mode'\s*=>\s*'fields'/, 'Publisher Bridge custom_http_routes must use Flask-valid body_mode="fields"');
	assert.doesNotMatch(publisherSrc, /'body_mode'\s*=>\s*'none'/, 'Publisher Bridge must not send invalid body_mode="none"');
	assert.doesNotMatch(publisherSrc, /OpenAPI \/ Swagger Passthrough/, 'Publisher UI must not tell users to paste 401-protected /openapi URL into Swagger Passthrough');

	// Verify widget shortcode rejects apiclay/* platform routes upfront and enqueues vendored @apiclay/web SDK first.
	const shortcodeSrc = fs.readFileSync(path.join(PLUGIN_ROOT, 'includes/class-apiclay-shortcodes.php'), 'utf8');
	assert.match(shortcodeSrc, /stripos\s*\(\s*\$route,\s*'apiclay\/'\s*\)/);
	assert.match(shortcodeSrc, /'apiclay-web-sdk'/);
	assert.match(shortcodeSrc, /assets\/js\/vendor\/apiclay-web\.js/);
	assert.match(shortcodeSrc, /array\s*\(\s*'apiclay-web-sdk'\s*\)/);

	// Verify UI dropdowns use canonical semantic_tree value.
	assert.match(importerSrc, /value="semantic_tree"/);
	const blockIndexSrc = fs.readFileSync(path.join(PLUGIN_ROOT, 'blocks/apiclay-data/index.js'), 'utf8');
	assert.match(blockIndexSrc, /value:\s*'semantic_tree'/);

	// Verify WP.org Plugin Check best practices: no redundant load_plugin_textdomain, validate_callback on REST args.
	const mainPhpSrc = fs.readFileSync(path.join(PLUGIN_ROOT, 'apiclay.php'), 'utf8');
	assert.equal(/\bload_plugin_textdomain\s*\(/.test(mainPhpSrc), false, 'apiclay.php must not call redundant load_plugin_textdomain() for WP.org plugins >= 4.6');
	assert.match(publisherSrc, /'validate_callback'\s*=>/);

	// Verify class-apiclay-mcp.php implements all 18 hosted ApiClay MCP tools without hardcoded server business enums/caps.
	const mcpSrc = fs.readFileSync(path.join(PLUGIN_ROOT, 'includes/class-apiclay-mcp.php'), 'utf8');
	const all18Tools = [
		'apiclay_search_apis',
		'apiclay_describe_api',
		'apiclay_call_api',
		'apiclay_client_apps_list',
		'apiclay_client_app_create',
		'apiclay_client_app_add',
		'apiclay_client_app_update',
		'apiclay_client_app_call',
		'apiclay_monitor_list',
		'apiclay_monitor_create',
		'apiclay_monitor_update',
		'apiclay_monitor_delete',
		'apiclay_webset_create',
		'apiclay_webset_status',
		'apiclay_webset_results',
		'apiclay_extract_url',
		'apiclay_import_spec',
		'apiclay_api_create',
	];
	for (const toolName of all18Tools) {
		assert.ok(mcpSrc.includes(`'${toolName}'`), `class-apiclay-mcp.php missing MCP tool ${toolName}`);
	}
	assert.match(mcpSrc, /MCP-Protocol-Version/);
	assert.match(mcpSrc, /2025-06-18/);

	// Verify server-authoritative validation: zero hardcoded server-owned business enum constants or server numeric/length cap throws.
	for (const forbiddenConst of [
		'ALLOWED_EXTRACT_FORMATS',
		'ALLOWED_RENDER_MODES',
		'ALLOWED_PROXY_MODES',
		'ALLOWED_IMPORT_KINDS',
		'ALLOWED_DATASOURCE_TYPES',
		'ALLOWED_PLATFORMS',
		'ALLOWED_EXTRACT_PROXY_TYPES',
		'ALLOWED_MCP_METHODS',
	]) {
		assert.equal(clientSrc.includes(forbiddenConst), false, `class-apiclay-client.php must not hardcode ${forbiddenConst}`);
		assert.equal(mcpSrc.includes(forbiddenConst), false, `class-apiclay-mcp.php must not hardcode ${forbiddenConst}`);
	}
	assert.doesNotMatch(clientSrc, /strlen\s*\(\s*\$clean\s*\)\s*>\s*512/, 'class-apiclay-client.php must not enforce server path 512 cap');
	assert.doesNotMatch(clientSrc, /strlen\s*\(\s*\$selector\s*\)\s*>\s*256/, 'class-apiclay-client.php must not enforce server selector 256 cap');
	assert.doesNotMatch(clientSrc, /min\s*\(\s*50\s*,/, 'class-apiclay-client.php must not clamp catalog limit to 50');
	assert.doesNotMatch(mcpSrc, /count\s*\(\s*\$raw_routes\s*\)\s*>\s*200/, 'class-apiclay-mcp.php must not enforce server 200-route cap');
	assert.doesNotMatch(mcpSrc, /count\s*\(\s*\$clean\s*\)\s*>\s*50/, 'class-apiclay-mcp.php must not enforce server 50-origin cap');
	assert.doesNotMatch(mcpSrc, /count\s*\(\s*\$raw_urls\s*\)\s*>\s*20/, 'class-apiclay-mcp.php must not enforce server 20-URL cap');
	assert.doesNotMatch(mcpSrc, />\s*10000/, 'class-apiclay-mcp.php must not enforce server 10000 cap');
	assert.doesNotMatch(mcpSrc, /min\s*\(\s*50\s*,/, 'class-apiclay-mcp.php must not clamp search limit to 50');
	assert.doesNotMatch(mcpSrc, /min\s*\(\s*500\s*,/, 'class-apiclay-mcp.php must not clamp webset limit to 500');
	assert.doesNotMatch(mcpSrc, /\^\[a-z0-9\]\[a-z0-9_-\]\{1,62\}\$/, 'class-apiclay-mcp.php must not hardcode server-only vendor slug regex');
	assert.doesNotMatch(mcpSrc, /strlen\s*\(\s*\$selector\s*\)\s*>\s*256/, 'class-apiclay-mcp.php must not enforce server selector 256 cap');
	assert.doesNotMatch(publisherSrc, /'public'\s*!==\s*\$status\s*&&\s*'private'\s*!==\s*\$status/, 'class-apiclay-publisher.php must not hardcode server listing status enum');

	// Verify genuine client-side safety guards remain intact (URL traversal, CRLF/header spoofing, apiclay_* leak prevention, blank/bool guards).
	assert.match(clientSrc, /FORBIDDEN_HEADERS/);
	assert.match(clientSrc, /apiclay_secret_key_forbidden/);
	assert.match(clientSrc, /%\(\?:2e\|2f\|5c\|25\|00\|3f\|23\|3b\)/i);
	assert.match(mcpSrc, /is_bool\s*\(\s*\$raw_limit\s*\)/);
	assert.match(mcpSrc, /is_finite\s*\(\s*\$alert\s*\)/);

	// Verify all 18 MCP tools plus live balance and pricing endpoints have admin AJAX handlers registered.
	for (const ajaxAction of [
		'wp_ajax_apiclay_account_status',
		'wp_ajax_apiclay_pricing_catalog',
		'wp_ajax_apiclay_mcp_search',
		'wp_ajax_apiclay_mcp_describe',
		'wp_ajax_apiclay_mcp_call',
		'wp_ajax_apiclay_mcp_client_apps_list',
		'wp_ajax_apiclay_mcp_client_app_create',
		'wp_ajax_apiclay_mcp_client_app_add',
		'wp_ajax_apiclay_mcp_client_app_update',
		'wp_ajax_apiclay_mcp_client_app_call',
		'wp_ajax_apiclay_mcp_monitor_list',
		'wp_ajax_apiclay_mcp_monitor_create',
		'wp_ajax_apiclay_mcp_monitor_update',
		'wp_ajax_apiclay_mcp_monitor_delete',
		'wp_ajax_apiclay_mcp_webset_create',
		'wp_ajax_apiclay_mcp_webset_status',
		'wp_ajax_apiclay_mcp_webset_results',
		'wp_ajax_apiclay_mcp_extract_url',
		'wp_ajax_apiclay_mcp_import_spec',
		'wp_ajax_apiclay_mcp_api_create',
	]) {
		assert.ok(settingsSrc.includes(`'${ajaxAction}'`), `class-apiclay-settings.php missing AJAX action ${ajaxAction}`);
	}
});

test('package-zip.sh builds a clean WP.org release ZIP excluding tests and dev scripts', () => {
	const tmpDir = fs.mkdtempSync(path.join(os.tmpdir(), 'apiclay-wp-zip-'));
	const outZip = path.join(tmpDir, 'apiclay-test.zip');
	try {
		execFileSync('bash', [path.join(PLUGIN_ROOT, 'package-zip.sh'), outZip], { stdio: 'pipe' });
		assert.ok(fs.existsSync(outZip), 'Release ZIP was not created');
		const listing = execFileSync('unzip', ['-Z1', outZip], { encoding: 'utf8' })
			.split(/\r?\n/)
			.filter(Boolean);
		assert.ok(listing.includes('apiclay/apiclay.php'), 'ZIP must contain apiclay/apiclay.php');
		assert.ok(listing.includes('apiclay/includes/class-apiclay-mcp.php'), 'ZIP must contain class-apiclay-mcp.php');
		assert.ok(listing.includes('apiclay/readme.txt'), 'ZIP must contain apiclay/readme.txt');
		assert.ok(listing.includes('apiclay/LICENSE'), 'ZIP must contain apiclay/LICENSE');
		assert.ok(listing.includes('apiclay/PRIVACY.md'), 'ZIP must contain apiclay/PRIVACY.md');
		assert.ok(listing.includes('apiclay/uninstall.php'), 'ZIP must contain apiclay/uninstall.php');
		assert.ok(listing.includes('apiclay/blocks/apiclay-data/block.json'), 'ZIP must contain block.json');
		assert.ok(listing.includes('apiclay/assets/js/vendor/apiclay-web.js'), 'ZIP must contain vendored @apiclay/web SDK');
		assert.equal(listing.some((f) => f.includes('/tests/')), false, 'ZIP must exclude tests/');
		assert.equal(listing.some((f) => f.includes('/scripts/')), false, 'ZIP must exclude scripts/');
		assert.equal(listing.some((f) => f.endsWith('package.json')), false, 'ZIP must exclude package.json');
		assert.equal(listing.some((f) => f.endsWith('package-zip.sh')), false, 'ZIP must exclude package-zip.sh');
		assert.equal(listing.some((f) => f.endsWith('.gitignore')), false, 'ZIP must exclude .gitignore');
		assert.equal(listing.some((f) => f.endsWith('.DS_Store')), false, 'ZIP must exclude .DS_Store');
	} finally {
		fs.rmSync(tmpDir, { recursive: true, force: true });
	}
});

test('All plugin JS files parse cleanly and contain zero innerHTML or secret API keys', () => {
	const jsFiles = [
		'assets/js/vendor/apiclay-web.js',
		'assets/js/client-app-widget.js',
		'assets/js/admin.js',
		'blocks/apiclay-data/index.js',
	];

	// Confirm vendored @apiclay/web matches upstream source with zero drift whenever @apiclay/web is present locally.
	const hasLocalSdk =
		fs.existsSync(path.join(PLUGIN_ROOT, 'node_modules', '@apiclay', 'web', 'index.js')) ||
		fs.existsSync(path.resolve(PLUGIN_ROOT, '..', '..', 'sdks', 'web', 'index.js'));
	if (hasLocalSdk) {
		execFileSync('node', [path.join(PLUGIN_ROOT, 'scripts/sync-sdk.mjs'), '--check'], { stdio: 'pipe' });
	}

	for (const rel of jsFiles) {
		const src = fs.readFileSync(path.join(PLUGIN_ROOT, rel), 'utf8');
		// Throws SyntaxError if invalid JS.
		new vm.Script(src, { filename: rel });
		assert.equal(/\.innerHTML\b/.test(src), false, `${rel} must not use innerHTML`);
		assert.equal(/document\.write\s*\(/.test(src), false, `${rel} must not use document.write`);
		assert.equal(/apiclay_[A-Za-z0-9]{16,}/.test(src), false, `${rel} must never embed a secret API key`);
	}
});

test('Gutenberg block.json is valid Block API v3 and references existing local assets', () => {
	const blockDir = path.join(PLUGIN_ROOT, 'blocks/apiclay-data');
	const blockJson = JSON.parse(fs.readFileSync(path.join(blockDir, 'block.json'), 'utf8'));

	assert.equal(blockJson.apiVersion, 3);
	assert.equal(blockJson.name, 'apiclay/data-block');
	assert.equal(blockJson.textdomain, 'apiclay');

	for (const field of ['editorScript', 'editorStyle', 'style']) {
		assert.ok(typeof blockJson[field] === 'string' && blockJson[field].startsWith('file:./'), `${field} must point to a local file`);
		const assetPath = path.join(blockDir, blockJson[field].replace(/^file:\.\//, ''));
		assert.ok(fs.existsSync(assetPath), `Referenced block asset missing: ${blockJson[field]}`);
	}

	const assetMeta = fs.readFileSync(path.join(blockDir, 'index.asset.php'), 'utf8');
	for (const dep of ['wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render']) {
		assert.ok(assetMeta.includes(dep), `index.asset.php must declare dependency ${dep}`);
	}
});

test('readme.txt, apiclay.php, LICENSE, and PRIVACY.md satisfy WordPress.org Plugin Directory and public metadata requirements', () => {
	const mainPhp = fs.readFileSync(path.join(PLUGIN_ROOT, 'apiclay.php'), 'utf8');
	const readme = fs.readFileSync(path.join(PLUGIN_ROOT, 'readme.txt'), 'utf8');
	const readmeMd = fs.readFileSync(path.join(PLUGIN_ROOT, 'README.md'), 'utf8');
	const license = fs.readFileSync(path.join(PLUGIN_ROOT, 'LICENSE'), 'utf8');
	const privacy = fs.readFileSync(path.join(PLUGIN_ROOT, 'PRIVACY.md'), 'utf8');

	const phpVer = mainPhp.match(/Version:\s*([0-9.]+)/);
	const stableTag = readme.match(/Stable tag:\s*([0-9.]+)/);
	assert.ok(phpVer && stableTag, 'Version and Stable tag must be declared');
	assert.equal(phpVer[1], stableTag[1], 'apiclay.php Version must match readme.txt Stable tag');

	assert.match(mainPhp, /Author:\s*ApiClay Team/);
	assert.match(license, /ApiClay Team/);
	assert.match(license, /hello@apiclay\.com/);
	assert.match(privacy, /ApiClay Team/);
	assert.match(privacy, /hello@apiclay\.com/);
	assert.match(privacy, /https:\/\/apiclay\.com\/privacy/);
	assert.match(readmeMd, /ApiClay Team/);
	assert.match(readmeMd, /hello@apiclay\.com/);
	assert.match(readme, /ApiClay Team/);
	assert.match(readme, /hello@apiclay\.com/);

	const tagsMatch = readme.match(/^Tags:\s*(.+)$/m);
	assert.ok(tagsMatch, 'readme.txt Tags header required');
	const tags = tagsMatch[1].split(',').map((t) => t.trim()).filter(Boolean);
	assert.ok(tags.length >= 1 && tags.length <= 5, `WP.org allows 1..5 tags, got ${tags.length}`);
	const shortDesc = readme.split('\n\n')[1].trim();
	assert.ok(shortDesc.length > 0 && shortDesc.length <= 150, `WP.org short description must be <= 150 chars, got ${shortDesc.length}`);

	for (const requiredHeader of [
		'Contributors:',
		'Tags:',
		'Requires at least:',
		'Tested up to:',
		'Requires PHP:',
		'Stable tag:',
		'License: GPLv2 or later',
		'License URI: https://www.gnu.org/licenses/gpl-2.0.html',
		'== Description ==',
		'== External Services ==',
		'https://apiclay.com/terms',
		'https://apiclay.com/privacy',
		'== Installation ==',
		'== Frequently Asked Questions ==',
		'== Changelog ==',
	]) {
		assert.ok(readme.includes(requiredHeader), `readme.txt missing required section/header: ${requiredHeader}`);
	}

	assert.match(license, /GNU GENERAL PUBLIC LICENSE/);
	assert.match(license, /Version 2/);

	// Verify PRIVACY.md accurately states WordPress uses Bearer API keys + app_* (no false OAuth 2.1 claim).
	assert.match(privacy, /does not run an OAuth 2\.1 flow inside WordPress/i);
	assert.match(privacy, /\/v1\/account\/status/);
	assert.match(privacy, /\/v1\/pricing\/catalog/);
	assert.match(privacy, /\/v1\/import/);
	assert.match(privacy, /\/v1\/apis/);

	// Verify user-facing docs stay clean (no typographic dashes or task checklists).
	for (const [label, content] of [
		['README.md', readmeMd],
		['readme.txt', readme],
		['PRIVACY.md', privacy],
	]) {
		assert.equal(/[\u2014\u2013]/.test(content), false, `${label} must not contain typographic dashes`);
		assert.equal(/^- \[[ xX]\]/m.test(content), false, `${label} must not contain internal checkbox checklists`);
	}
});

test('Standalone public GitHub repo hygiene (.gitignore, package.json, zero local paths or stray files)', () => {
	const gitignore = fs.readFileSync(path.join(PLUGIN_ROOT, '.gitignore'), 'utf8');
	for (const requiredRule of ['.DS_Store', '.env', '*.zip', 'node_modules/', '/vendor/']) {
		assert.ok(gitignore.includes(requiredRule), `.gitignore must contain ${requiredRule}`);
	}
	assert.equal(/^vendor\/$/m.test(gitignore), false, '.gitignore must anchor /vendor/ so assets/js/vendor/apiclay-web.js stays tracked');

	const pkg = JSON.parse(fs.readFileSync(path.join(PLUGIN_ROOT, 'package.json'), 'utf8'));
	assert.equal(pkg.repository?.url, 'https://github.com/apiclay/apiclay-wordpress.git');
	assert.equal(pkg.homepage, 'https://apiclay.com');
	assert.equal(pkg.author?.name, 'ApiClay Team');
	assert.equal(pkg.author?.email, 'hello@apiclay.com');

	const allFiles = walkFiles(PLUGIN_ROOT);
	const localMachinePath = new RegExp('(?:/' + 'Users/|/' + 'home/)', 'i');
	for (const file of allFiles) {
		const rel = path.relative(PLUGIN_ROOT, file);
		assert.equal(/(\.DS_Store$|\.env$|__pycache__|\.pyc$)/.test(rel), false, `Stray file found: ${rel}`);
		const content = fs.readFileSync(file, 'utf8');
		assert.equal(localMachinePath.test(content), false, `Local machine path leaked in ${rel}`);
	}
});
