const { locatorToLatLng, latLngToLocator } = require('./vendor/qth-locator/index.cjs');

function center(locator) {
  const grid = String(locator || '').trim().toUpperCase();
  if (!/^[A-R]{2}[0-9]{2}(?:[A-X]{2}(?:[0-9]{2})?)?$/.test(grid)) return null;
  const point = locatorToLatLng(grid.length === 4 ? grid + 'AA' : grid.slice(0, 6));
  // qth-locator supplies six-character cell centres. Adjust for the requested precision.
  if (grid.length === 4) { point[0] += .5 - 1 / 48; point[1] += 1 - 1 / 24; }
  if (grid.length === 8) { point[0] += (Number(grid[7]) + .5) / 240 - 1 / 48; point[1] += (Number(grid[6]) + .5) / 120 - 1 / 24; }
  return point;
}
function locator(lat, lng, precision = 6) {
  if (!Number.isFinite(lat) || !Number.isFinite(lng) || lat < -90 || lat >= 90 || ![2, 4, 6, 8].includes(precision)) return null;
  const lon = ((lng + 180) % 360 + 360) % 360 - 180;
  const six = latLngToLocator(lat, lon).toUpperCase();
  if (precision <= 6) return six.slice(0, precision);
  return six + (Math.floor((lon + 180) * 120 + 1e-7) % 10) + (Math.floor((lat + 90) * 240 + 1e-7) % 10);
}
module.exports = {center, locator};
