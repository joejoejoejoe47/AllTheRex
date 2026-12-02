// Daily challenge, achievements, hints, recipe book, speedrun, viral shares and Morse coins.
import { sfx, ico, artHtml, esc, confetti, svg, safeEmoji } from './fx.js?v=48';

/** Display-only length class so long names shrink and clamp to 2 lines. Does not change the stored name. */
export function nameClass(name) {
  const n = String(name || '').length;
  return n > 18 ? ' xlong' : n > 10 ? ' long' : '';
}
export function nameVars(name) {
  const n = String(name || '').length;
  const ns = n <= 10 ? 13 : n <= 14 ? 12 : n <= 18 ? 11 : n <= 24 ? 10 : 9;
  return `--ns:${ns}px`;
}

export function applyMe(state, d) {
  state.daily = d.daily || state.daily || null;
  state.hints = d.hints || state.hints || { left: 3, used: 0, limit: 3 };
  state.progress = d.progress || state.progress || { unlocked: 0, world: 0, pct: 0 };
  state.badges = d.badges || state.badges || [];
  state.referral = d.referral || state.referral || null;
  state.morse = d.morse || state.morse || null;
  state.deepestTree = d.deepestTree || state.deepestTree || null;
  state.mineTree = d.mineTree || state.mineTree || null;
  if (state.daily) cacheDaily(state.daily);
  else {
    const cached = readDailyCache();
    if (cached) state.daily = cached;
  }
}

function dailyCacheKey(day) {
  return 'cc_daily_chain_' + (day || '');
}

function cacheDaily(d) {
  if (!d?.day) return;
  try {
    localStorage.setItem(dailyCacheKey(d.day), JSON.stringify({
      day: d.day, level: d.level, steps: d.steps, stepsLabel: d.stepsLabel,
      difficulty: d.difficulty, difficultyLabel: d.difficultyLabel, difficultyBlurb: d.difficultyBlurb,
      totalLevels: d.totalLevels, tiers: d.tiers,
      target: d.target, solved: d.solved, cleared: d.cleared, score: d.score,
      streak: d.streak, share: d.share, solvedKeys: d.solvedKeys, history: d.history,
    }));
  } catch {}
}

function readDailyCache() {
  try {
    const day = new Date().toISOString().slice(0, 10);
    const raw = localStorage.getItem(dailyCacheKey(day));
    return raw ? JSON.parse(raw) : null;
  } catch { return null; }
}

export function rarityClass(el) {
  const r = (el?.rarity || 'Common').toLowerCase();
  return r === 'legendary' ? 'r-leg' : r === 'epic' ? 'r-epic' : r === 'rare' ? 'r-rare' : 'r-common';
}


function dailyLevelLine(d) {
  const cleared = !!(d?.cleared || (d?.solved && !d?.level));
  const level = d?.level || 1;
  const total = d?.totalLevels || 5;
  const diff = d?.difficultyLabel || '';
  const blurb = d?.difficultyBlurb || d?.stepsLabel || '';
  let line = 'Level ' + level + ' of ' + total;
  if (diff) line += ' · ' + diff;
  else if (blurb) line += ' · ' + blurb;
  if (cleared) line += ' · Chain complete';
  return line;
}

function dailyRampHtml(d) {
  const tiers = d?.tiers || [];
  if (!tiers.length) return '';
  const items = tiers.map((t) => `<li class="${t.state || ''}" title="${esc(t.blurb || t.label)}"><span class="n">${t.level}</span> ${esc(t.label)}</li>`).join('');
  return `<ol class="db-ramp" id="dailyRamp">${items}</ol>`;
}

export function playChrome(state) {
  const d = state.daily;
  const h = state.hints || { left: 3 };
  const target = d?.target;
  const cleared = !!(d?.cleared || (d?.solved && !d?.level));
  const level = d?.level || 1;
  const stepsLab = d?.difficultyBlurb || d?.stepsLabel || '';
  return `
    <div class="daily-bar rl-daily${cleared ? ' solved' : ''}" id="dailyBar">
      <div class="db-main">
        <div class="db-kicker">Daily Challenge${d?.day ? ' · ' + d.day : ''}</div>
        <div class="db-level">${esc(dailyLevelLine(d))}</div>
        ${dailyRampHtml(d)}
        <div class="db-target">${target ? `${ico(target.emoji)} <b>Make ${esc(target.name)}</b>` : 'Loading today’s target…'}
          ${cleared ? '<span class="db-done">Solved</span>' : ''}</div>
        ${stepsLab && !cleared ? `<div class="db-blurb">${esc(stepsLab)}</div>` : ''}
      </div>
      <div class="db-meta">
        <span class="db-streak" title="Daily streak">🔥 ${d?.streak || 0}</span>
        <span class="db-score" title="Daily score">★ ${d?.score || 0}</span>
        <button class="mini-btn" id="hintBtn" ${h.left <= 0 ? 'disabled' : ''}>Hint · ${h.left}</button>
        <button class="mini-btn hint-buy" id="hintBuy">Get 3 hints · ${h.packCost || 25} coins</button>
        <button class="mini-btn" id="dailyShare" ${(d?.score || cleared) ? '' : 'hidden'}>Share</button>
      </div>
    </div>`;
}

export function bindPlayChrome({ api, toast, state, go, openRecipe, renderStrip }) {
  const hint = $('#hintBtn');
  if (hint) hint.onclick = async () => {
    try {
      const d = await api('hint', {});
      state.hints = d.hints || state.hints;
      hint.textContent = 'Hint · ' + (state.hints.left ?? 0);
      hint.disabled = (state.hints.left ?? 0) <= 0;
      toast(`Try ${d.a.name} + ${d.b.name} — ${d.tease || 'it makes something new!'}`);
      showHintRings([d.a?.id, d.b?.id], state, renderStrip);
      if (d.badges) showBadges(d.badges, toast);
    } catch (e) {
      toast(e.message);
      if (e.status === 429) {
        const buy = $('#hintBuy');
        if (buy) buy.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
      }
    }
  };
  const buy = $('#hintBuy');
  if (buy) buy.onclick = async () => {
    if (!state.morse?.signedIn) {
      toast('Sign in to buy hints with Morse coins.');
      try { (await import('./auth.js?v=43')).openAuth('enter'); } catch {}
      return;
    }
    buy.disabled = true;
    try {
      const d = await api('hint/buy', {});
      state.hints = d.hints || state.hints;
      if (d.morse) state.morse = { ...(state.morse || {}), ...d.morse };
      const hb = $('#hintBtn');
      if (hb) {
        hb.textContent = 'Hint · ' + (state.hints.left ?? 0);
        hb.disabled = (state.hints.left ?? 0) <= 0;
      }
      toast('+' + (d.bought || 3) + ' hints! ' + (d.cost || 25) + ' Morse coins spent.');
      try {
        const auth = await import('./auth.js?v=43');
        auth.syncCoins(state);
        document.getElementById('ccCoins')?.classList.add('coin-pop');
        setTimeout(() => document.getElementById('ccCoins')?.classList.remove('coin-pop'), 700);
      } catch {}
    } catch (e) {
      if (e.status === 401) {
        toast('Sign in to buy hints with Morse coins.');
        try { (await import('./auth.js?v=43')).openAuth('enter'); } catch {}
      } else toast(e.message);
    } finally { buy.disabled = false; }
  };
  const share = $('#dailyShare');
  if (share) share.onclick = () => shareDaily(state, toast);
  announceAutoDaily(state, toast);
}

function toastDailyCoins(d, toast) {
  const n = d?.justCoins || 0;
  if (!n || !toast) return;
  d.justCoins = 0;
  toast('+' + n + ' Morse coins', 3200);
}

function announceAutoDaily(state, toast) {
  const d = state.daily;
  toastDailyCoins(d, toast);
  const skipped = d?.autoSolved || [];
  if (!skipped.length) return;
  d.autoSolved = [];
  paintDailyBar(state);
  const pts = skipped.reduce((s, x) => s + (x.scoreGain || 0), 0);
  const names = skipped.map((x) => x.name).join(', ');
  const n = skipped.length;
  const gain = pts ? ' · +' + pts + ' pts' : '';
  if (d.cleared) {
    toast(`You already had ${names}! ${n} daily level${n === 1 ? '' : 's'} claimed${gain}. Chain complete!`, 4200);
    setTimeout(() => dailyWin(state, toast), 700);
  } else {
    const next = d.target?.name ? ` Next: Make ${d.target.name}.` : '';
    toast(`You already had ${names}! ${n} daily level${n === 1 ? '' : 's'} claimed${gain}.${next}`, 4200);
    popDailyLevel({ ...d, justName: skipped[skipped.length - 1].name, scoreGain: pts }, toast);
  }
}

function showHintRings(ids, state, renderStrip) {
  const next = [...new Set((ids || []).map((id) => Number(id)).filter((id) => id > 0))];
  state.hintRingIds = next;
  const missing = next.some((id) => !document.querySelector(`#strip .el[data-id="${id}"]`));
  if (missing && state.filter) {
    state.filter = '';
    const inp = document.querySelector('#elSearch');
    if (inp) inp.value = '';
  }
  if (typeof renderStrip === 'function') renderStrip();
  requestAnimationFrame(() => {
    const cards = next.map((id) => document.querySelector(`#strip .el[data-id="${id}"]`)).filter(Boolean);
    const hidden = cards.find((el) => !isCardMostlyVisible(el)) || cards[0];
    if (hidden) scrollHintCard(hidden);
  });
}

function isCardMostlyVisible(el) {
  const box = el.closest('.el-section') || el.closest('#strip') || el.parentElement;
  if (!box) return true;
  const br = el.getBoundingClientRect();
  const bb = box.getBoundingClientRect();
  const w = Math.min(br.right, bb.right) - Math.max(br.left, bb.left);
  const h = Math.min(br.bottom, bb.bottom) - Math.max(br.top, bb.top);
  return w > br.width * 0.6 && h > br.height * 0.6;
}

function scrollHintCard(el) {
  const section = el.closest('.el-section');
  const strip = el.closest('#strip');
  const box = (section && section.scrollHeight > section.clientHeight + 4) ? section
    : (strip && strip.scrollWidth > strip.clientWidth + 4) ? strip
    : null;
  if (!box) {
    el.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'center' });
    return;
  }
  const br = el.getBoundingClientRect();
  const bb = box.getBoundingClientRect();
  const pad = 16;
  if (box.scrollHeight > box.clientHeight + 4) {
    let next = box.scrollTop;
    if (br.bottom > bb.bottom - pad) next += br.bottom - (bb.bottom - pad);
    else if (br.top < bb.top + pad) next -= (bb.top + pad) - br.top;
    box.scrollTo({ top: Math.max(0, next), behavior: 'smooth' });
  }
  if (box.scrollWidth > box.clientWidth + 4) {
    let next = box.scrollLeft;
    if (br.right > bb.right - pad) next += br.right - (bb.right - pad);
    else if (br.left < bb.left + pad) next -= (bb.left + pad) - br.left;
    box.scrollTo({ left: Math.max(0, next), behavior: 'smooth' });
  }
}

export function clearHintRing(state, id) {
  if (!Array.isArray(state.hintRingIds) || !state.hintRingIds.length) return;
  if (id == null) state.hintRingIds = [];
  else {
    const n = Number(id);
    state.hintRingIds = state.hintRingIds.filter((x) => Number(x) !== n);
  }
  const sel = id == null ? '#strip .el.hint-ring' : `#strip .el.hint-ring[data-id="${id}"]`;
  document.querySelectorAll(sel).forEach((n) => n.classList.remove('hint-ring'));
  const leftover = document.querySelector('#strip .el.hint-ring');
  if (leftover) requestAnimationFrame(() => scrollHintCard(leftover));
}

export function onCombineExtras(res, { state, toast, shake, burst }) {
  if (res.daily) state.daily = res.daily;
  if (res.progress) state.progress = res.progress;
  if (res.me) state.me = res.me;
  const rarity = res.result?.rarity || 'Common';
  shake(rarity === 'Legendary' ? 0.7 : rarity === 'Epic' ? 0.45 : 0.28);
  burst(rarity);
  if (res.badges?.length) {
    state.badges = mergeBadges(state.badges, res.badges);
    showBadges(res.badges, toast);
  }
  if (res.coins?.justGranted) {
    toast(`+${res.coins.justGranted} Morse coins for your First Discovery!`);
  }
  if (res.daily?.justCoins) {
    toastDailyCoins(res.daily, toast);
  }
  if (res.daily) cacheDaily(res.daily);
  if (res.daily) paintDailyBar(state);
  if (res.daily?.justSolved) {
    const d = res.daily;
    const extra = d.autoSolved || [];
    d.autoSolved = [];
    if (extra.length) {
      const names = extra.map((x) => x.name).join(', ');
      const pts = (d.scoreGain || 0) + extra.reduce((s, x) => s + (x.scoreGain || 0), 0);
      toast(`Solved ${d.justName || 'it'}! You already had ${names} too · +${pts} pts.`, 4000);
    }
    if (d.clearedAll || d.cleared) {
      setTimeout(() => dailyWin(state, toast), 600);
    } else {
      popDailyLevel(d, toast);
    }
  } else if (res.daily?.autoSolved?.length) {
    announceAutoDaily(state, toast);
  }
  const bar = document.querySelector('#worldBar span');
  if (bar && state.progress) {
    bar.textContent = `${state.progress.unlocked} / ${state.progress.world} unlocked`;
    const i = document.querySelector('#worldBar .wb-track i');
    if (i) i.style.width = (state.progress.pct || 0) + '%';
  }
}

function paintDailyBar(state) {
  const db = document.querySelector('#dailyBar');
  if (!db) return;
  const d = state.daily;
  if (!d) return;
  const cleared = !!d.cleared;
  const level = d.level || 1;
  const stepsLab = d.difficultyBlurb || d.stepsLabel || '';
  const target = d.target;
  db.classList.toggle('solved', cleared);
  db.classList.add('rl-daily');
  const kicker = db.querySelector('.db-kicker');
  if (kicker) kicker.textContent = 'Daily Challenge' + (d.day ? ' · ' + d.day : '');
  let lvl = db.querySelector('.db-level');
  if (!lvl) {
    lvl = document.createElement('div');
    lvl.className = 'db-level';
    db.querySelector('.db-main')?.insertBefore(lvl, db.querySelector('.db-target'));
  }
  lvl.textContent = dailyLevelLine(d);
  let ramp = db.querySelector('#dailyRamp');
  const rampHtml = dailyRampHtml(d);
  if (ramp && rampHtml) ramp.outerHTML = rampHtml;
  else if (!ramp && rampHtml) lvl.insertAdjacentHTML('afterend', rampHtml);
  let blurb = db.querySelector('.db-blurb');
  if (stepsLab && !cleared) {
    if (!blurb) {
      blurb = document.createElement('div');
      blurb.className = 'db-blurb';
      db.querySelector('.db-target')?.insertAdjacentElement('afterend', blurb);
    }
    blurb.textContent = stepsLab;
    blurb.hidden = false;
  } else if (blurb) {
    blurb.hidden = true;
  }
  const tgt = db.querySelector('.db-target');
  if (tgt && target) {
    tgt.innerHTML = `${ico(target.emoji)} <b>Make ${esc(target.name)}</b>${cleared ? '<span class="db-done">Solved</span>' : ''}`;
  }
  const st = db.querySelector('.db-streak');
  if (st) st.textContent = '🔥 ' + (d.streak || 0);
  let sc = db.querySelector('.db-score');
  if (!sc) {
    sc = document.createElement('span');
    sc.className = 'db-score';
    sc.title = 'Daily score';
    db.querySelector('.db-meta')?.insertBefore(sc, db.querySelector('#hintBtn'));
  }
  sc.textContent = '★ ' + (d.score || 0);
  const sh = document.querySelector('#dailyShare');
  if (sh) sh.hidden = !(d.score || cleared);
}

function popDailyLevel(d, toast) {
  const db = document.querySelector('#dailyBar');
  if (db) {
    db.classList.remove('daily-pop');
    void db.offsetWidth;
    db.classList.add('daily-pop');
    setTimeout(() => db.classList.remove('daily-pop'), 1400);
  }
  try { confetti(); } catch {}
  const name = d.target?.name || 'the next target';
  const lab = d.difficultyLabel ? (d.difficultyLabel + (d.difficultyBlurb || d.stepsLabel ? ' · ' + (d.difficultyBlurb || d.stepsLabel) : '')) : (d.stepsLabel || '');
  const gain = d.scoreGain ? ' +' + d.scoreGain + ' pts.' : '';
  const just = d.justName ? 'Solved ' + d.justName + '!' : 'Solved!';
  toast(`${just} Level ${d.level} of ${d.totalLevels || 5}${lab ? ' · ' + lab : ''} — Make ${name}.${gain}`, 3600);
}

function mergeBadges(all, added) {
  const map = new Map((all || []).map((b) => [b.id, b]));
  for (const b of added) map.set(b.id, { ...map.get(b.id), ...b, unlocked: true });
  return [...map.values()];
}

export function showBadges(badges, toast) {
  badges.forEach((b, i) => {
    setTimeout(() => toast(`${b.icon || '🏅'} ${b.title} — ${b.detail}`, 3200), i * 700);
  });
}

function eqCard(el, icoFn) {
  if (!el) return `<span class="eq-card unknown"><span class="i">❓</span><span class="n">???</span></span>`;
  const name = el.hidden ? '???' : (el.name || '???');
  const emoji = el.hidden ? '❓' : (el.emoji || '✨');
  return `<span class="eq-card ${rarityClass(el)}"><span class="i">${icoFn(emoji)}</span><span class="n">${esc(name)}</span></span>`;
}

function eqRow(a, b, r, icoFn) {
  return `<div class="eq-row">${eqCard(a, icoFn)}<span class="eq-op">+</span>${eqCard(b, icoFn)}<span class="eq-op">=</span>${eqCard(r, icoFn)}</div>`;
}


function ftNode(n, icoFn, level) {
  if (!n) return '';
  const hasKids = !!(n.a || n.b);
  const open = hasKids && !n.cycle && level < 3;
  const src = n.source === 'yours' ? 'Your recipe' : n.source === 'first' ? 'First ever' : (n.source === 'known' ? 'Known recipe' : '');
  return `<div class="ft-unit${n.base ? ' is-base' : ''}${n.cycle ? ' is-cycle' : ''}${hasKids ? ' has-kids' : ''}">
    <div class="ft-card-wrap">
      <button type="button" class="ft-card eq-card ${rarityClass(n)}${n.base ? ' is-base' : ''}" data-open="${n.id || ''}" title="${esc(n.name)}${src ? ' · ' + src : ''}">
        <span class="i">${icoFn(n.emoji)}</span>
        <span class="n">${esc(n.name)}</span>
        ${n.base ? '<span class="ft-tag">Base</span>' : ''}
        ${n.cycle ? '<span class="ft-tag">Loop</span>' : ''}
        ${src && !n.base ? `<span class="ft-src">${src}</span>` : ''}
      </button>
      ${hasKids ? `<button type="button" class="ft-tog" aria-expanded="${open ? 'true' : 'false'}" title="${open ? 'Collapse' : 'Expand branch'}"><span class="ft-chev" aria-hidden="true"></span></button>` : ''}
    </div>
    ${hasKids ? `<div class="ft-kids"${open ? '' : ' hidden'}>
      <div class="ft-pair">
        <div class="ft-col">${ftNode(n.a, icoFn, level + 1)}</div>
        <div class="ft-col">${ftNode(n.b, icoFn, level + 1)}</div>
      </div>
    </div>` : ''}
  </div>`;
}

function bindFtPan(stage) {
  if (!stage) return;
  let drag = false, px = 0, py = 0, sx = 0, sy = 0;
  stage.addEventListener('pointerdown', (e) => {
    if (e.target.closest('button, a, input')) return;
    drag = true;
    px = e.clientX; py = e.clientY;
    sx = stage.scrollLeft; sy = stage.scrollTop;
    try { stage.setPointerCapture(e.pointerId); } catch {}
    stage.classList.add('grabbing');
  });
  stage.addEventListener('pointermove', (e) => {
    if (!drag) return;
    stage.scrollLeft = sx - (e.clientX - px);
    stage.scrollTop = sy - (e.clientY - py);
  });
  const up = () => { drag = false; stage.classList.remove('grabbing'); };
  stage.addEventListener('pointerup', up);
  stage.addEventListener('pointercancel', up);
}

function setFtOpen(tog, kids, open) {
  if (!kids || !tog) return;
  if (open) kids.removeAttribute('hidden');
  else kids.setAttribute('hidden', '');
  tog.setAttribute('aria-expanded', String(open));
  tog.title = open ? 'Collapse' : 'Expand branch';
}

function layoutFtConnectors(root) {
  const stage = root.querySelector ? (root.querySelector('#ftStage') || root) : root;
  if (!stage || !stage.querySelectorAll) return;
  stage.querySelectorAll('.ft-kids').forEach((kids) => {
    let svg = kids.querySelector(':scope > svg.ft-lines');
    if (kids.hasAttribute('hidden')) {
      if (svg) svg.replaceChildren();
      return;
    }
    if (!svg) {
      svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
      svg.setAttribute('class', 'ft-lines');
      svg.setAttribute('aria-hidden', 'true');
      kids.prepend(svg);
    }
    const unit = kids.parentElement;
    const parentCard = unit?.querySelector(':scope > .ft-card-wrap .ft-card');
    const childCards = [...kids.querySelectorAll(':scope > .ft-pair > .ft-col > .ft-unit > .ft-card-wrap > .ft-card')];
    if (!parentCard || !childCards.length) { svg.replaceChildren(); return; }
    const kr = kids.getBoundingClientRect();
    const w = Math.max(1, kids.scrollWidth);
    const h = Math.max(1, kids.scrollHeight);
    svg.setAttribute('viewBox', `0 0 ${w} ${h}`);
    svg.setAttribute('width', String(w));
    svg.setAttribute('height', String(h));
    const pr = parentCard.getBoundingClientRect();
    const x0 = pr.left + pr.width / 2 - kr.left;
    const y0 = 0;
    while (svg.firstChild) svg.removeChild(svg.firstChild);
    const ns = 'http://www.w3.org/2000/svg';
    childCards.forEach((card) => {
      const cr = card.getBoundingClientRect();
      const x1 = cr.left + cr.width / 2 - kr.left;
      const y1 = Math.max(8, cr.top - kr.top);
      const mid = Math.max(14, y1 * 0.48);
      const d = `M ${x0.toFixed(1)} ${y0} C ${x0.toFixed(1)} ${mid.toFixed(1)}, ${x1.toFixed(1)} ${mid.toFixed(1)}, ${x1.toFixed(1)} ${y1.toFixed(1)}`;
      for (const cls of ['ft-glow', 'ft-core']) {
        const path = document.createElementNS(ns, 'path');
        path.setAttribute('class', cls);
        path.setAttribute('d', d);
        svg.appendChild(path);
      }
    });
  });
}

function bindFtConnectors(root) {
  const stage = root.querySelector('#ftStage');
  if (!stage) return () => {};
  const paint = () => layoutFtConnectors(root);
  const ro = new ResizeObserver(() => paint());
  ro.observe(stage);
  const inner = stage.querySelector('.ft-inner');
  if (inner) ro.observe(inner);
  stage.querySelectorAll('img').forEach((img) => {
    if (!img.complete) img.addEventListener('load', paint, { once: true });
  });
  requestAnimationFrame(() => requestAnimationFrame(paint));
  return () => ro.disconnect();
}

function bindFtToggles(root) {
  const paint = () => requestAnimationFrame(() => requestAnimationFrame(() => layoutFtConnectors(root)));
  root.querySelectorAll('.ft-tog').forEach((b) => {
    b.onclick = (ev) => {
      ev.preventDefault();
      ev.stopPropagation();
      const unit = b.closest('.ft-unit');
      const kids = unit?.querySelector(':scope > .ft-kids');
      if (!kids) return;
      setFtOpen(b, kids, kids.hasAttribute('hidden'));
      paint();
    };
  });
  const exp = root.querySelector('#ftExpand');
  const col = root.querySelector('#ftCollapse');
  if (exp) exp.onclick = () => {
    root.querySelectorAll('.ft-unit.has-kids > .ft-kids').forEach((k) => k.removeAttribute('hidden'));
    root.querySelectorAll('.ft-tog').forEach((b) => { b.setAttribute('aria-expanded', 'true'); b.title = 'Collapse'; });
    paint();
  };
  if (col) col.onclick = () => {
    root.querySelectorAll('.ft-unit.has-kids').forEach((unit) => {
      const depth = (() => {
        let d = 0, p = unit.parentElement;
        while (p) { if (p.classList?.contains('ft-unit')) d++; p = p.parentElement; }
        return d;
      })();
      const kids = unit.querySelector(':scope > .ft-kids');
      const tog = unit.querySelector(':scope > .ft-card-wrap .ft-tog');
      setFtOpen(tog, kids, depth < 1);
    });
    paint();
  };
}

export async function openRecipe(id, { api, toast, ico, artHtml, BASE }) {
  let d;
  try { d = await api('recipe/' + id); } catch (e) { toast(e.message); return; }
  const el = d.element;
  const from = d.yours || d.madeFrom;
  const fromHtml = from
    ? eqRow(from[0], from[1], el, ico)
    : '<p class="muted">A starting element — it was never crafted.</p>';
  const firstNote = (d.yours && d.madeFrom && (d.yours[0].id !== d.madeFrom[0].id || d.yours[1].id !== d.madeFrom[1].id))
    ? `<p class="muted">First ever: ${esc(d.madeFrom[0].name)} + ${esc(d.madeFrom[1].name)}</p>` : '';
  const makes = (d.makes || []).map((m) => {
    const res = m.owned ? m.result : { name: '???', emoji: '❓', hidden: true, rarity: 'Common' };
    const mid = m.owned && m.result?.id ? m.result.id : '';
    return `<button type="button" class="eq-make" data-id="${mid}">${eqRow(el, m.with, res, ico)}</button>`;
  }).join('') || '<p class="muted">Nothing known yet. Try combining it!</p>';
  const tree = d.tree;
  const hasTree = tree && tree.root && !tree.base && (tree.root.a || tree.root.b);
  const treeHtml = hasTree ? `
    <div class="ft-head">
      <h4>Family tree</h4>
      <div class="ft-stats"><span class="ft-pill">Tree size <b>${tree.size}</b> combo${tree.size === 1 ? '' : 's'}</span>
        <span class="ft-pill">Depth <b>${tree.depth}</b></span></div>
      <div class="ft-tools">
        <button type="button" class="mini-btn" id="ftExpand">Expand all</button>
        <button type="button" class="mini-btn" id="ftCollapse">Collapse deep</button>
      </div>
    </div>
    <div class="ft-stage" id="ftStage" title="Drag or scroll to look around">
      <div class="ft-inner">${ftNode(tree.root, ico, 0)}</div>
    </div>` : (tree?.base ? '<p class="muted">A base element — the start of every family tree.</p>' : '');
  const wrap = document.createElement('div');
  wrap.className = 'overlay';
  wrap.innerHTML = `<div class="modal book eq-book${hasTree ? ' ft-open' : ''}">
    <button class="x" aria-label="Close">${svg.close}</button>
    <div class="rb-hero ${rarityClass(el)}">${artHtml(el, BASE)}</div>
    <h3>${esc(el.name)}</h3>
    <div class="rar-pill ${rarityClass(el)}">${esc(el.rarity || 'Common')}</div>
    ${el.tagline ? `<p class="muted">${esc(el.tagline)}</p>` : ''}
    <h4>How it was made</h4>${fromHtml}${firstNote}
    ${treeHtml}
    <h4>What it combines into</h4>
    <div class="rb-makes eq-makes">${makes}</div>
  </div>`;
  document.body.appendChild(wrap);
  let stopFt = () => {};
  const close = () => { stopFt(); wrap.remove(); };
  wrap.querySelector('.x').onclick = close;
  wrap.addEventListener('click', (e) => { if (e.target === wrap) close(); });
  wrap.querySelectorAll('.eq-make[data-id], .rb-make[data-id], .ft-card[data-open]').forEach((b) => {
    b.onclick = () => {
      const nid = +(b.dataset.id || b.dataset.open || 0);
      if (nid && nid !== id) { close(); openRecipe(nid, { api, toast, ico, artHtml, BASE }); }
    };
  });
  if (hasTree) {
    bindFtToggles(wrap);
    bindFtPan(wrap.querySelector('#ftStage'));
    stopFt = bindFtConnectors(wrap);
  }
}

export async function pageAchievements({ api, state, view, toast }) {
  document.title = 'Achievements — ComboCraft';
  view.innerHTML = '<div class="wrap"><div class="thinking" style="justify-content:center;margin-top:60px">Loading <span class="dots"><i></i><i></i><i></i></span></div></div>';
  let d;
  try { d = await api('achievements'); } catch (e) { view.innerHTML = `<div class="wrap"><div class="lb-empty"><b>Couldn't load achievements</b>${esc(e.message)}</div></div>`; return; }
  state.badges = d.badges;
  state.progress = d.progress;
  const p = d.progress || {};
  const cards = d.badges.map((b) => `
    <div class="ach ${b.unlocked ? 'on' : ''}">
      <div class="ach-ico">${b.icon}</div>
      <div><b>${esc(b.title)}</b><span>${esc(b.detail)}</span></div>
    </div>`).join('');
  view.innerHTML = `<div class="wrap achs">
    <h1>Achievements</h1>
    <div class="world-bar lg"><div class="wb-track"><i style="width:${p.pct || 0}%"></i></div>
      <span>${p.unlocked || 0} / ${p.world || 0} of the known world unlocked</span></div>
    <div class="ach-grid">${cards}</div>
  </div>`;
}

export async function pageSpeedrun({ api, state, view, toast, sfx, shake, burst, onExtras, go }) {
  document.title = 'Speedrun — ComboCraft';
  view.innerHTML = '<div class="wrap"><div class="thinking" style="justify-content:center;margin-top:60px">Loading <span class="dots"><i></i><i></i><i></i></span></div></div>';
  const board = await api('speedrun/board');
  const targets = board.targets || [];
  const startHtml = `
    <div class="wrap speed">
      <h1>Speedrun</h1>
      <p class="lead">Start with the 12 base elements. Reach the target in as few combos as you can.</p>
      <div class="sr-targets">${targets.map((t) => `<button class="el ${rarityClass(t)}${nameClass(t.name)}" data-tid="${t.id}" style="--c:#7b3fe4;${nameVars(t.name)}" title="${esc(t.name)}">${ico(t.emoji)}<span class="n">${esc(t.name)}</span></button>`).join('') || '<p>Targets will appear as seed elements are discovered.</p>'}</div>
      <h2>Leaderboard</h2>
      <div class="select" style="margin:8px 0 14px"><select id="srSel">${targets.map((t) => `<option value="${t.id}" ${t.id === board.targetId ? 'selected' : ''}>${esc(t.name)}</option>`).join('')}</select></div>
      <div id="srBoard">${renderSrRows(board.rows)}</div>
    </div>`;
  view.innerHTML = startHtml;
  const loadBoard = async (id) => {
    const b = await api('speedrun/board?target=' + id);
    $('#srBoard').innerHTML = renderSrRows(b.rows);
  };
  $('#srSel')?.addEventListener('change', (e) => loadBoard(e.target.value));
  view.onclick = async (e) => {
    const t = e.target.closest('[data-tid]');
    if (!t) return;
    try {
      const run = await api('speedrun/start', { targetId: +t.dataset.tid });
      state.run = run;
      renderRun({ api, state, view, toast, sfx, shake, burst, onExtras, go });
    } catch (er) { toast(er.message); }
  };
}

function renderSrRows(rows) {
  if (!rows?.length) return '<div class="lb-empty"><b>No times yet</b>Be the first to finish this target.</div>';
  return rows.map((r) => `<div class="lb-row"><div class="rk">${r.rank}.</div><div class="who"><b>${esc(r.nickname)}</b><span>${r.combos} combos · ${fmtMs(r.ms)}</span></div></div>`).join('');
}

function fmtMs(ms) {
  const s = Math.floor(ms / 1000);
  const m = Math.floor(s / 60);
  return m > 0 ? `${m}:${String(s % 60).padStart(2, '0')}` : `${s}.${String(Math.floor((ms % 1000) / 100))}s`;
}

function renderRun({ api, state, view, toast, sfx, shake, burst, onExtras, go }) {
  const run = state.run;
  const t = run.target;
  const tick = () => {
    const el = document.querySelector('#srTimer');
    if (!el || !state.run || state.run.done) return;
    el.textContent = fmtMs(Date.now() - (state.run._t0 || Date.now()));
    state.run._raf = requestAnimationFrame(tick);
  };
  state.run._t0 = Date.now() - (run.ms || 0);
  view.innerHTML = `<div class="wrap play speed-run">
    <div class="daily-bar">
      <div class="db-main"><div class="db-kicker">Speedrun</div>
        <div class="db-target">${t ? `${ico(t.emoji)} <b>Reach ${esc(t.name)}</b>` : ''}</div></div>
      <div class="db-meta"><span id="srCombos">${run.combos} combos</span><span id="srTimer">${fmtMs(run.ms || 0)}</span>
        <button class="mini-btn" id="srQuit">Quit</button></div>
    </div>
    <div class="strip-wrap"><div class="strip all" id="srStrip"></div></div>
    <section class="combine"><h2>Combine</h2>
      <div class="slots" id="srSlots">
        <div class="slot" data-slot="0"></div>
        <div class="plus">+</div>
        <div class="slot" data-slot="1"></div>
      </div>
      <div class="result-zone" id="srResult"></div>
    </section>
  </div>`;
  const paint = () => {
    const strip = document.querySelector('#srStrip');
    strip.innerHTML = (state.run.elements || []).map((el) =>
      `<button class="el ${rarityClass(el)}${nameClass(el.name)}" data-id="${el.id}" style="--c:#7b3fe4;${nameVars(el.name)}" title="${esc(el.name)}">${ico(el.emoji)}<span class="n">${esc(el.name)}</span></button>`
    ).join('');
  };
  const slots = [null, null];
  const paintSlots = () => {
    document.querySelectorAll('#srSlots .slot').forEach((s, i) => {
      const el = slots[i];
      if (!el) { s.className = 'slot'; s.innerHTML = '<div class="dot"></div><div>Drop an element</div>'; }
      else { s.className = 'slot full'; s.innerHTML = `<div class="big">${ico(el.emoji)}</div><div class="nm">${esc(el.name)}</div>`; }
    });
  };
  paint(); paintSlots(); tick();
  document.querySelector('#srQuit').onclick = () => { cancelAnimationFrame(state.run?._raf); state.run = null; go('speedrun'); };
  document.querySelector('#srStrip').onclick = async (e) => {
    const b = e.target.closest('.el');
    if (!b || state.run.done) return;
    const el = (state.run.elements || []).find((x) => x.id === +b.dataset.id);
    if (!el) return;
    if (!slots[0]) slots[0] = el;
    else if (!slots[1]) slots[1] = el;
    else { slots[0] = el; slots[1] = null; }
    paintSlots();
    if (slots[0] && slots[1]) {
      try {
        const res = await api('speedrun/combine', { runId: state.run.id, a: slots[0].id, b: slots[1].id });
        if (res.pending) {
          toast('Asking the AI…');
          // resolve through the same relay the main game uses is handled server-side if cached; otherwise drop out
        }
        state.run = res.run || state.run;
        document.querySelector('#srCombos').textContent = (state.run.combos || 0) + ' combos';
        const zone = document.querySelector('#srResult');
        if (res.result) {
          zone.innerHTML = `<div class="result ${rarityClass(res.result)}"><div class="art">${artHtml(res.result, document.querySelector('base').href)}</div><div class="rn">${esc(res.result.name)}</div><div class="rar-pill ${rarityClass(res.result)}">${esc(res.result.rarity || '')}</div></div>`;
          onExtras?.(res);
          burst?.(res.result.rarity);
        }
        paint();
        if (res.run?.justFinished) {
          cancelAnimationFrame(state.run._raf);
          sfx('fanfare');
          toast(`Finished in ${res.run.combos} combos · ${fmtMs(res.run.ms)}!`);
          setTimeout(() => go('speedrun'), 1800);
        }
        slots[0] = slots[1] = null;
        paintSlots();
      } catch (er) { toast(er.message); slots[1] = null; paintSlots(); }
    }
  };
}

export async function shareDaily(state, toast) {
  const text = (state.daily?.share || 'ComboCraft Daily') + '\n' + (state.referral?.challengeUrl || location.href);
  try {
    if (navigator.share) { await navigator.share({ text, url: state.referral?.challengeUrl || location.href }); toast('Shared!'); return; }
  } catch {}
  try { await navigator.clipboard.writeText(text); toast('Result copied — paste it anywhere!'); }
  catch { prompt('Copy this:', text); }
}

export function dailyWin(state, toast) {
  const d = state.daily;
  if (!d) return;
  const wrap = document.createElement('div');
  wrap.className = 'overlay';
  wrap.innerHTML = `<div class="modal daily-win">
    <button class="x" aria-label="Close">${svg.close}</button>
    <div class="dw-kicker">${d.cleared || d.clearedAll ? 'Daily chain complete' : 'Daily Challenge cleared'}</div>
    <h3>${d.target ? `${ico(d.target.emoji)} ${esc(d.target.name)}` : 'Nice!'}</h3>
    <p>Level ${d.level || 1} · ★ ${d.score || 0} · 🔥 ${d.streak} day streak</p>
    <pre class="dw-share">${esc(d.share || '')}</pre>
    <div class="cel-actions" style="margin-top:14px">
      <button class="act share" data-a="copy"><span class="bx">${svg.link}</span>Copy result</button>
      <button class="act share" data-a="friend"><span class="bx">${svg.arrowShare}</span>Challenge a friend</button>
    </div>
  </div>`;
  document.body.appendChild(wrap);
  const close = () => wrap.remove();
  wrap.querySelector('.x').onclick = close;
  wrap.addEventListener('click', (e) => {
    if (e.target === wrap) close();
    const a = e.target.closest('[data-a]');
    if (!a) return;
    if (a.dataset.a === 'copy') shareDaily(state, toast);
    if (a.dataset.a === 'friend') copyInvite(state, toast, true);
  });
}

export async function copyInvite(state, toast, challenge = false) {
  const url = challenge ? (state.referral?.challengeUrl || state.referral?.url) : state.referral?.url;
  const text = challenge
    ? `Can you beat me at today's ComboCraft Daily?\n${url}`
    : `Come invent something on ComboCraft:\n${url}`;
  try { await navigator.clipboard.writeText(text); toast(challenge ? 'Challenge link copied!' : 'Invite link copied!'); }
  catch { prompt('Copy this:', text); }
}

function $(s, r = document) { return r.querySelector(s); }
