const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const context={window:{}};vm.runInNewContext(fs.readFileSync('public/qso-datetime.js','utf8'),context);const parse=context.window.QslDateTime.parse;
for(const value of ['202611152246','2026-11-15 22:46','2026-11-15T22:46',' 202611152246 ']){
 const result=parse(value);assert.equal(result.date,'2026-11-15');assert.equal(result.time,'22:46');assert.equal(result.value,'2026-11-15 22:46');
}
for(const value of ['', '20261115','20261115224','20261115224600','202611-15-15 22:46','202602292246','202602302246','202611152460','20261115235960','202613010000','202611000000','099911152246','2026-11-15 22:46Z','2026/11/15 22:46','2026-11-15 22:46:01'])assert.equal(parse(value),null,value);
assert.equal(parse('202402292359').value,'2024-02-29 23:59');assert.equal(parse('202601010000').value,'2026-01-01 00:00');
assert.equal(parse('20261115',true).value,'2026-11-15');assert.equal(parse('2026-11-15',true).time,'');
console.log('PASS: compact/formatted minute input, leap years, midnight, invalid/partial/overlong input, date-only filtering and no timezone conversion.');
