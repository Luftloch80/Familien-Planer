// Erklärvideos: animierte Zeichnungen mit Sprecherstimme (Sprachausgabe des Geräts)
// und Untertiteln. Ein Video besteht aus einer SVG-Zeichnung und Schritten; jeder
// Schritt blendet Teile der Zeichnung ein und spricht einen Satz.
(function () {
  'use strict';

  // ---------- Zeichenhilfen (Koordinaten: x nach rechts, y nach unten, Winkel in Grad gegen den Uhrzeigersinn) ----------
  const rad = (g) => (g * Math.PI) / 180;
  const pt = (cx, cy, r, g) => [cx + r * Math.cos(rad(g)), cy - r * Math.sin(rad(g))];
  const f = (n) => Math.round(n * 10) / 10;

  function line(id, x1, y1, x2, y2, cls = 'v-line') {
    return `<path id="${id}" class="v-el v-draw ${cls}" pathLength="1" d="M${f(x1)},${f(y1)} L${f(x2)},${f(y2)}"/>`;
  }
  // Gerade durch (cx,cy) in Richtung g, Länge l nach beiden Seiten
  function gerade(id, cx, cy, g, l, cls) {
    const [x1, y1] = pt(cx, cy, l, g);
    const [x2, y2] = pt(cx, cy, l, g + 180);
    return line(id, x1, y1, x2, y2, cls);
  }
  // Winkelbogen von Richtung g1 bis g2 (gegen den Uhrzeigersinn) als gefülltes Kreisstück
  function winkel(id, cx, cy, r, g1, g2, cls, text, textR) {
    const [x1, y1] = pt(cx, cy, r, g1);
    const [x2, y2] = pt(cx, cy, r, g2);
    const gross = ((g2 - g1 + 360) % 360) > 180 ? 1 : 0;
    const mitte = g1 + (((g2 - g1 + 360) % 360) / 2);
    const [tx, ty] = pt(cx, cy, textR || r + 16, mitte);
    return `<g id="${id}" class="v-el ${cls}">
      <path class="v-sector" d="M${f(cx)},${f(cy)} L${f(x1)},${f(y1)} A${r},${r} 0 ${gross} 0 ${f(x2)},${f(y2)} Z"/>
      ${text ? `<text x="${f(tx)}" y="${f(ty)}" class="v-angle-label">${text}</text>` : ''}
    </g>`;
  }
  function label(id, x, y, text, cls = '') {
    return `<text id="${id}" class="v-el v-label ${cls}" x="${f(x)}" y="${f(y)}">${text}</text>`;
  }
  function punkt(id, x, y) {
    return `<circle id="${id}" class="v-el v-point" cx="${f(x)}" cy="${f(y)}" r="4"/>`;
  }
  function box(id, x, y, w, h, text) {
    return `<g id="${id}" class="v-el v-box"><rect x="${x}" y="${y}" width="${w}" height="${h}" rx="8"/>
      <text x="${x + w / 2}" y="${y + h / 2 + 1}">${text}</text></g>`;
  }

  // ---------- Videos ----------
  function scheitelNeben() {
    const S = [200, 135];
    const g1 = 15, g2 = 85; // α = 70°
    const svg = [
      gerade('g1', ...S, g1, 175),
      gerade('g2', ...S, g2, 125),
      punkt('S', ...S), label('Sl', ...pt(...S, 72, 172), 'S'),
      winkel('a', ...S, 38, g1, g2, 'v-c1', 'α'),
      winkel('b', ...S, 30, g2, g1 + 180, 'v-c2', 'β'),
      winkel('a2', ...S, 38, g1 + 180, g2 + 180, 'v-c1', "α'"),
      winkel('b2', ...S, 30, g2 + 180, g1 + 360, 'v-c2', "β'"),
      box('fa', 14, 14, 150, 34, 'α = 70°'),
      box('fa2', 236, 212, 150, 34, "α' = 70°"),
      box('fb', 14, 212, 200, 34, 'β = 180° − 70° = 110°'),
      box('fb2', 236, 14, 150, 34, "β' = 110°"),
    ].join('');
    return {
      id: 'scheitel-neben',
      titel: 'Scheitelwinkel und Nebenwinkel',
      svg,
      schritte: [
        { say: 'Zwei Geraden schneiden sich in einem Punkt. Diesen Punkt nennen wir Scheitelpunkt S.', show: ['g1', 'g2', 'S', 'Sl'] },
        { say: 'Dieser Winkel heißt Alpha. Er ist hier 70 Grad groß.', show: ['a', 'fa'] },
        { say: 'Genau gegenüber liegt sein Scheitelwinkel, Alpha Strich. Scheitelwinkel sind immer gleich groß. Also ist auch Alpha Strich 70 Grad.', show: ['a2', 'fa2'] },
        { say: 'Direkt neben Alpha liegt der Winkel Beta. Alpha und Beta liegen nebeneinander an einer Geraden. Sie heißen Nebenwinkel.', show: ['b'] },
        { say: 'Nebenwinkel ergeben zusammen immer 180 Grad. Beta ist also 180 minus 70, das sind 110 Grad.', show: ['fb'] },
        { say: 'Beta Strich liegt Beta gegenüber. Es ist sein Scheitelwinkel und deshalb auch 110 Grad.', show: ['b2', 'fb2'] },
        { say: 'Merke: An einer Kreuzung gibt es nur zwei verschiedene Winkelgrößen. Kennst du einen Winkel, kannst du alle vier ausrechnen.', highlight: ['a', 'a2', 'b', 'b2'] },
      ],
    };
  }

  function stufeWechsel() {
    const yo = 85, yu = 185, steig = 60; // Schnittwinkel 60°
    const xo = 225, xu = xo - (yu - yo) / Math.tan(rad(steig));
    const svg = [
      line('p1', 20, yo, 380, yo), line('p2', 20, yu, 380, yu),
      label('pm1', 30, yo - 10, '▸▸', 'v-mark'), label('pm2', 30, yu - 10, '▸▸', 'v-mark'),
      gerade('t', (xo + xu) / 2, (yo + yu) / 2, steig, 125, 'v-line v-line-t'),
      punkt('P1', xo, yo), punkt('P2', xu, yu),
      winkel('o', xo, yo, 32, 0, steig, 'v-c1', '60°', 50),
      winkel('u', xu, yu, 32, 0, steig, 'v-c1', '60°', 50),
      winkel('w', xo, yo, 32, 180, 180 + steig, 'v-c2', '60°', 50),
      `<path id="z" class="v-el v-draw v-z" pathLength="1" d="M${f(xo - 70)},${yo} L${f(xo)},${yo} L${f(xu)},${yu} L${f(xu + 70)},${yu}"/>`,
      box('fs', 6, 214, 192, 34, 'Stufenwinkel: gleich groß'),
      box('fw', 202, 214, 192, 34, 'Wechselwinkel: gleich groß'),
      box('fp', 80, 12, 240, 34, 'Nur bei parallelen Geraden!'),
    ].join('');
    return {
      id: 'stufe-wechsel',
      titel: 'Stufenwinkel und Wechselwinkel',
      svg,
      schritte: [
        { say: 'Hier siehst du zwei parallele Geraden. Die kleinen Pfeile zeigen: Sie laufen nebeneinander her und treffen sich nie.', show: ['p1', 'p2', 'pm1', 'pm2'] },
        { say: 'Eine dritte Gerade schneidet beide. So entsteht eine doppelte Geradenkreuzung mit zwei Schnittpunkten.', show: ['t', 'P1', 'P2'] },
        { say: 'Am oberen Schnittpunkt entsteht dieser Winkel. Er ist 60 Grad groß.', show: ['o'] },
        { say: 'Am unteren Schnittpunkt liegt an genau der gleichen Stelle sein Stufenwinkel. Stufenwinkel liegen auf derselben Seite der schneidenden Geraden, wie zwei Stufen übereinander. Sie sind gleich groß, also auch 60 Grad.', show: ['u', 'fs'] },
        { say: 'Jetzt der Wechselwinkel. Er liegt zwischen den beiden Parallelen, aber auf der anderen Seite der schneidenden Geraden. Fahr das Z mit dem Finger nach.', show: ['w', 'z'], hide: ['o'] },
        { say: 'Auch Wechselwinkel sind gleich groß. Der Winkel oben links ist also wieder 60 Grad.', show: ['fw'] },
        { say: 'Aber Achtung: Stufenwinkel und Wechselwinkel sind nur dann gleich groß, wenn die beiden Geraden wirklich parallel sind.', show: ['fp'] },
      ],
    };
  }

  function dreieck() {
    const A = [80, 215], B = [320, 215], C = [215, 55];
    const mid = (P, Q) => [(P[0] + Q[0]) / 2, (P[1] + Q[1]) / 2];
    const richt = (P, Q) => (Math.atan2(-(Q[1] - P[1]), Q[0] - P[0]) * 180) / Math.PI;
    const ma = mid(B, C), mb = mid(A, C), mc = mid(A, B);
    const svg = [
      line('sc', ...A, ...B, 'v-line v-side'), line('sa', ...B, ...C, 'v-line v-side'), line('sb', ...C, ...A, 'v-line v-side'),
      punkt('pA', ...A), punkt('pB', ...B), punkt('pC', ...C),
      label('lA', A[0] - 18, A[1] + 18, 'A', 'v-big'), label('lB', B[0] + 16, B[1] + 18, 'B', 'v-big'), label('lC', C[0], C[1] - 14, 'C', 'v-big'),
      label('la', ma[0] + 16, ma[1] - 4, 'a', 'v-big v-side-label'), label('lb', mb[0] - 18, mb[1] - 4, 'b', 'v-big v-side-label'), label('lc', mc[0], mc[1] + 22, 'c', 'v-big v-side-label'),
      line('ha', ...B, ...C, 'v-line v-hl'), line('hb', ...C, ...A, 'v-line v-hl'), line('hc', ...A, ...B, 'v-line v-hl'),
      winkel('wa', ...A, 34, 0, richt(A, C), 'v-c1', 'α'),
      winkel('wb', ...B, 34, richt(B, C), 180, 'v-c2', 'β'),
      winkel('wc', ...C, 30, richt(C, A), richt(C, B) + 360, 'v-c3', 'γ'),
      `<path id="uhr" class="v-el v-draw v-z" pathLength="1" d="M${A[0] + 30},${A[1] - 8} Q${(A[0] + B[0]) / 2},${A[1] - 40} ${B[0] - 30},${B[1] - 8} Q${B[0] - 40},${(B[1] + C[1]) / 2} ${C[0] + 6},${C[1] + 34}"/>`,
      box('fr', 14, 12, 190, 34, 'Seite a liegt A gegenüber'),
    ].join('');
    return {
      id: 'dreieck',
      titel: 'Ein Dreieck richtig beschriften',
      svg,
      schritte: [
        { say: 'Ein Dreieck hat drei Seiten und drei Eckpunkte.', show: ['sc', 'sa', 'sb'] },
        { say: 'Die Eckpunkte bekommen große Buchstaben: A, B und C. Wir beschriften sie gegen den Uhrzeigersinn.', show: ['pA', 'lA', 'pB', 'lB', 'pC', 'lC', 'uhr'] },
        { say: 'Jede Seite heißt wie der Eckpunkt, der ihr gegenüberliegt. Gegenüber von A liegt die Seite klein a.', show: ['ha', 'la', 'fr'], hide: ['uhr'] },
        { say: 'Gegenüber von B liegt die Seite klein b. Und gegenüber von C liegt die Seite klein c.', show: ['hb', 'lb', 'hc', 'lc'], hide: ['ha', 'fr'] },
        { say: 'Die Winkel bekommen griechische Buchstaben: Alpha bei A, Beta bei B und Gamma bei C.', show: ['wa', 'wb', 'wc'], hide: ['hb', 'hc'] },
        { say: 'Merke: Seite a verbindet B und C. Sie liegt A gegenüber und nicht an A dran. Und zusammen ergeben die drei Winkel immer 180 Grad.', highlight: ['wa', 'wb', 'wc'] },
      ],
    };
  }

  const VIDEOS = {
    'Geometrie: Winkel und Dreiecke': [scheitelNeben(), stufeWechsel(), dreieck()],
  };

  // ---------- Abspieler ----------
  function deutscheStimme() {
    if (!('speechSynthesis' in window)) return null;
    const stimmen = window.speechSynthesis.getVoices().filter((v) => /^de(-|_|$)/i.test(v.lang));
    return stimmen.find((v) => /premium|enhanced|siri|anna|helena|katja/i.test(v.name)) || stimmen[0] || null;
  }

  function player(root, video) {
    let i = -1, laeuft = false, timer = null, token = 0;
    root.innerHTML = `
      <div class="v-player">
        <div class="v-stage"><svg viewBox="0 0 400 260" role="img" aria-label="${video.titel}">${video.svg}</svg></div>
        <div class="v-sub" aria-live="polite">Drücke ▶, um das Video zu starten.</div>
        <div class="v-bar"><span style="width:0%"></span></div>
        <div class="v-controls">
          <button type="button" class="btn" data-v="zurueck" aria-label="Schritt zurück">⏮</button>
          <button type="button" class="btn primary" data-v="play" aria-label="Abspielen">▶ Abspielen</button>
          <button type="button" class="btn" data-v="weiter" aria-label="Nächster Schritt">⏭</button>
          <button type="button" class="btn ghost" data-v="neu" aria-label="Von vorn">↺ Von vorn</button>
        </div>
      </div>`;
    const svg = root.querySelector('svg');
    const sub = root.querySelector('.v-sub');
    const bar = root.querySelector('.v-bar span');
    const playBtn = root.querySelector('[data-v="play"]');
    const el = (id) => svg.querySelector('#' + CSS.escape(id));

    // Zustand bis einschließlich Schritt n herstellen (für Vor/Zurück)
    function zustand(n) {
      svg.querySelectorAll('.v-el').forEach((e) => e.classList.remove('v-on', 'v-hi', 'v-instant'));
      for (let k = 0; k <= n; k++) {
        const s = video.schritte[k];
        (s.show || []).forEach((id) => { const e = el(id); if (e) { e.classList.add('v-on'); if (k < n) e.classList.add('v-instant'); } });
        (s.hide || []).forEach((id) => { const e = el(id); if (e) e.classList.remove('v-on'); });
      }
      const s = video.schritte[n];
      (s && s.highlight || []).forEach((id) => { const e = el(id); if (e) e.classList.add('v-hi'); });
      sub.textContent = s ? s.say : '';
      bar.style.width = `${Math.round(((n + 1) / video.schritte.length) * 100)}%`;
    }

    function sprich(text, fertig) {
      const meinToken = ++token;
      const done = () => { if (meinToken === token) fertig(); };
      if (!('speechSynthesis' in window)) {
        timer = setTimeout(done, Math.max(2500, text.split(/\s+/).length * 420));
        return;
      }
      window.speechSynthesis.cancel();
      const u = new SpeechSynthesisUtterance(text);
      u.lang = 'de-DE';
      u.rate = 0.95;
      const v = deutscheStimme();
      if (v) u.voice = v;
      u.onend = () => { timer = setTimeout(done, 600); };
      u.onerror = () => { timer = setTimeout(done, Math.max(2500, text.split(/\s+/).length * 420)); };
      window.speechSynthesis.speak(u);
    }

    function schritt(n) {
      clearTimeout(timer);
      if (n >= video.schritte.length) { stop(); sub.textContent = '✔ Fertig! Drücke ↺, um es nochmal anzusehen.'; return; }
      i = n;
      zustand(i);
      if (laeuft) sprich(video.schritte[i].say, () => { if (laeuft) schritt(i + 1); });
    }
    function play() {
      laeuft = true;
      playBtn.textContent = '⏸ Pause';
      schritt(i < 0 || i >= video.schritte.length - 1 ? (i < 0 ? 0 : i) : i);
    }
    function stop() {
      laeuft = false;
      token++;
      clearTimeout(timer);
      if ('speechSynthesis' in window) window.speechSynthesis.cancel();
      playBtn.textContent = '▶ Abspielen';
    }
    root.querySelector('.v-controls').addEventListener('click', (e) => {
      const b = e.target.closest('[data-v]');
      if (!b) return;
      const a = b.dataset.v;
      if (a === 'play') { if (laeuft) stop(); else { if (i >= video.schritte.length - 1) i = -1; play(); if (i < 0) schritt(0); } }
      if (a === 'weiter') { const w = laeuft; stop(); laeuft = w; schritt(Math.min(i + 1, video.schritte.length - 1)); if (w) playBtn.textContent = '⏸ Pause'; }
      if (a === 'zurueck') { const w = laeuft; stop(); laeuft = w; schritt(Math.max(i - 1, 0)); if (w) playBtn.textContent = '⏸ Pause'; }
      if (a === 'neu') { stop(); i = -1; zustand(-1); svg.querySelectorAll('.v-el').forEach((x) => x.classList.remove('v-on', 'v-hi')); sub.textContent = 'Drücke ▶, um das Video zu starten.'; bar.style.width = '0%'; }
    });
    // Beim Verlassen der Seite nicht weitersprechen
    const obs = new MutationObserver(() => { if (!document.body.contains(root)) { stop(); obs.disconnect(); } });
    obs.observe(document.body, { childList: true, subtree: true });
    return { stop };
  }

  window.LERN = window.LERN || {};
  window.LERN.videos = {
    fuer: (titel) => VIDEOS[titel] || [],
    player,
  };
  // Stimmen werden in manchen Browsern erst nachgeladen
  if ('speechSynthesis' in window) window.speechSynthesis.onvoiceschanged = () => {};
})();
