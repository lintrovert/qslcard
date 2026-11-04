window.QslSpectrum = (() => {
  function mhz(value) {
    if (value === null || value === undefined || !/^\d+$/.test(String(value))) return '';
    const hz = BigInt(value);
    if (hz <= 0n) return '';
    const fraction = String(hz % 1000000n).padStart(6, '0').replace(/0+$/, '');
    return String(hz / 1000000n) + (fraction ? '.' + fraction : '') + ' MHz';
  }
  function label(frequency, band, receive) {
    const tx = mhz(frequency), rx = mhz(receive);
    const text = [tx, String(band || '').replace(/^(\d+(?:\.\d+)?)(cm|mm|m)$/, '$1 $2')].filter(Boolean).join(' / ') || '-';
    return rx && rx !== tx ? text + ' · RX ' + rx : text;
  }
  return {mhz, label};
})();
