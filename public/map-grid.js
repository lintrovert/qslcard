window.QslMaidenheadLayer = (() => {
  const levels = [
    {digits: 2, lng: 20, lat: 10},
    {digits: 4, lng: 2, lat: 1},
    {digits: 6, lng: 1 / 12, lat: 1 / 24},
    {digits: 8, lng: 1 / 120, lat: 1 / 240}
  ];
  return L.Layer.extend({
    onAdd(map) {
      if (!map.getPane('maidenhead')) {
        const pane = map.createPane('maidenhead');
        pane.style.zIndex = '300'; pane.style.pointerEvents = 'none';
      }
      this.canvas = L.DomUtil.create('canvas', 'maidenhead-grid', map.getPane('maidenhead'));
      this.canvas.setAttribute('aria-hidden', 'true');
      this.redraw();
    },
    onRemove() { this.canvas.remove(); },
    getEvents() { return {moveend: this.redraw, zoomend: this.redraw, resize: this.redraw}; },
    redraw() {
      const map = this._map;
      if (!map || !this.canvas) return;
      const size = map.getSize();
      const ratio = Math.min(window.devicePixelRatio || 1, 2);
      const canvas = this.canvas;
      canvas.width = Math.round(size.x * ratio); canvas.height = Math.round(size.y * ratio);
      canvas.style.width = `${size.x}px`; canvas.style.height = `${size.y}px`;
      L.DomUtil.setPosition(canvas, map.containerPointToLayerPoint([0, 0]));
      const ctx = canvas.getContext('2d'); ctx.scale(ratio, ratio);
      const bounds = map.getBounds();
      const south = Math.max(-90, bounds.getSouth()), north = Math.min(90, bounds.getNorth());
      const west = bounds.getWest(), east = bounds.getEast();
      if (south >= north || west >= east) return;
      const middle = map.getCenter();
      let level = levels[0];
      for (const candidate of levels.slice(1)) {
        const a = map.latLngToContainerPoint([middle.lat, middle.lng]);
        const b = map.latLngToContainerPoint([Math.min(89.9, middle.lat + candidate.lat), middle.lng + candidate.lng]);
        const count = ((east - west) / candidate.lng + 2) * ((north - south) / candidate.lat + 2);
        if (Math.abs(b.x - a.x) >= 72 && Math.abs(b.y - a.y) >= 32 && count <= 1200) level = candidate;
      }
      const x0 = Math.floor((west + 180) / level.lng), x1 = Math.ceil((east + 180) / level.lng);
      const y0 = Math.max(0, Math.floor((south + 90) / level.lat));
      const y1 = Math.min(Math.round(180 / level.lat), Math.ceil((north + 90) / level.lat));
      canvas.dataset.precision = String(level.digits);
      // Draw shared boundaries once; grid cells are not interactive map objects.
      ctx.beginPath();
      for (let x = x0; x <= x1; x++) {
        const lon = x * level.lng - 180;
        const a = map.latLngToContainerPoint([south, lon]), b = map.latLngToContainerPoint([north, lon]);
        ctx.moveTo(a.x, a.y); ctx.lineTo(b.x, b.y);
      }
      for (let y = y0; y <= y1; y++) {
        const lat = y * level.lat - 90;
        const a = map.latLngToContainerPoint([lat, west]), b = map.latLngToContainerPoint([lat, east]);
        ctx.moveTo(a.x, a.y); ctx.lineTo(b.x, b.y);
      }
      ctx.strokeStyle = 'rgba(0, 25, 30, 0.48)'; ctx.lineWidth = 2.5; ctx.stroke();
      ctx.strokeStyle = 'rgba(144, 230, 235, 0.72)'; ctx.lineWidth = .8; ctx.stroke();
      ctx.font = '600 11px sans-serif'; ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
      const stride = Math.max(1, Math.ceil(Math.sqrt((x1 - x0) * (y1 - y0) / 1200)));
      for (let x = x0; x < x1; x += stride) {
        for (let y = y0; y < y1; y += stride) {
          const lon = (x + .5) * level.lng - 180, lat = (y + .5) * level.lat - 90;
          const code = QslGrid.locator(lat, lon, level.digits);
          const labelWidth = ctx.measureText(code).width + 8;
          const nw = map.latLngToContainerPoint([(y + 1) * level.lat - 90, x * level.lng - 180]);
          const se = map.latLngToContainerPoint([y * level.lat - 90, (x + 1) * level.lng - 180]);
          const left = Math.max(0, nw.x), right = Math.min(size.x, se.x);
          const top = Math.max(0, nw.y), bottom = Math.min(size.y, se.y);
          if (right - left < labelWidth || bottom - top < 19) continue;
          const point = {x: (left + right) / 2, y: (top + bottom) / 2};
          ctx.fillStyle = 'rgba(12, 34, 38, 0.66)'; ctx.fillRect(point.x - labelWidth / 2, point.y - 8, labelWidth, 16);
          ctx.fillStyle = '#d9fcff'; ctx.fillText(code, point.x, point.y);
        }
      }
    }
  });
})();
