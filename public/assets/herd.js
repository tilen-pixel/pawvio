// "Sheep pen" – a tiny herding game for the admin. Every sheep is a real tracking event
// (click / lead / checkout / purchase) passed in by admin/index.php. You are the border collie:
// move the pointer, the flock runs away from you, get them all through the gate into the pen.
(() => {
  const root = document.getElementById('herd');
  if (!root) return;
  const events = JSON.parse(root.dataset.events || '[]');
  const canvas = root.querySelector('canvas');
  const ctx = canvas.getContext('2d');
  const hud = root.querySelector('[data-hud]');
  const again = root.querySelector('[data-again]');
  const BEST = 'pawvio-herd-best';
  const COLORS = { purchase: '#E09A3E', checkout: '#7aa6d9', lead: '#2C8A55', click: '#8a958e' };

  let W, H, dpr, pen, gate, sheep, dog, pointer, started, finished, t0, tEnd;

  function size() {
    dpr = Math.min(devicePixelRatio || 1, 2);
    W = root.clientWidth; H = Math.round(Math.min(560, Math.max(380, W * 0.56)));
    canvas.width = W * dpr; canvas.height = H * dpr; canvas.style.height = H + 'px';
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    const pw = Math.min(230, W * 0.28), ph = Math.min(230, H * 0.5);
    pen = { x: W - pw - 24, y: (H - ph) / 2, w: pw, h: ph };
    gate = { y1: H / 2 - ph * 0.22, y2: H / 2 + ph * 0.22 };
  }

  function reset() {
    size();
    const list = events.slice(0, 24);
    while (list.length < 10) list.push({ type: 'click', label: 'demo click' });
    sheep = list.map((e, i) => ({
      x: 40 + Math.random() * (W * 0.5), y: 40 + Math.random() * (H - 80),
      vx: 0, vy: 0, a: Math.random() * 6.28, type: e.type, label: e.label, penned: false, bob: Math.random() * 6,
    }));
    dog = { x: W * 0.62, y: H * 0.85, a: Math.PI };
    pointer = { x: dog.x, y: dog.y };
    started = finished = false; t0 = tEnd = 0;
    again.hidden = true;
    hudText();
    root.state = () => ({ sheep, pen, gate, W, H }); // read-only peek, used by the smoke test
  }

  // fence = pen rectangle minus the gate on its left side
  function fenceSegments() {
    const { x, y, w, h } = pen;
    return [
      [x, y, x + w, y], [x + w, y, x + w, y + h], [x, y + h, x + w, y + h],
      [x, y, x, gate.y1], [x, gate.y2, x, y + h],
    ];
  }

  function step() {
    // dog follows the pointer with a top speed, like a real dog that overshoots a bit
    const dx = pointer.x - dog.x, dy = pointer.y - dog.y, d = Math.hypot(dx, dy);
    const sp = Math.min(d, 7.5);
    if (d > 1) { dog.x += dx / d * sp; dog.y += dy / d * sp; dog.a = Math.atan2(dy, dx); }
    dog.moving = d > 2;

    let cx = 0, cy = 0, n = 0;
    for (const s of sheep) if (!s.penned) { cx += s.x; cy += s.y; n++; }
    if (n) { cx /= n; cy /= n; }
    const segs = fenceSegments();

    for (const s of sheep) {
      let ax = 0, ay = 0;
      const ddx = s.x - dog.x, ddy = s.y - dog.y, dd = Math.hypot(ddx, ddy) || 1;
      const fear = s.penned ? 60 : 150;
      if (dd < fear) { const f = (fear - dd) / fear; ax += ddx / dd * f * 1.25; ay += ddy / dd * f * 1.25; }
      if (!s.penned && n > 1 && dd < 260) { ax += (cx - s.x) * 0.0016; ay += (cy - s.y) * 0.0016; }
      for (const o of sheep) {
        if (o === s) continue;
        const ox = s.x - o.x, oy = s.y - o.y, od = Math.hypot(ox, oy);
        if (od > 0 && od < 26) { ax += ox / od * 0.35; ay += oy / od * 0.35; }
      }
      s.a += (Math.random() - 0.5) * 0.3;
      const graze = dd < fear ? 0 : 0.04;
      ax += Math.cos(s.a) * graze; ay += Math.sin(s.a) * graze;

      s.vx = (s.vx + ax) * 0.9; s.vy = (s.vy + ay) * 0.9;
      const v = Math.hypot(s.vx, s.vy), max = s.penned ? 1.2 : 3.4;
      if (v > max) { s.vx *= max / v; s.vy *= max / v; }

      let nx = s.x + s.vx, ny = s.y + s.vy;
      const R = 9; // sheep radius against the fence
      for (const [x1, y1, x2, y2] of segs) {
        if (x1 === x2) { // vertical fence: block crossing, keep R away on the side the sheep is on
          if (ny > Math.min(y1, y2) - R && ny < Math.max(y1, y2) + R) {
            const side = Math.sign(s.x - x1) || 1;
            if (side * (nx - x1) < R) { nx = x1 + side * R; s.vx *= -0.3; }
          }
        } else { // horizontal fence
          if (nx > Math.min(x1, x2) - R && nx < Math.max(x1, x2) + R) {
            const side = Math.sign(s.y - y1) || 1;
            if (side * (ny - y1) < R) { ny = y1 + side * R; s.vy *= -0.3; }
          }
        }
      }
      s.x = Math.max(14, Math.min(W - 14, nx)); s.y = Math.max(20, Math.min(H - 14, ny));
      if (s.penned) { // a penned sheep stays penned: the gate is one-way
        s.x = Math.max(pen.x + 12, Math.min(pen.x + pen.w - 10, s.x));
        s.y = Math.max(pen.y + 10, Math.min(pen.y + pen.h - 10, s.y));
      }
      if (!s.penned && s.x > pen.x + 18 && s.x < pen.x + pen.w && s.y > pen.y && s.y < pen.y + pen.h) {
        s.penned = true; s.pop = 1;
      }
      if (s.pop) s.pop = Math.max(0, s.pop - 0.03);
      s.bob += Math.hypot(s.vx, s.vy) * 0.25;
    }

    const left = sheep.filter(s => !s.penned).length;
    if (started && !finished && left === 0) {
      finished = true; tEnd = performance.now();
      const secs = (tEnd - t0) / 1000;
      const best = parseFloat(localStorage.getItem(BEST) || '0');
      if (!best || secs < best) localStorage.setItem(BEST, secs.toFixed(1));
      again.hidden = false;
    }
    hudText();
  }

  function hudText() {
    const penned = sheep ? sheep.filter(s => s.penned).length : 0;
    const secs = !started ? 0 : ((finished ? tEnd : performance.now()) - t0) / 1000;
    const best = localStorage.getItem(BEST);
    hud.textContent = finished
      ? `All ${sheep.length} events in the pen in ${secs.toFixed(1)} s. ${best ? 'Best: ' + best + ' s.' : ''}`
      : `${penned} / ${sheep ? sheep.length : 0} in the pen · ${secs.toFixed(1)} s${best ? ' · best ' + best + ' s' : ''}`;
  }

  // ---------- drawing ----------
  function grass() {
    ctx.fillStyle = '#cfe2b0'; ctx.fillRect(0, 0, W, H);
    ctx.fillStyle = '#c6dca6';
    for (let y = 0; y < H; y += 44) ctx.fillRect(0, y, W, 22);
    ctx.fillStyle = '#b5cf8f';
    for (let i = 0; i < 70; i++) { const x = (i * 137.5) % W, y = (i * 89.3) % H; ctx.fillRect(x, y, 2, 6); ctx.fillRect(x + 3, y + 1, 2, 5); }
  }
  function penDraw() {
    const { x, y, w, h } = pen;
    ctx.fillStyle = '#ecdba6'; ctx.fillRect(x, y, w, h);
    ctx.strokeStyle = '#d8c27f'; ctx.lineWidth = 1;
    for (let i = 0; i < 40; i++) { const px = x + (i * 53.7) % w, py = y + (i * 31.3) % h; ctx.beginPath(); ctx.moveTo(px, py); ctx.lineTo(px + 8, py + 3); ctx.stroke(); }
    ctx.strokeStyle = '#7a5532'; ctx.lineWidth = 5; ctx.lineCap = 'round';
    for (const [x1, y1, x2, y2] of fenceSegments()) {
      ctx.beginPath(); ctx.moveTo(x1, y1); ctx.lineTo(x2, y2); ctx.stroke();
      const len = Math.hypot(x2 - x1, y2 - y1), k = Math.max(1, Math.round(len / 34));
      ctx.fillStyle = '#5b3d22';
      for (let i = 0; i <= k; i++) { const px = x1 + (x2 - x1) * i / k, py = y1 + (y2 - y1) * i / k; ctx.fillRect(px - 4, py - 4, 8, 8); }
    }
    ctx.fillStyle = '#123A2C'; ctx.font = '600 13px Figtree, system-ui, sans-serif'; ctx.textAlign = 'center';
    ctx.fillText('jobs → sent', x + w / 2, y - 12);
    // open gate: two swung boards + an arrow
    ctx.strokeStyle = '#a07445'; ctx.lineWidth = 4;
    ctx.beginPath(); ctx.moveTo(x, gate.y1); ctx.lineTo(x - 26, gate.y1 - 14); ctx.moveTo(x, gate.y2); ctx.lineTo(x - 26, gate.y2 + 14); ctx.stroke();
    ctx.fillStyle = 'rgba(18,58,44,.35)'; ctx.font = '700 22px Figtree, system-ui, sans-serif';
    ctx.fillText('›', x - 44, H / 2 + 8);
  }
  function sheepDraw(s) {
    const a = Math.atan2(s.vy, s.vx) || 0, k = 1 + (s.pop || 0) * 0.35;
    ctx.save(); ctx.translate(s.x, s.y + Math.sin(s.bob) * 0.8); ctx.scale(k, k);
    ctx.fillStyle = 'rgba(0,0,0,.12)'; ctx.beginPath(); ctx.ellipse(0, 9, 13, 5, 0, 0, 7); ctx.fill();
    ctx.rotate(a);
    ctx.fillStyle = '#3b332c';
    for (const [lx, ly] of [[-7, -7], [-7, 7], [6, -7], [6, 7]]) ctx.fillRect(lx - 1.5 + Math.sin(s.bob + lx) * 1.5, ly - 1.5, 3, 3);
    ctx.fillStyle = '#fffaf0'; ctx.strokeStyle = '#e4d9c4'; ctx.lineWidth = 1;
    for (const [bx, by, r] of [[-5, -4, 7], [-5, 4, 7], [2, -5, 7], [2, 5, 7], [-1, 0, 8], [-9, 0, 6]]) { ctx.beginPath(); ctx.arc(bx, by, r, 0, 7); ctx.fill(); ctx.stroke(); }
    ctx.fillStyle = '#3b332c'; ctx.beginPath(); ctx.ellipse(11, 0, 5.5, 4.5, 0, 0, 7); ctx.fill();
    ctx.fillStyle = '#fff'; ctx.fillRect(12.5, -2.5, 1.6, 1.6); ctx.fillRect(12.5, 1, 1.6, 1.6);
    ctx.restore();
    // tag
    ctx.font = '600 10px Figtree, system-ui, sans-serif'; ctx.textAlign = 'center';
    const tw = ctx.measureText(s.label).width + 10;
    ctx.fillStyle = COLORS[s.type] || '#8a958e'; ctx.globalAlpha = s.penned ? 0.55 : 0.95;
    ctx.beginPath(); ctx.roundRect(s.x - tw / 2, s.y - 27, tw, 15, 7); ctx.fill();
    ctx.fillStyle = s.type === 'purchase' ? '#123A2C' : '#fff'; ctx.fillText(s.label, s.x, s.y - 16);
    ctx.globalAlpha = 1;
  }
  function dogDraw() {
    ctx.save(); ctx.translate(dog.x, dog.y);
    ctx.fillStyle = 'rgba(0,0,0,.15)'; ctx.beginPath(); ctx.ellipse(0, 10, 16, 5, 0, 0, 7); ctx.fill();
    ctx.rotate(dog.a);
    const wag = Math.sin(performance.now() / (dog.moving ? 60 : 160)) * 0.5;
    ctx.strokeStyle = '#1b1b1b'; ctx.lineWidth = 4; ctx.lineCap = 'round';
    ctx.beginPath(); ctx.moveTo(-14, 0); ctx.quadraticCurveTo(-22, wag * 10, -26, wag * 14); ctx.stroke();
    ctx.fillStyle = '#1b1b1b'; ctx.beginPath(); ctx.ellipse(-2, 0, 15, 8.5, 0, 0, 7); ctx.fill();
    ctx.fillStyle = '#f4efe6'; ctx.beginPath(); ctx.ellipse(7, 0, 5, 7, 0, 0, 7); ctx.fill();
    ctx.fillStyle = '#1b1b1b'; ctx.beginPath(); ctx.ellipse(15, 0, 7, 6, 0, 0, 7); ctx.fill();
    ctx.fillStyle = '#f4efe6'; ctx.beginPath(); ctx.ellipse(20, 0, 3.5, 2.2, 0, 0, 7); ctx.fill();
    ctx.fillStyle = '#1b1b1b'; ctx.beginPath(); ctx.ellipse(12, -6, 3, 4, -0.5, 0, 7); ctx.ellipse(12, 6, 3, 4, 0.5, 0, 7); ctx.fill();
    ctx.fillStyle = '#E09A3E'; ctx.fillRect(9, -5, 2.5, 10);
    ctx.restore();
  }
  function frame() {
    step();
    grass(); penDraw();
    for (const s of [...sheep].sort((p, q) => p.y - q.y)) sheepDraw(s);
    dogDraw();
    if (finished) {
      ctx.fillStyle = 'rgba(18,58,44,.85)'; ctx.beginPath(); ctx.roundRect(W / 2 - 200, H / 2 - 34, 400, 68, 20); ctx.fill();
      ctx.fillStyle = '#F3C98F'; ctx.font = 'italic 400 24px Fraunces, Georgia, serif'; ctx.textAlign = 'center';
      ctx.fillText('No event left behind.', W / 2, H / 2 + 2);
      ctx.fillStyle = '#e8efe9'; ctx.font = '500 13px Figtree, system-ui, sans-serif';
      ctx.fillText(`${sheep.length} events in ${((tEnd - t0) / 1000).toFixed(1)} s`, W / 2, H / 2 + 22);
    }
    if (!started) {
      ctx.fillStyle = 'rgba(18,58,44,.82)'; ctx.beginPath(); ctx.roundRect(W / 2 - 170, 16, 340, 34, 17); ctx.fill();
      ctx.fillStyle = '#fff'; ctx.font = '600 14px Figtree, system-ui, sans-serif'; ctx.textAlign = 'center';
      ctx.fillText('Move your pointer to steer the collie', W / 2, 38);
    }
    requestAnimationFrame(frame);
  }

  const move = e => {
    const r = canvas.getBoundingClientRect();
    pointer.x = e.clientX - r.left; pointer.y = e.clientY - r.top;
    if (!started) { started = true; t0 = performance.now(); }
  };
  canvas.addEventListener('pointermove', move);
  canvas.addEventListener('pointerdown', move);
  again.addEventListener('click', reset);
  addEventListener('resize', () => { const old = { W, H }; size(); for (const s of sheep) { s.x *= W / old.W; s.y *= H / old.H; } });
  if (!CanvasRenderingContext2D.prototype.roundRect) CanvasRenderingContext2D.prototype.roundRect = function (x, y, w, h) { this.rect(x, y, w, h); };
  reset();
  requestAnimationFrame(frame);
})();
