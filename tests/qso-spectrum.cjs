const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const context={window:{}};vm.runInNewContext(fs.readFileSync('public/qso-spectrum.js','utf8'),context);const s=context.window.QslSpectrum;
assert.equal(s.label(7076391,'40m',null),'7.076391 MHz / 40 m');
assert.equal(s.label(14074000,'20m',7076000),'14.074 MHz / 20 m · RX 7.076 MHz');
assert.equal(s.label(null,'40m',null),'40 m');assert.equal(s.label(0,'40m',0),'40 m');
assert.equal(s.label(7076000,'40m',7076000),'7.076 MHz / 40 m');
assert.equal(s.mhz('7500000000000'),'7500000 MHz');assert.equal(s.mhz(135700),'0.1357 MHz');assert.equal(s.mhz(-1),'');assert.equal(s.mhz('<script>'),'');
console.log('PASS: exact Hz to MHz, no guessed frequencies, null/zero, receive split and full supported range.');
