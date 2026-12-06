import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

// Execute isolated, unmodified helpers from the operator-supplied licensed bundle.
// No native implementation text is copied into Git or distribution artifacts.
const [bundlePath, pairsPath] = process.argv.slice(2);
const source = fs.readFileSync(bundlePath, 'utf8');
const pairs = JSON.parse(fs.readFileSync(pairsPath, 'utf8'));
assert(source.length < 16 * 1024 * 1024 && pairs.length <= 100);
const context = vm.createContext({}, {codeGeneration: {strings: false, wasm: false}});
function expressionAt(start) {
  for (let end = start; end < Math.min(source.length, start + 32768); end++) {
    if (!',;}\n]'.includes(source[end])) continue;
    for (const length of [end - start, end - start + 1]) {
      if (!length) continue;
      const text = source.slice(start, start + length);
      try {
        const script = new vm.Script(`(${text})`);
        return script.runInContext(context, {timeout: 1000});
      } catch (error) {
        if (!(error instanceof SyntaxError) && error.name !== 'SyntaxError') throw error;
      }
    }
  }
  throw new Error('Supplied native helper boundary could not be verified');
}
const processor = source.indexOf('Qk=class');
const parser = source.indexOf('kj=class', processor);
assert(processor > 0 && parser > processor, 'Audited native client helper markers remain available');
for (const name of ['Do', 'jo', 'Ao', 'wo', 'jFe']) {
  const at = source.lastIndexOf(`${name}=`, processor);
  assert(at >= 0, `Native dependency ${name} exists`);
  context[name] = expressionAt(at + name.length + 1);
}
for (const name of ['Po', 'Fo', 'Io']) {
  const at = source.lastIndexOf(`function ${name}(`, processor);
  assert(at >= 0, `Native dependency ${name} exists`);
  context[name] = expressionAt(at);
}
context.Qk = expressionAt(processor + 3);
const operators = source.lastIndexOf('XIe=', parser);
assert(operators >= 0);
context.XIe = expressionAt(operators + 4);
context.kj = expressionAt(parser + 3);
for (const pair of pairs) {
  context.input = pair.conditionString;
  const native = vm.runInContext('kj.parseLogicalConditionString(input)', context, {timeout: 1000});
  assert.deepStrictEqual(JSON.parse(JSON.stringify(native)), pair.condition, `Native client parser matches ${pair.conditionString}`);
  process.stdout.write('PASS licensed native client condition parser matches canonical frontend condition\n');
}
