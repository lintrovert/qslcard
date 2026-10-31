const assert = require('node:assert/strict');
const {center, locator} = require('../public/grid-source.cjs');
function close(actual, expected) { actual.forEach((value, i) => assert.ok(Math.abs(value - expected[i]) < 1e-8, `${actual} != ${expected}`)); }
close(center('OM89'), [39.5, 117]);
close(center('om89xp'), [39 + 15.5 / 24, 116 + 23.5 / 12]);
close(center('OM89XP00'), [39 + 15 / 24 + .5 / 240, 116 + 23 / 12 + .5 / 120]);
close(center('AA00'), [-89.5, -179]);
close(center('RR99XX99'), [90 - .5 / 240, 180 - .5 / 120]);
for (const grid of ['', 'OL7', 'OM89X', 'OM89YY', 'SS00', 'OM89XP001', '<script>']) assert.equal(center(grid), null);
for (const grid of ['OM89', 'OM89XP', 'OM89XP00', 'OM89XP99', 'AA00', 'AA00AA00', 'RR99XX99', 'FN31PR12']) {
  const [lat, lon] = center(grid);
  assert.equal(locator(lat, lon, grid.length), grid);
  assert.equal(locator(lat, lon + 360, grid.length), grid);
  assert.equal(locator(lat, lon - 720, grid.length), grid);
  assert.equal(locator(lat, lon, 2), grid.slice(0, 2));
}
assert.equal(locator(0, 180, 4), 'AJ00');
for (const values of [[90, 0], [-91, 0], [NaN, 0], [0, Infinity], [0, 0, 3]]) assert.equal(locator(...values), null);
console.log('PASS: four/six/eight-character Maidenhead cell centres, lowercase, world edges, invalid locator rejection');
