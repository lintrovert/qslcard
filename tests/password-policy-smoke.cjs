const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const context = {window: {}, TextEncoder};
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../public/password-policy.js'), 'utf8'), context);
const cases = JSON.parse(fs.readFileSync(path.join(__dirname, 'password-policy-cases.json'), 'utf8'));
cases.push(['a'.repeat(71)+'1', true], ['a'.repeat(72)+'1', false], ['é'.repeat(35)+'A1', true], ['é'.repeat(36)+'A', false], ['abcdef1\ud800', false]);
cases.forEach(([value, expected], index) => assert.equal(context.window.QslPasswordPolicy.valid(value), expected, 'Case '+index));
// The Vue pages use web/src/lib/password.ts: same cases, same message, and every password form goes through it.
const ts = fs.readFileSync(path.join(__dirname, '../web/src/lib/password.ts'), 'utf8').replace(/^export /gm, '').replace(/\(password: string\)/, '(password)');
const port = {TextEncoder}; vm.runInNewContext(ts + '\nthis.valid = passwordValid; this.message = passwordMessage;', port);
assert.equal(port.message, context.window.QslPasswordPolicy.message, 'Same policy message');
cases.forEach(([value, expected], index) => assert.equal(port.valid(value), expected, 'Vue case '+index));
for (const file of ['components/settings/AccountTab.vue', 'public/PasswordResetPage.vue', 'public/RegisterPage.vue', 'components/settings/PlatformTab.vue']) {
  const source = fs.readFileSync(path.join(__dirname, '../web/src/'+file), 'utf8');
  assert.match(source, /from '@\/lib\/password'/, 'Uses the shared rule: '+file);
  assert(!/12[–-]72|minlength="12"/.test(source), 'Old password limit: '+file);
}
console.log('PASS: '+cases.length+' frontend policy cases and the Vue port with the same message and cases, used by all four password forms.');
