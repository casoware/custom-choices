// Offline check of the vectors, the definitions and the schemas. Node 20 or newer, no dependencies.
// It evaluates each definition with a small independent oracle and compares the result with the expected rows,
// demand and first error. It does not run WooCommerce. Do not port it to PHP: the plugin's evaluator is written
// from SPEC.md, so that two independent implementations have to agree.
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');

const load = (file) => JSON.parse(fs.readFileSync(path.join(__dirname, file), 'utf8'));
const builder = load('BUILDER-CASES.json');
const choice = load('CHOICE-CASES.json');
const { definitions, casePatches } = load('definitions.json');
const schemas = { definition: load('definition.schema.json'), selection: load('selection.schema.json') };
const range = (prefix, count) => Array.from({ length: count }, (_, i) => prefix + String(i + 1).padStart(2, '0'));

// The subset of JSON Schema that the two schema files use.
const typeOf = (v) => (v === null ? 'null' : Array.isArray(v) ? 'array' : Number.isInteger(v) ? 'integer' : typeof v);
function schemaErrors(root, schema, value, at = '') {
	if (schema.$ref) return schemaErrors(root, schema.$ref.split('/').slice(1).reduce((o, k) => o[k], root), value, at);
	if (schema.anyOf) return schema.anyOf.some((s) => !schemaErrors(root, s, value, at).length) ? [] : [`${at}: no alternative matches`];
	const errors = [];
	const type = typeOf(value);
	if (schema.type && ![].concat(schema.type).includes(type)) return [`${at}: ${type} instead of ${schema.type}`];
	if ('const' in schema && schema.const !== value) errors.push(`${at}: must be ${schema.const}`);
	if (schema.enum && !schema.enum.includes(value)) errors.push(`${at}: ${value} not allowed`);
	if (schema.pattern && !new RegExp(schema.pattern).test(value)) errors.push(`${at}: pattern`);
	if ('minimum' in schema && value < schema.minimum) errors.push(`${at}: below ${schema.minimum}`);
	if ('maximum' in schema && value > schema.maximum) errors.push(`${at}: above ${schema.maximum}`);
	if (type === 'array') {
		if (value.length < (schema.minItems ?? 0) || value.length > (schema.maxItems ?? Infinity)) errors.push(`${at}: item count`);
		if (schema.items) value.forEach((v, i) => errors.push(...schemaErrors(root, schema.items, v, `${at}/${i}`)));
	}
	if (type === 'object') {
		for (const key of schema.required ?? []) if (!(key in value)) errors.push(`${at}/${key}: missing`);
		for (const [key, v] of Object.entries(value)) {
			const sub = schema.properties?.[key] ?? schema.additionalProperties;
			if (sub === false) errors.push(`${at}/${key}: unexpected`);
			else if (sub && sub !== true) errors.push(...schemaErrors(root, sub, v, `${at}/${key}`));
		}
	}
	return errors;
}

function patch(doc, ops) {
	const out = structuredClone(doc);
	for (const { op, path: pointer, value } of ops) {
		const keys = pointer.split('/').slice(1);
		const last = keys.pop();
		const target = keys.reduce((o, k) => o[k], out);
		if (Array.isArray(target) && op === 'add') target.splice(last === '-' ? target.length : +last, 0, value);
		else target[last] = value;
	}
	return out;
}

class Issue extends Error {
	constructor(error, extra = {}) {
		super(error);
		this.issue = { error, ...extra };
	}
}
const fail = (error, extra) => { throw new Issue(error, extra); };

// Product identity: exact ID, attributes, SKU fallback, status and stock owner.
function resolve(catalog, ref, at) {
	const id = ref.variationId ?? ref.productId;
	const product = catalog[id];
	if (!product) fail('product_unavailable', { path: at });
	const parent = product.parent && catalog[product.parent];
	const attributes = {};
	if (parent) {
		if (product.parent !== ref.productId) fail('variation_mismatch', { path: at });
		for (const [axis, allowed] of Object.entries(parent.attributes)) {
			const value = ref.attributes?.[axis];
			if (value === undefined || typeof value === 'object') fail('missing_attribute', { path: at, attribute: axis });
			if (!allowed.includes(value)) fail('invalid_attribute', { path: at, attribute: axis });
			if (product.attributes[axis] !== '*' && product.attributes !== '*' && product.attributes[axis] !== value) fail('variation_mismatch', { path: at });
			attributes[axis] = value;
		}
	} else if (product.type === 'variable') fail('missing_attribute', { path: at });
	const sku = product.sku || parent?.sku;
	if (!sku) fail('missing_sku', { path: at });
	const managed = product.manageStock === 'parent' ? parent.manageStock === true : product.manageStock === true;
	return { id, product, attributes, sku, skuSource: product.sku ? 'own' : 'family', owner: managed ? product.owner : null };
}

function price(rule, product, hostActive) {
	const basis = rule.basis === 'regular' ? product.regular : product.active;
	const share = (amount, bps) => Math.floor((amount * bps + 5000) / 10000);
	const amount = {
		catalog: () => product.active, included: () => 0, fixed: () => rule.amount,
		amountOff: () => Math.max(0, basis - rule.amount), percentOff: () => basis - share(basis, rule.bps),
		percentPayable: () => share(basis, rule.bps), percentOfHost: () => share(hostActive, rule.bps),
	}[rule.mode]();
	return rule.saleCap ? Math.min(amount, product.active) : amount;
}

function evaluate(catalog, revisions, selection, unrelated) {
	const unexpected = Object.keys(selection).find((k) => !(k in schemas.selection.properties));
	if (unexpected) fail('unexpected_property', { path: unexpected });
	const definition = revisions[selection.definitionRevision];
	if (!definition) fail('stale_revision', { httpStatus: 409 });
	const host = resolve(catalog, { ...selection, productId: selection.hostId }, 'host');
	const { quantity, answers } = selection;

	const operand = (o) => (o.field !== undefined ? answers[o.field] : selection.attributes?.[o.attribute]);
	const holds = (when) => Object.entries(when).every(([op, [left, right]]) => {
		assert.equal(op, 'eq', 'the oracle implements eq only');
		return operand(left) === right;
	});
	const effects = definition.rules.filter((r) => holds(r.when)).flatMap((r) => r.then);
	const disabled = new Set(effects.flatMap((e) => (e.disable ? [e.disable.field] : [])));
	const required = new Set(effects.flatMap((e) => (e.require ? [e.require.slot] : [])));

	const rows = [];
	const recorded = {};
	const push = (at, ref, units, rule, extra) => rows.push({ at, ref, units, rule, ...extra });
	const bind = (list, prefix, attributes) => {
		for (const b of list) {
			const at = prefix + b.role;
			push(at, { ...b, attributes: Object.fromEntries(Object.entries(b.attributes ?? {}).map(([k, v]) => [k, v.ask ? attributes?.[at]?.[k] : v])) },
				b.units.count * (b.units.per === 'host' ? quantity : 1), b.price, { fulfillment: b.fulfillment });
		}
	};
	const field = (node, given, prefix) => {
		const at = prefix + node.id;
		const value = given[node.id];
		const empty = value === undefined || value === '' || value === false;
		if (!empty && disabled.has(node.id)) fail('inactive_answer', { path: at });
		if (empty) {
			if (node.required) fail('required', { path: at });
			recorded[at] = { outcome: 'omitted' };
			return;
		}
		if (node.options) {
			if (Array.isArray(value)) fail('multiple_answers', { path: at });
			const option = node.options.find((o) => o.id === value) ?? fail('unknown_option', { path: at });
			if (option.visible === false) fail('hidden_option', { path: at });
			recorded[at] = { outcome: option.outcome };
			bind(option.bindings ?? [], prefix, selection.bindingAttributes);
			return;
		}
		if (node.constraints?.maxGraphemes && [...value].length > node.constraints.maxGraphemes) fail('too_long', { path: at });
		recorded[at] = { value };
		bind(node.bindings, prefix, selection.bindingAttributes);
	};

	const known = new Set();
	let incentive = 0;
	for (const node of definition.nodes) {
		if (node.kind === 'field') { field(node, answers, ''); continue; }
		const picks = selection.choices.filter((c) => c.path === node.id || c.path.startsWith(node.id + '/'));
		picks.forEach((c) => known.add(c));
		if (!picks.length && (node.required || required.has(node.id))) fail('required', { path: node.id });
		const allowed = effects.filter((e) => e.allowOnly?.slot === node.id).map((e) => e.allowOnly.products);
		for (const c of picks) {
			const id = c.variationId ?? c.productId;
			if (!node.source.products.some((p) => (p.variationId ?? p.productId) === id) || allowed.some((list) => !list.includes(id))) fail('incompatible_choice', { path: c.path });
			if (node.units && (c.units < node.units.min || c.units > node.units.max || (c.units - node.units.min) % node.units.step)) fail('quantity_range', { path: c.path });
			const independent = node.link === 'independent';
			push(c.path, c, c.units * (node.units?.per === 'group' ? 1 : quantity), independent ? { mode: 'catalog' } : node.price, { fulfillment: node.fulfillment, independent });
			if (node.hostIncentive && !independent) incentive = node.hostIncentive.percentOffBps;
			for (const child of node.children ?? []) field(child, c.answers ?? {}, c.path + '/');
		}
		if (node.kind === 'box') {
			const filled = picks.reduce((sum, c) => sum + c.units, 0);
			if (filled < node.fill.min) fail('box_size', { path: node.id, remaining: node.fill.min - filled });
		}
	}
	if (selection.choices.some((c) => !known.has(c))) fail('unknown_node');

	const hostPrice = host.product.active - Math.floor((host.product.active * incentive + 5000) / 10000);
	const lines = [{ at: 'host', item: host, units: quantity, amount: hostPrice * quantity }];
	for (const r of rows) {
		const item = resolve(catalog, r.ref, r.at);
		const mode = item.product.salesMode === 'inherit' ? catalog[item.product.parent].salesMode : item.product.salesMode;
		if (!['both', 'component_only'].includes(mode)) fail('not_a_component', { path: r.at });
		if (r.independent && mode === 'component_only') fail('component_only_detach', { path: r.at });
		lines.push({ ...r, item, amount: price(r.rule, item.product, host.product.active) * r.units });
	}
	for (const l of lines) if (l.item.product.status === 'outofstock') fail('out_of_stock', { path: l.at });
	const demand = {};
	for (const l of lines) if (l.item.owner) demand[l.item.owner] = (demand[l.item.owner] ?? 0) + l.units;
	for (const [owner, units] of Object.entries(demand)) if (units + (unrelated[owner] ?? 0) > catalog[owner].stock) fail('insufficient_stock', { owner: +owner });

	const grams = lines.slice(1).reduce((sum, l) => ({ ...sum, [l.fulfillment]: (sum[l.fulfillment] ?? 0) + (l.item.product.grams ?? 0) * l.units }), {});
	const pack = definition.package?.weight === 'tare_plus_parts' ? definition.package.tareGrams * quantity + (grams.installed ?? 0) : null;
	return {
		rows: lines.map((l) => [l.at, l.item.id, l.units, l.amount]),
		lines: Object.fromEntries(lines.map((l) => [l.at, l.amount])),
		preCouponSubtotal: lines.reduce((sum, l) => sum + l.amount, 0),
		demand, recordedAnswers: recorded,
		identity: Object.fromEntries(lines.map((l) => [l.at, { skuSource: l.item.skuSource, effectiveSku: l.item.sku, attributes: l.item.attributes }])),
		fulfillment: Object.fromEntries(lines.slice(1).map((l) => [l.at, l.fulfillment])),
		independentPaths: lines.filter((l) => l.independent).map((l) => l.at),
		linkedPaths: lines.slice(1).filter((l) => !l.independent).map((l) => l.at),
		...(pack === null ? {} : { assembledUnitGrams: pack / quantity, assembledTotalGrams: pack, separateTotalGrams: grams.loose ?? 0, totalGrams: pack + (grams.loose ?? 0) }),
	};
}

const matches = (actual, expected, at) => {
	if (expected && typeof expected === 'object' && !Array.isArray(expected)) for (const key of Object.keys(expected)) matches(actual?.[key], expected[key], `${at}.${key}`);
	else assert.deepEqual(actual, expected, at);
};

const seen = new Set();
const evaluated = [];
const runtimeOnly = [];
for (const suite of [builder, choice]) {
	const skus = Object.values(suite.catalog).map((p) => p.sku).filter(Boolean);
	assert.equal(new Set(skus).size, skus.length, 'duplicate SKU');
	for (const t of suite.cases) {
		assert.ok(!seen.has(t.id), t.id);
		seen.add(t.id);
		const inputs = t.inputs ?? (t.input?.hostId ? [t.input] : []);
		const revisions = structuredClone(definitions);
		if (casePatches[t.id]) revisions[inputs[0].definitionRevision] = patch(revisions[inputs[0].definitionRevision], casePatches[t.id]);
		for (const [key, d] of Object.entries(revisions)) {
			assert.deepEqual(schemaErrors(schemas.definition, schemas.definition, d), [], `${t.id} ${key}`);
			assert.equal(key, `${d.id}@${d.revision}`);
		}
		for (const i of inputs) if (t.expect.error !== 'unexpected_property') assert.deepEqual(schemaErrors(schemas.selection, schemas.selection, i), [], t.id);

		// Only product changes, answer edits and revisions affect the plan. The rest of the actions are runtime behavior.
		const catalog = structuredClone(suite.catalog);
		const change = (changes) => { for (const [id, p] of Object.entries(changes)) Object.assign(catalog[id], p); };
		change(t.context?.catalogPatch ?? {});
		const unrelated = { ...t.context?.existingDemand };
		let retail = 0;
		for (const [id, units] of Object.entries(t.context?.existingRetail ?? {})) {
			if (catalog[id].owner) unrelated[catalog[id].owner] = (unrelated[catalog[id].owner] ?? 0) + units;
			retail += catalog[id].active * units;
		}
		const groups = structuredClone(inputs);
		const names = ['A', 'B'];
		for (const a of t.actions ?? []) {
			if (typeof a !== 'object') continue;
			if (a.updateCatalog) change(a.updateCatalog);
			if (a.changeActive) change(Object.fromEntries(Object.entries(a.changeActive).map(([id, active]) => [id, { active }])));
			if (a.editQuantity) groups[0].quantity = a.editQuantity;
			if (a.publishRevision) {
				const { definition, revision, ops } = a.publishRevision;
				const from = Object.keys(revisions).find((k) => k.startsWith(definition + '@'));
				const next = { ...patch(revisions[from], ops), revision };
				assert.deepEqual(schemaErrors(schemas.definition, schemas.definition, next), [], t.id);
				delete revisions[from];
				revisions[`${definition}@${revision}`] = next;
				groups.forEach((g) => { g.definitionRevision = `${definition}@${revision}`; });
			}
			for (const [k, v] of Object.entries(a)) if (k === 'edit' || k.startsWith('edit:')) Object.assign(groups[k === 'edit' ? 0 : names.indexOf(k.slice(5))].answers, v);
		}

		const e = t.expect;
		const staticError = e.error && !['commit_failed', 'quote_changed', 'component_only_detach'].includes(e.error);
		if (!groups.length || (!e.rows && !e.groupSubtotals && !staticError && e.newSubtotal === undefined)) { runtimeOnly.push(t.id); continue; }
		let plans;
		try {
			plans = groups.map((g) => evaluate(catalog, revisions, g, unrelated));
			assert.ok(!staticError, `${t.id}: expected ${e.error}`);
		} catch (error) {
			if (!(error instanceof Issue)) throw error;
			assert.ok(staticError, `${t.id}: unexpected ${error.message}`);
			matches(error.issue, Object.fromEntries(['error', 'path', 'owner', 'attribute', 'remaining', 'httpStatus'].filter((k) => k in e).map((k) => [k, e[k]])), t.id);
			evaluated.push(t.id);
			continue;
		}
		const count = e.groups ?? 1;
		if (count > 1 && plans.length === 1) plans = Array(count).fill(plans[0]);
		const total = plans.reduce((sum, p) => sum + p.preCouponSubtotal, 0);
		const demand = {};
		for (const p of plans) for (const [k, v] of Object.entries(p.demand)) demand[k] = (demand[k] ?? 0) + v;
		const cartDemand = { ...demand };
		for (const [k, v] of Object.entries(unrelated)) cartDemand[k] = (cartDemand[k] ?? 0) + v;
		const actual = {
			...plans[0], demand, cartDemand, preCouponSubtotal: total, newSubtotal: total, linesPerGroup: plans[0].lines,
			retailLineAmount: retail, cartSubtotal: total + retail, groupSubtotals: Object.fromEntries(plans.map((p, i) => [names[i], p.preCouponSubtotal])),
			attributeValues: groups.map((g) => Object.values(g.attributes ?? {})[0]),
		};
		matches(actual, Object.fromEntries(Object.entries(e).filter(([k]) => k in actual)), t.id);
		if (e.rows) assert.equal(actual.rows.length, e.rows.length, t.id);
		if (e.demand) assert.deepEqual(demand, Object.fromEntries(Object.entries(e.demand)), t.id);
		if (e.discount) assert.equal(e.preCouponSubtotal - e.discount, e.postCouponSubtotal, t.id);
		if (e.refunds) for (const key of Object.keys(e.lines)) if (key !== 'offer') assert.equal(e.refunds.reduce((sum, r) => sum + r[key], 0), e.lines[key], `${t.id} refund ${key}`);
		evaluated.push(t.id);
	}
}

// V34: every visible selection of the synthetic legacy source, quantities one and two.
{
	const byHost = {};
	let sum = 0;
	for (const g of choice.legacy.groups) {
		const parent = choice.catalog[g.host];
		const bases = parent.type === 'variable' ? Object.values(choice.catalog).filter((p) => p.parent === +g.host).flatMap((p) => Object.values(parent.attributes)[0].map(() => p.active)) : [parent.active];
		const extras = g.options.filter((o) => o[2]).map((o) => Math.round(Number(o[1] || 0) * 100)).concat(g.required ? [] : [0]);
		byHost[g.host] = 0;
		for (const base of bases) for (const extra of extras) for (const units of [1, 2]) { sum += (base + extra) * units; byHost[g.host]++; }
	}
	const e = choice.cases.find((t) => t.id === 'V34').expect;
	assert.deepEqual([byHost, sum, Object.values(byHost).reduce((a, b) => a + b)], [e.casesByHost, e.sumMinorUnits, e.cases]);
	evaluated.push('V34');
	runtimeOnly.splice(runtimeOnly.indexOf('V34'), 1);
}

assert.deepEqual([...seen].sort(), [...range('C', 24), ...range('K', 7), ...range('G', 5), ...range('S', 16), ...range('V', 35)].sort());
console.log(`${seen.size} vectors, ${Object.keys(definitions).length} definitions and both schemas are consistent.`);
console.log(`${evaluated.length} vectors reproduced by the oracle. Runtime only: ${runtimeOnly.join(' ')}.`);
