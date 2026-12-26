// Executes the ACTUAL installed ACF conditional-logic JavaScript (framework/lib/acf/assets/build/js/acf-input.min.js,
// helper functions from acf.min.js) under a minimal stub of the acf/jQuery globals. Nothing here is a copy of the PHP
// implementation: the match() functions are the vendor bytes, sliced out of the minified bundle and evaluated.
import { readFileSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import { frameworkRoot } from './framework-root.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
export const ACF_DIR = process.env.ACF_JS_DIR || path.join(frameworkRoot(), 'lib/acf/assets/build/js');
export const ACF_INPUT_SHA256 = 'c6c90960bc66db1c523c843ca9628affe9feed3f600695c810a92d3ef8324398';

function slice(src, startMarker, endMarker) {
    const a = src.indexOf(startMarker); if (a < 0) throw new Error('ACF module marker missing: ' + startMarker);
    const b = src.indexOf(endMarker, a); if (b < 0) throw new Error('ACF module end missing: ' + endMarker);
    return src.slice(a + startMarker.length, b);
}
function helper(src, name) {
    const m = src.match(new RegExp('i\\.' + name + '=function\\(([^)]*)\\)\\{'));
    if (!m) throw new Error('ACF helper missing: ' + name);
    let depth = 1, i = m.index + m[0].length;
    for (; i < src.length && depth; i++) { if (src[i] === '{') depth++; else if (src[i] === '}') depth--; }
    return 'function(' + m[1] + '){' + src.slice(m.index + m[0].length, i);
}

export function loadAcf() {
    const input = readFileSync(path.join(ACF_DIR, 'acf-input.min.js'), 'utf8');
    const core = readFileSync(path.join(ACF_DIR, 'acf.min.js'), 'utf8');
    const sha = createHash('sha256').update(input).digest('hex');
    const i = {}; const t = { extend: (...a) => Object.assign(...a) };
    // The vendor helpers close over jQuery (`t`) and the acf object (`i`); bind both.
    for (const n of ['isNumeric', 'parseArgs', 'strCamelCase', 'strPascalCase']) i[n] = new Function('t', 'i', 'return ' + helper(core, n))(t, i);
    const extend = (base, props) => {
        const C = function (data) { this.data = data; };
        C.prototype = Object.create(base ? base.prototype : Object.prototype);
        Object.assign(C.prototype, props); C.prototype.constructor = C;
        C.extend = (p) => extend(C, p);
        return C;
    };
    const jq = { extend: (...a) => Object.assign(...a) };
    const acf = { ...i, __: (s) => s, models: {}, Model: { extend: (p) => extend(null, p) } };
    const body8903 = slice(input, '8903(){', '},3858(){');
    const body2747 = slice(input, '2747(){', '},8903(){');
    new Function('acf', 'jQuery', '"use strict";' + body8903.replace(/^!function\(t\)\{/, '(function(t){').replace(/\}\(jQuery\)$/, '})(jQuery)'))(acf, jq);
    new Function('acf', 'jQuery', 'window', '"use strict";' + body2747.replace(/^!function\(t\)\{/, '(function(t){').replace(/\}\(jQuery\)$/, '})(jQuery)'))(acf, Object.assign(function () { return { }; }, jq), {});
    return { acf, sha };
}

/** Evaluate one rule exactly as acf.newCondition + calculate would, given the DOM-projected value. */
export function evaluate(acf, fieldType, operator, ruleValue, domValue) {
    const T = acf.getConditionTypes({ fieldType, operator })[0];
    const cond = T ? new T({ rule: { value: ruleValue, operator }, field: { val: () => domValue } }) : null;
    const match = (T || { prototype: { match: () => false } }).prototype.match;
    const result = match.call(cond || {}, { value: ruleValue, operator }, { val: () => domValue });
    return { conditionType: T ? T.prototype.type : null, result: !!result };
}
