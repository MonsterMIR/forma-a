/*
 * Панель директора — раунд 230 (09.12.2026).
 * Карта перрона: геометрия и отрисовка 2D/3D взяты из прототипа
 * "HUMO-Stoyanki" сотрудников УИТ; коды стоянок и занятость — только из
 * Формы А (/director/state → ParkingStandService::getStatusBoard()).
 * Только просмотр — никаких действий со стоянками отсюда нет.
 */
(() => {
'use strict';

// ─── состояние ────────────────────────────────────────────
let STATE = JSON.parse(document.getElementById('initial-state').textContent || '{}');
let ST = {};              // code -> stand item
let SELECTED = null, QUERY = '', FILTER_ST = '';
let LAST_OK = Date.now();
const REFRESH_MS = 30000;
// раунд 231: та же страница-движок обслуживает и /tablo (ЦОК) — там только стоянки
const STATE_URL = document.body.dataset.stateUrl || '/director/state';
const TABLO_ONLY = document.body.dataset.tablo === '1';

const $ = id => document.getElementById(id);
const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const pad = n => String(n).padStart(2, '0');
const nf = new Intl.NumberFormat('ru-RU');
const fmtInt = n => nf.format(Math.round(+n || 0));
const fmtMoney = (n, cur) => cur === 'USD' ? '$' + nf.format(Math.round(+n || 0)) : nf.format(Math.round(+n || 0)) + ' сум';
const compact = n => { n = +n || 0; const a = Math.abs(n);
  if (a >= 1e9) return (n / 1e9).toFixed(a >= 1e10 ? 0 : 1).replace('.', ',') + ' млрд';
  if (a >= 1e6) return (n / 1e6).toFixed(a >= 1e7 ? 0 : 1).replace('.', ',') + ' млн';
  if (a >= 1e3) return (n / 1e3).toFixed(a >= 1e4 ? 0 : 1).replace('.', ',') + ' тыс';
  return String(Math.round(n)); };
const parseDT = s => s ? new Date(String(s).replace(' ', 'T')) : null;
const fmtDM = d => d ? `${pad(d.getDate())}.${pad(d.getMonth() + 1)}` : '';
const fmtHM = d => d ? `${pad(d.getHours())}:${pad(d.getMinutes())}` : '';
const dmy = s => { if (!s) return ''; const [y, m, d] = s.split('-'); return `${d}.${m}`; };
const MON = ['января','февраля','марта','апреля','мая','июня','июля','августа','сентября','октября','ноября','декабря'];
const DOW = ['Вс','Пн','Вт','Ср','Чт','Пт','Сб'];
function dur(from) {
  const m = Math.max(0, Math.round((Date.now() - from.getTime()) / 60000));
  if (m < 60) return m + ' мин';
  const h = Math.floor(m / 60), d = Math.floor(h / 24);
  if (d >= 1) return `${d} сут ${h % 24} ч`;
  return `${h} ч ${pad(m % 60)} мин`;
}
const dayWord = s => { const t = STATE.today; if (s === t) return 'сегодня';
  const d = new Date(t + 'T00:00:00'); d.setDate(d.getDate() + 1);
  const tm = `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  d.setDate(d.getDate() - 2); const ys = `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  return s === tm ? 'завтра' : s === ys ? 'вчера' : dmy(s); };
const ICON = {
  plane: '<path d="M17.8 19.2 16 11l3.5-3.5C21 6 21.5 4 21 3c-1-.5-3 0-4.5 1.5L13 8 4.8 6.2c-.5-.1-.9.1-1.1.5l-.3.5c-.2.5-.1 1 .3 1.3L9 12l-2 3H4l-1 1 3 2 2 3 1-1v-3l3-2 3.5 5.3c.3.4.8.5 1.3.3l.5-.2c.4-.3.6-.7.5-1.2z"/>',
  cal: '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
  usd: '<path d="M12 2v20M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>',
  coins: '<circle cx="8" cy="8" r="6"/><path d="M18.09 10.37A6 6 0 1 1 10.34 18M7 6h1v4M16.71 13.88l.7.71-2.82 2.82"/>',
  doc: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M9 15l2 2 4-4"/>',
  pin: '<path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0z"/><circle cx="12" cy="10" r="3"/>',
};
const ic = (k, cls = 'icon') => `<svg class="${cls}" viewBox="0 0 24 24">${ICON[k]}</svg>`;

// ─── геометрия перрона (прототип УИТ) ─────────────────────
// Порядок мест в ряду B на схеме совпадает с порядком справочника Формы А
// (15 одиночных, пара, одиночная, три пары) — подписи берутся из справочника.
const S = 1.5, LANE_UP = 138, LANE_DN = 272, ROW_Y = 202, HB = 46, HWID = 34;
const SINGLES = [['B-4',263],['B-5',309],['B-6',351],['B-7',441],['B-8',483],['B-9',525],['B-10',568],['B-11',610],['B-12',652],['B-14',695],['B-15',737],['B-16',779],['B-17',821],['B-18',863],['B-19',905],['B-21',1040]];
const PAIRS = [['B-20',945],['B-22',1083],['B-23',1128],['B-24',1170]];
const CIP = [['C-2',183,132],['C-3',250,132]];
const LAYOUT = [
  ...SINGLES.map(([id, x]) => ({ id, x: x * S, y: ROW_Y, h: HB, w: HWID, row: 'B' })),
  ...PAIRS.flatMap(([g, cx]) => [
    { id: g + 'L', x: cx * S - 13, y: ROW_Y, h: HB, w: 24, pair: g, side: 'L', pcx: cx * S, row: 'B' },
    { id: g + 'R', x: cx * S + 13, y: ROW_Y, h: HB, w: 24, pair: g, side: 'R', pcx: cx * S, row: 'B' }]),
  ...CIP.map(([id, x, y]) => ({ id, x, y, h: 40, w: 40, cip: true, row: 'C' })),
].sort((a, b) => a.x - b.x);
const ON_MAP = new Set(LAYOUT.map(l => l.id).concat(PAIRS.map(p => p[0])));

const isWideDirect = g => { const w = ST[g]; return !!(w && w.status === 'occupied' && !w.via); };
function dispStatus(l) {
  if (l.pair) {
    if (isWideDirect(l.pair)) return 'occupied';
    const me = ST[l.id] || { status: 'free' }, w = ST[l.pair];
    if (me.status === 'occupied') return 'occupied';
    if (me.status === 'planned' || (w && w.status === 'planned')) return 'planned';
    return 'free';
  }
  return (ST[l.id] || { status: 'free' }).status;
}
// какой элемент справочника показывать в панели для места на схеме
function itemFor(id) {
  const l = LAYOUT.find(x => x.id === id);
  if (l && l.pair && isWideDirect(l.pair)) return ST[l.pair];
  return ST[id] || (PAIRS.some(p => p[0] === id) ? ST[id] : null);
}
const acOf = id => { const it = itemFor(id); return it && it.status === 'occupied' ? it.aircraft : null; };
const labelOf = l => l.pair ? l.pair + l.side : l.id;
const matches = (l, q) => {
  if (!q) return false;
  const it = itemFor(l.id) || {}, a = it.aircraft || {};
  const hay = [labelOf(l), a.reg, a.type, a.airline, a.arr && a.arr.number, a.dep && a.dep.number,
    ...(it.planned || []).map(p => [p.reg, p.flight, p.airline].join(' '))].join(' ').toUpperCase();
  return hay.includes(q);
};

// ─── схема 2D (базовый слой — без изменений из прототипа) ──
const oct = (cx, cy, rx, ry) => { const a = .414; return `M${cx - rx*a} ${cy - ry} H${cx + rx*a} L${cx + rx} ${cy - ry*a} V${cy + ry*a} L${cx + rx*a} ${cy + ry} H${cx - rx*a} L${cx - rx} ${cy + ry*a} V${cy - ry*a} Z`; };
function baseSvg() {
  const P = pts => pts.map(([x, y], i) => (i ? 'L' : 'M') + (x*S) + ' ' + (y*S)).join(' ') + ' Z';
  const apron = P([[113,208],[1245,208],[1245,62],[1105,62],[1105,16],[860,16],[860,62],[512,62],[512,16],[345,16],[345,62],[193,62],[193,55],[62,55],[62,168],[0,168],[0,197],[113,197]]);
  const exitTw = cx => `<path d="M${cx - 30} 312 Q${cx - 20} 330 ${cx - 26} 340 L${cx - 40} 418 H${cx + 40} L${cx + 26} 340 Q${cx + 20} 330 ${cx + 30} 312 Z" fill="#8e9399" stroke="#2f3337" stroke-width="3"/>
    <path d="M${cx} ${LANE_DN} V418" stroke="#f5c400" stroke-width="2"/>
    <rect x="${cx - 12}" y="372" width="24" height="5" fill="#e8662a"/><rect x="${cx - 12}" y="398" width="24" height="5" fill="#e8662a"/>`;
  const lead = LAYOUT.map(l => (l.side === 'R' || l.cip) ? '' : `<path d="M${l.pcx || l.x} ${l.y + l.h/2 + 16} V${LANE_DN}"/><path d="M${l.pcx || l.x} ${l.y - l.h/2 - 12} V${LANE_UP}"/>`).join('');
  const bounds = LAYOUT.map(l => (l.side === 'R' || l.cip) ? '' : `<path d="${oct(l.pcx || l.x, l.y, 31, 31)}" fill="none" stroke="#c0392b" stroke-width="1.4" opacity=".75"/>`).join('');
  const extra = [1405, 1476, 1537].map(x => `<path d="${oct(x, 54, 22, 22)}" fill="none" stroke="#c0392b" stroke-width="1.2" opacity=".7"/>`).join('')
    + [134, 192, 245].map(x => `<rect x="${x - 24}" y="180" width="48" height="56" fill="none" stroke="#6b7280" stroke-width="1.2" stroke-dasharray="4 3"/>`).join('')
    + [1405, 1476, 1537].map(x => `<path d="M${x} 78 V98" stroke="#f5c400" stroke-width="2"/>`).join('');
  const marks = [[355,180],[712,85],[790,115],[800,155],[845,185],[640,172],[1005,180],[1105,182],[790,62]].map(([x, y]) => `<rect x="${x*S - 4}" y="${y*S - 4}" width="8" height="8" fill="#e5e04a" stroke="#6b6b2a" stroke-width=".8"/>`).join('');
  return `
  <rect width="1920" height="418" fill="#ffffff"/>
  <rect x="1868" y="104" width="52" height="16" fill="#8e9399" stroke="#2f3337" stroke-width="2"/>
  <rect x="1868" y="216" width="52" height="16" fill="#8e9399" stroke="#2f3337" stroke-width="2"/>
  ${exitTw(585)}${exitTw(1508)}
  <path d="${apron}" fill="#8e9399" stroke="#2f3337" stroke-width="3.5" stroke-linejoin="miter"/>
  <rect x="618" y="24" width="74" height="34" fill="#f7f7f7" stroke="#c9ccd0"/>
  <path d="M732 0 V24" stroke="#8e9399" stroke-width="10"/>
  <rect x="96" y="100" width="34" height="68" fill="#e7a9de" stroke="#b25aa8" stroke-width="1.5"/>
  <rect x="150" y="96" width="132" height="72" fill="#e7a9de" stroke="#b25aa8" stroke-width="1.5"/>
  <rect x="1730" y="24" width="138" height="63" fill="#dff3e4" stroke="#9cc9a8"/>
  ${[1747, 1781, 1815, 1849].map(x => `<path d="${oct(x, 58, 16, 22)}" fill="#f8c3a8" stroke="#d26a3e" stroke-width="1.2"/>`).join('')}
  <text x="1799" y="104" text-anchor="middle" font-size="11" font-weight="700" fill="#6b7280" font-family="Segoe UI,Arial">Ангары</text>
  <rect x="0" y="322" width="260" height="88" fill="#8e9399" stroke="#2f3337" stroke-width="2"/>
  ${[[27,13],[74,11],[118,14],[180,22],[240,12]].map(([x, r]) => `<circle cx="${x}" cy="366" r="${r}" fill="none" stroke="#5b6a85" stroke-width="1.2"/><rect x="${x - 7}" y="362" width="14" height="7" fill="#fff"/>`).join('')}
  <g stroke="#f5c400" stroke-width="2" fill="none" opacity=".95">
    <path d="M0 ${LANE_DN} H1840"/><path d="M290 ${LANE_UP} H1840"/>
    <path d="M1290 ${LANE_UP} V112 Q1290 98 1306 98 H1640 Q1656 98 1656 112 V${LANE_UP}"/>
    <path d="M530 ${LANE_UP} V96 Q530 86 542 86 H750 Q762 86 762 96 V${LANE_UP}"/>
    ${lead}
  </g>
  ${bounds}${marks}${extra}`;
}

const TOP_PLANE = `<path d="M0 -25 C1.8 -25 2.4 -22 2.4 -19 L2.4 -3 L12 3 L12 6 L2.4 3.5 L2.4 15 C2.4 20 1.6 24 0 25.5 C-1.6 24 -2.4 20 -2.4 15 L-2.4 3.5 L-12 6 L-12 3 L-2.4 -3 L-2.4 -19 C-2.4 -22 -1.8 -25 0 -25 Z M-2.2 -19 L-7 -15.5 L-7 -13.5 L-2.2 -15 Z M2.2 -19 L7 -15.5 L7 -13.5 L2.2 -15 Z" fill="#fff" stroke="#111827" stroke-width="1" stroke-linejoin="round"/>
  <rect x="-7.6" y="1.6" width="2.4" height="5" rx="1" fill="#475569"/><rect x="5.2" y="1.6" width="2.4" height="5" rx="1" fill="#475569"/>`;
const TOP_HELI = `<line x1="0" y1="-4" x2="0" y2="-24" stroke="#111827" stroke-width="2.6"/>
  <rect x="-4" y="-25" width="8" height="2" fill="#111827"/>
  <ellipse cx="0" cy="3" rx="5.5" ry="8" fill="#fff" stroke="#111827" stroke-width="1"/>
  <circle cx="0" cy="2" r="11.5" fill="none" stroke="#111827" stroke-width=".8" stroke-dasharray="2 1.5"/>
  <line x1="-11" y1="-6" x2="11" y2="10" stroke="#111827" stroke-width="1.8"/><line x1="-11" y1="10" x2="11" y2="-6" stroke="#111827" stroke-width="1.8"/>`;
const craftOf = a => (a && a.kind === 'heli') ? TOP_HELI : TOP_PLANE;
const EDGE = { occupied: '#b91c1c', planned: '#d97706', free: '#15803d' };
const PADC = { occupied: 'rgba(239,68,68,.30)', planned: 'rgba(245,158,11,.32)', free: 'rgba(34,197,94,.30)' };
const WORD = (st, small) => st === 'occupied' ? (small ? 'ЗАН' : 'ЗАНЯТ') : st === 'planned' ? (small ? 'ПЛ' : 'ПЛАН') : (small ? 'СВ' : 'СВОБ');
function tipOf(l) {
  const st = dispStatus(l), it = itemFor(l.id) || {}, a = it.aircraft;
  if (st === 'occupied' && a) return `${labelOf(l)} — ЗАНЯТА: ${a.reg || 'борт не указан'}${a.type ? ' (' + a.type + ')' : ''}${a.airline ? ', ' + a.airline : ''}`;
  if (st === 'planned') { const p = (it.planned || [])[0] || ((ST[l.pair] || {}).planned || [])[0]; return `${labelOf(l)} — запланирована${p ? ': ' + (p.reg || p.flight) + ' в ' + (p.time || '') : ''}`; }
  return `${labelOf(l)} — свободна`;
}

function drawStands() {
  const layer = $('stands-layer'); if (!layer) return;
  const q = QUERY.trim().toUpperCase();
  const sign = (cx, y, t) => { const sw = Math.max(30, t.length * 8 + 8); return `<rect x="${cx - sw/2}" y="${y}" width="${sw}" height="15" rx="2.5" fill="#111"/><text x="${cx}" y="${y + 11.5}" text-anchor="middle" font-size="12" font-weight="800" fill="#ffd200" font-family="Consolas,monospace">${esc(t)}</text>`; };
  layer.innerHTML = LAYOUT.map(l => {
    const st = dispStatus(l), a = acOf(l.id);
    const w = l.w, x0 = l.x - w/2, y0 = l.y - l.h/2, cx = l.x, yb = y0 + l.h, edge = EDGE[st];
    const small = !!l.pair || l.cip;
    const wide = l.pair && isWideDirect(l.pair);
    let craft = '';   // для широкой пары самолёт рисуется отдельным слоем ниже
    if (st === 'occupied' && a && !wide) {
      const sc = Math.min((l.h + 4) / 52, (w + (small ? 0 : 14)) / 25);
      craft = `<g transform="translate(${cx} ${l.y - 2}) scale(${sc.toFixed(3)})">${craftOf(a)}</g>`;
    }
    const shape = l.pair ? `<rect x="${x0}" y="${y0 - 6}" width="${w}" height="${l.h + 8}" rx="4" fill="${PADC[st]}" stroke="${edge}" stroke-width="2"/>`
      : `<path d="${oct(cx, l.y, l.cip ? 24 : 29, l.cip ? 24 : 29)}" fill="${PADC[st]}" stroke="${edge}" stroke-width="2.2"/>`;
    const tline = st !== 'occupied' ? `<path d="M${cx} ${y0 + 2} V${yb - 2} M${cx - 7} ${yb - 6} H${cx + 7}" stroke="#facc15" stroke-width="2"/>` : '';
    const side = l.side ? `<text x="${cx}" y="${y0 + 4}" text-anchor="middle" font-size="9" font-weight="900" fill="${edge}">${l.side}</text>` : '';
    const wb = small ? 22 : 32;
    const body = shape + tline + side + craft + `<rect x="${cx - wb/2}" y="${yb - 3}" width="${wb}" height="10" rx="3" fill="${edge}"/><text x="${cx}" y="${yb + 4.5}" text-anchor="middle" font-size="7" font-weight="800" fill="#fff">${WORD(st, small)}</text>`;
    const pairDeco = l.side === 'L' ? sign(l.pcx, yb + 10, l.pair) : '';
    const sg = l.pair ? '' : l.cip ? sign(cx, y0 - 30, l.id) : sign(cx, yb + 10, l.id);
    const cls = `hg2 ${st}${FILTER_ST && st !== FILTER_ST ? ' dim' : ''}${matches(l, q) ? ' found' : ''}${SELECTED === l.id ? ' selected' : ''}`;
    return pairDeco + `<g class="${cls}" data-id="${l.id}" tabindex="0" role="button" aria-label="${esc(tipOf(l))}">
      <title>${esc(tipOf(l))}</title>
      <rect class="sel" x="${x0 - (small ? 3 : 10)}" y="${y0 - 14}" width="${w + (small ? 6 : 20)}" height="${l.h + (l.pair ? 26 : 40)}" rx="5"/>
      <circle class="lmp" cx="${cx}" cy="${y0 - 9}" r="${small ? 4 : 5}" stroke="#111" stroke-width="1"/>
      <g class="hb">${body}</g>${sg}</g>`;
  }).join('')
  // самолёт на широкой паре рисуется поверх обеих половин
  + LAYOUT.filter(l => l.side === 'L' && isWideDirect(l.pair)).map(l => {
      const a = acOf(l.id); return `<g pointer-events="none" transform="translate(${l.pcx} ${l.y - 2}) scale(${((l.h + 12) / 52).toFixed(3)})">${craftOf(a)}</g>`; }).join('');
  layer.querySelectorAll('.hg2').forEach(g => {
    g.addEventListener('click', () => select(g.dataset.id));
    g.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); select(g.dataset.id); } });
  });
}

// ─── схема 3D (прототип УИТ) ───────────────────────────────
let VIEW3D = (() => { try { return localStorage.getItem('dir_view') !== '2d'; } catch (e) { return true; } })();
function setView(v3) {
  VIEW3D = v3; try { localStorage.setItem('dir_view', v3 ? '3d' : '2d'); } catch (e) {}
  $('scene3d').classList.toggle('hidden', !v3); $('wrap2d').classList.toggle('hidden', v3);
  document.querySelectorAll('.vtog button').forEach(b => b.classList.toggle('on', (b.dataset.v === '3d') === v3));
  if (v3) { fit3D(); render3D(); }
}
function fit3D() {
  const box = $('scene3d'); const w = box.clientWidth || 1200;
  const k = Math.min(1.6, (w - 10) / 1880), tilt = document.body.classList.contains('board') ? 42 : 48;
  box.style.setProperty('--dx', '0px');   // вся схема целиком, включая СИП C-2/C-3 слева
  box.style.setProperty('--k', k.toFixed(4));
  box.style.setProperty('--tilt', tilt + 'deg');
  box.style.setProperty('--sh', Math.round(300 * k * Math.cos(tilt * Math.PI / 180) + 90 * k + 45) + 'px');
  box.style.setProperty('--top', Math.round(-60 * k * Math.cos(tilt * Math.PI / 180) + 70 * k + 18) + 'px');
}
function render3D() {
  if (!VIEW3D) return;
  const pl = $('plane3d');
  if (!pl.dataset.bg) { pl.innerHTML = `<svg class="ground" viewBox="0 0 1920 419" width="1920" height="419">${baseSvg()}</svg><div id="h3layer"></div>`; pl.dataset.bg = 1; }
  const q = QUERY.trim().toUpperCase();
  const html = LAYOUT.map(l => {
    const st = dispStatus(l), a = acOf(l.id), w = l.w, h = l.h, small = !!l.pair || l.cip;
    const wide = l.pair && isWideDirect(l.pair);
    const big = Math.min((h + 4) / 52, (w + (small ? 0 : 14)) / 25);
    const pw = l.pair ? w : (l.cip ? 48 : 58), ph = l.pair ? h + 8 : (l.cip ? 48 : 58);
    const craftS = st === 'occupied' && a && !wide ? `<svg class="f craftS" width="${pw}" height="${ph}" viewBox="${(-pw/2/big).toFixed(2)} ${(-ph/2/big).toFixed(2)} ${(pw/big).toFixed(2)} ${(ph/big).toFixed(2)}">${craftOf(a)}</svg>` : '';
    const stOf = id => dispStatus(LAYOUT.find(x => x.id === id));
    const bb = l.side === 'R' ? '' : l.side === 'L'
      ? `<div class="f bb" style="margin-left:${-45 + 13}px"><div class="lamps"><s class="${st}"></s><s class="${stOf(l.pair + 'R')}"></s></div><b>${esc(l.pair)}</b></div>`
      : `<div class="f bb"><s class="${st}"></s><b>${esc(l.id)}</b></div>`;
    const cls = `h3 pad3 ${st}${l.pair ? ' pair' : ''}${FILTER_ST && st !== FILTER_ST ? ' dim' : ''}${matches(l, q) ? ' found' : ''}${SELECTED === l.id ? ' selected' : ''}`;
    return `<div class="${cls}" data-id="${l.id}" title="${esc(tipOf(l))}" style="left:${l.x - pw/2}px;top:${l.y - ph/2}px;width:${pw}px;height:${ph}px;--H:4px">
      <div class="f padf">${st !== 'occupied' ? '<em></em>' : ''}<i>${WORD(st, small)}</i></div>${craftS}${bb}</div>`;
  }).join('') + LAYOUT.filter(l => l.side === 'L' && isWideDirect(l.pair)).map(l => {
    const a = acOf(l.id), pw = 52, ph = 56, sc = (l.h + 12) / 52;
    return `<svg class="craftW" style="left:${l.pcx - pw/2}px;top:${l.y - ph/2}px" width="${pw}" height="${ph}" viewBox="${(-pw/2/sc).toFixed(2)} ${(-ph/2/sc).toFixed(2)} ${(pw/sc).toFixed(2)} ${(ph/sc).toFixed(2)}">${craftOf(a)}</svg>`;
  }).join('');
  const layer = $('h3layer'); layer.innerHTML = html;
  layer.querySelectorAll('.h3').forEach(el => el.addEventListener('click', () => select(el.dataset.id)));
}

// ─── счётчики стоянок / фильтр ─────────────────────────────
function positions() {
  // физические места на схеме + стоянки справочника, которых нет на схеме
  const extra = Object.values(ST).filter(s => !ON_MAP.has(s.code));
  return { map: LAYOUT.map(l => ({ id: l.id, st: dispStatus(l) })), extra };
}
function renderStandStats() {
  const p = positions(), all = p.map.map(x => x.st).concat(p.extra.map(s => s.status));
  const c = k => all.filter(s => s === k).length;
  const planes = new Set(Object.values(ST).filter(s => s.status === 'occupied' && s.aircraft && !s.via).map(s => s.aircraft.reg || s.code));
  $('stand-stats').innerHTML = `
    <button class="stat free${FILTER_ST === 'free' ? ' on' : ''}" data-f="free" title="Показать только свободные"><i></i><b>${c('free')}</b><span>Свободно</span></button>
    <button class="stat busy${FILTER_ST === 'occupied' ? ' on' : ''}" data-f="occupied" title="Показать только занятые"><i></i><b>${c('occupied')}</b><span>Занято</span></button>
    <button class="stat plan${FILTER_ST === 'planned' ? ' on' : ''}" data-f="planned" title="Показать только запланированные"><i></i><b>${c('planned')}</b><span>Запланировано</span></button>
    <span class="sep"></span>
    <div class="stat kind"><span class="ki">${ic('plane')}</span><b>${planes.size}</b><span>ВС на перроне</span></div>`;
  $('stand-stats').querySelectorAll('[data-f]').forEach(b => b.addEventListener('click', () => setFilter(b.dataset.f)));
  $('extra-stands').innerHTML = p.extra.map(s => `<button type="button" class="xs ${s.status}" data-id="${esc(s.code)}" title="Стоянка ${esc(s.code)} нет на схеме"><i></i>${esc(s.code)}</button>`).join('');
  $('extra-stands').querySelectorAll('.xs').forEach(b => b.addEventListener('click', () => select(b.dataset.id)));
}
function setFilter(f) {
  FILTER_ST = FILTER_ST === f ? '' : f;
  const fn = $('filter-note'); fn.classList.toggle('hidden', !FILTER_ST);
  fn.textContent = FILTER_ST ? `Показаны только ${({ free: 'свободные', occupied: 'занятые', planned: 'запланированные' })[FILTER_ST]} — показать все ✕` : '';
  renderMap();
}

// ─── правая панель ─────────────────────────────────────────
function select(id) { SELECTED = SELECTED === id ? null : id; renderMap(); renderSide(); renderParked();
  if (SELECTED && $('side') && !document.body.classList.contains('board')) { const sd = $('side'), r = sd.getBoundingClientRect(); if (r.top > window.innerHeight - 140 || r.bottom < 0) sd.scrollIntoView({ behavior: 'smooth', block: 'start' }); } }
function fact(k, v, wide) { return `<div class="fact${wide ? ' wide' : ''}"><div class="k">${k}</div><div class="v">${v}</div></div>`; }
function flightLine(f, dir) {
  if (!f) return '<span style="color:var(--muted)">не назначен</span>';
  const route = dir === 'arr' ? (f.from ? 'из ' + esc(f.from) : '') : (f.to ? 'в ' + esc(f.to) : '');
  return `<span class="mono">${esc(f.number)}</span> ${route}<br><small style="color:var(--text-2);font-weight:600">${dayWord(f.date)}${f.time ? ', ' + f.time : ''}</small>`;
}
function plannedRows(list) {
  return list.map(p => `<div class="plan-row"><span class="t">${p.time || '--:--'}</span><span><b>${esc(p.reg || 'борт не указан')}</b> · ${esc(p.flight)}${p.from ? ' из ' + esc(p.from) : ''}<br><small style="color:var(--text-2)">${esc(p.type || '')}${p.airline ? ' · ' + esc(p.airline) : ''}</small></span><small>${dayWord(p.date)}</small></div>`).join('');
}
function renderSide() {
  const sd = $('side'); if (!sd) return;
  if (!SELECTED) {
    const plannedAll = Object.values(ST).flatMap(s => (s.planned || []).map(p => Object.assign({ stand: s.code }, p)));
    sd.innerHTML = `<div class="panel-empty"><h3>Выберите стоянку на схеме</h3><p>Покажу борт, рейсы прилёта и вылета, с какого момента стоит.</p>
      <div class="steps">
        <div class="step"><span class="n" style="color:#4ade80">●</span><div><b>Зелёная — свободна</b><small>колодок нет, никто не назначен</small></div></div>
        <div class="step"><span class="n" style="color:#f87171">●</span><div><b>Красная — занята</b><small>с момента установки колодок на прилёте</small></div></div>
        <div class="step"><span class="n" style="color:#fbbf24">●</span><div><b>Жёлтая — запланирована</b><small>ЦОК назначил МС№, борт ещё не встал</small></div></div>
      </div>
      ${plannedAll.length ? `<div class="sh"><div class="k">Ожидаются на стоянки</div>${plannedAll.map(p => `<div class="plan-row" style="cursor:pointer" data-go="${esc(p.stand)}"><span class="sid" style="font-size:13px">${esc(p.stand)}</span><span><b>${esc(p.reg || p.flight)}</b>${p.from ? ' из ' + esc(p.from) : ''}<br><small style="color:var(--text-2)">${esc(p.airline || '')}</small></span><span class="t">${dayWord(p.date) === 'сегодня' ? '' : dayWord(p.date) + ' '}${p.time || ''}</span></div>`).join('')}</div>` : ''}
      <div class="note-box">${ic('doc')}<span>Только просмотр. Данные из Формы А, обновляются каждые 30 секунд.</span></div></div>`;
    sd.querySelectorAll('[data-go]').forEach(r => r.addEventListener('click', () => select(mapIdFor(r.dataset.go))));
    return;
  }
  const l = LAYOUT.find(x => x.id === SELECTED);
  const it = itemFor(SELECTED) || ST[SELECTED] || { code: SELECTED, status: 'free', planned: [] };
  const st = l ? dispStatus(l) : it.status;
  const code = it.code || SELECTED, a = it.status === 'occupied' ? it.aircraft : null;
  const wordRu = { occupied: 'ЗАНЯТА', planned: 'ЗАПЛАНИРОВАНА', free: 'СВОБОДНА' }[st];
  let body = '';
  if (st === 'occupied' && a) {
    const since = parseDT(it.since);
    body += `<div class="ac-hero"><div class="ic">${ic('plane')}</div><div><div class="reg">${esc(a.reg || 'борт не указан')}</div><small>${esc(a.type || 'тип не указан')}${a.airline ? ' · ' + esc(a.airline) : ''}</small></div></div>`;
    if (since) body += `<div class="vtime"><div><small>КОЛОДКИ</small><b>${fmtHM(since)}</b><span>${fmtDM(since)}</span></div><div class="vline"><i></i><em>${dur(since)}</em></div><div><small>ВЫЛЕТ (ПЛАН)</small><b>${a.dep && a.dep.time ? esc(a.dep.time) : '—'}</b><span>${a.dep ? dayWord(a.dep.date) : 'не назначен'}</span></div></div>`;
    body += `<div class="facts">${fact('Прилёт', flightLine(a.arr, 'arr'))}${fact('Вылет', flightLine(a.dep, 'dep'))}
      ${fact('Авиакомпания', esc(a.airline || '—'), true)}
      ${fact('Тип рейсов', a.route_type === 'international' ? '<span class="pill intl">Международный</span>' : '<span class="pill dom">Внутренний</span>')}${fact('Стоянка', `<span class="sid" style="font-size:14px">${esc(code)}</span>`)}</div>`;
    if (l && l.pair && isWideDirect(l.pair)) body += `<div class="via-note">Широкая стоянка ${esc(l.pair)}: борт занимает обе половины — ${esc(l.pair)}L и ${esc(l.pair)}R.</div>`;
    else if (it.via) body += `<div class="via-note">Занята через парную стоянку ${esc(it.via)}.</div>`;
  } else if (st === 'occupied') {
    body += `<div class="via-note">Занята${it.via ? ' через парную стоянку ' + esc(it.via) : ''}.</div>`;
  } else {
    body += `<div class="big-free"${st === 'planned' ? ' style="padding-bottom:8px"' : ''}><div class="ring"${st === 'planned' ? ' style="background:var(--amber-bg);border-color:#f59e0b"' : ''}><i${st === 'planned' ? ' style="background:#f59e0b;box-shadow:0 0 20px #f59e0b"' : ''}></i></div><b${st === 'planned' ? ' style="color:var(--amber)"' : ''}>${st === 'planned' ? 'Стоянка запланирована' : 'Стоянка свободна'}</b><p>${st === 'planned' ? 'МС№ назначен, колодки ещё не установлены' : 'Можно ставить ВС'}</p></div>`;
  }
  const plan = (it.planned || []).concat(l && l.pair && itemFor(SELECTED) !== ST[l.pair] && ST[l.pair] ? (ST[l.pair].planned || []) : []);
  if (plan.length) body += `<div class="sh"><div class="k">Запланированы на эту стоянку</div>${plannedRows(plan)}</div>`;
  sd.innerHTML = `<div class="p-head ${st}"><span class="p-badge">${esc(l ? labelOf(l) : code)}</span><div><h3>Стоянка ${esc(l ? labelOf(l) : code)}</h3><div class="status-word ${st}"><i></i>${wordRu}</div></div>
    <button class="p-close" type="button" title="Закрыть"><svg class="icon" viewBox="0 0 24 24"><path d="M18 6 6 18M6 6l12 12"/></svg></button></div><div class="p-body">${body}</div>`;
  sd.querySelector('.p-close').addEventListener('click', () => select(SELECTED));
}
function mapIdFor(code) {
  if (LAYOUT.some(l => l.id === code)) return code;
  const p = PAIRS.find(x => x[0] === code); if (p) return code + 'L';
  return code;
}

// ─── "Сейчас на перроне" ───────────────────────────────────
function renderParked() {
  const seen = new Set(), rows = [];
  Object.values(ST).forEach(s => {
    if (s.status !== 'occupied' || s.via || !s.aircraft) return;
    const key = s.aircraft.reg || s.code; if (seen.has(key)) return; seen.add(key);
    rows.push(s);
  });
  rows.sort((a, b) => (parseDT(a.since) || 0) - (parseDT(b.since) || 0));
  $('parked-count').textContent = rows.length ? `${rows.length} ВС` : '';
  if (!rows.length) { $('parked').innerHTML = '<div class="nobody">Сейчас все стоянки свободны</div>'; return; }
  $('parked').innerHTML = `<div class="tscroll"><table class="ptable"><thead><tr><th>Стоянка</th><th>Борт</th><th>Тип</th><th>Авиакомпания</th><th>Прилёт</th><th>Колодки</th><th>На стоянке</th><th>Вылет (план)</th></tr></thead><tbody>${rows.map(s => {
    const a = s.aircraft, since = parseDT(s.since), id = mapIdFor(s.code), long = since && (Date.now() - since) > 24 * 3600e3;
    return `<tr data-id="${esc(id)}" class="${SELECTED === id ? 'sel' : ''}"><td><span class="sid">${esc(s.code)}</span></td><td class="mono">${esc(a.reg || '—')}</td><td>${esc(a.type || '—')}</td><td>${esc(a.airline || '—')}</td>
      <td>${a.arr ? `<span class="mono">${esc(a.arr.number)}</span> <small>${esc(a.arr.from || '')}</small>` : '—'}</td>
      <td>${since ? fmtDM(since) + ' ' + fmtHM(since) : '—'}</td><td class="${long ? 'late' : ''}">${since ? dur(since) : '—'}</td>
      <td>${a.dep ? `<span class="mono">${esc(a.dep.number)}</span> <small>${dayWord(a.dep.date)}${a.dep.time ? ' ' + a.dep.time : ''}</small>` : '<small>не назначен</small>'}</td></tr>`; }).join('')}</tbody></table></div>`;
  $('parked').querySelectorAll('tr[data-id]').forEach(tr => tr.addEventListener('click', () => select(tr.dataset.id)));
}

// ─── KPI ───────────────────────────────────────────────────
function renderKpis() {
  if (!$('kpis')) return;
  const k = STATE.kpi || {}, am = k.acts_month || {};
  const delta = k.flights_prev_same ? Math.round((k.flights_month - k.flights_prev_same) / k.flights_prev_same * 100) : null;
  const p = positions(), all = p.map.map(x => x.st).concat(p.extra.map(s => s.status));
  const occ = all.filter(s => s === 'occupied').length, pl = all.filter(s => s === 'planned').length, tot = all.length || 1;
  const tile = (cls, icon, label, value, detail, extra = '') => `<div class="kpi2 ${cls}"><div class="k"><span class="ic">${ic(icon)}</span>${label}</div><div class="v">${value}</div>${extra}<div class="d">${detail}</div></div>`;
  $('kpis').innerHTML = [
    tile('k-flights', 'plane', 'Рейсы сегодня', fmtInt(k.flights_today), `<span>прилёт <b>${fmtInt(k.arrivals_today)}</b></span><span>вылет <b>${fmtInt(k.departures_today)}</b></span>`),
    tile('k-month', 'cal', esc(k.month_label || 'Месяц'), fmtInt(k.flights_month) + '<small>рейсов</small>',
      (delta === null ? '' : `<span class="${delta >= 0 ? 'up' : 'down'}">${delta >= 0 ? '▲' : '▼'} ${Math.abs(delta)}%</span><span>к тому же периоду прошлого месяца</span>`) + (k.cancelled_month ? `<span>отменено <b>${k.cancelled_month}</b></span>` : '')),
    tile('k-usd', 'usd', 'Выручка за месяц, USD', '$' + fmtInt(k.revenue_month && k.revenue_month.USD), '<span>утверждённые акты, с НДС</span>'),
    tile('k-uzs', 'coins', 'Выручка за месяц, UZS', compact(k.revenue_month && k.revenue_month.UZS) + '<small>сум</small>', `<span>${fmtInt(k.revenue_month && k.revenue_month.UZS)} сум</span>`),
    tile('k-acts', 'doc', 'Акты за месяц', fmtInt((am.approved || 0) + (am.exported || 0)) + '<small>утв.</small>',
      `<span>черновиков <b class="${k.drafts_all ? 'warn' : ''}">${fmtInt(k.drafts_all)}</b></span><span>без акта <b class="${k.flights_no_act ? 'warn' : ''}">${fmtInt(k.flights_no_act)}</b></span>`),
    tile('k-stands', 'pin', 'Стоянки сейчас', `${occ}<small>из ${tot} занято</small>`, `<span>запланировано <b>${pl}</b></span><span>свободно <b>${tot - occ - pl}</b></span>`,
      `<div class="bar-mini" title="занято / запланировано / свободно"><span style="width:${occ / tot * 100}%;background:#ef4444"></span><span style="width:${pl / tot * 100}%;background:#f59e0b"></span><span style="flex:1;background:#22c55e"></span></div>`),
  ].join('');
}

// ─── подсказка ─────────────────────────────────────────────
const tipEl = $('tip');
function showTip(html, ev) {
  tipEl.innerHTML = html; tipEl.classList.add('on');
  const r = tipEl.getBoundingClientRect(); let x = ev.clientX + 14, y = ev.clientY + 14;
  if (x + r.width > window.innerWidth - 8) x = ev.clientX - r.width - 14;
  if (y + r.height > window.innerHeight - 8) y = ev.clientY - r.height - 14;
  tipEl.style.left = x + 'px'; tipEl.style.top = y + 'px';
}
const hideTip = () => tipEl.classList.remove('on');
const C1 = '#6d28d9', C2 = '#db2777';
const topRound = (x, y, w, h, r) => { r = Math.min(r, w / 2, h); return h <= 0 ? '' : `M${x} ${y + h} V${y + r} Q${x} ${y} ${x + r} ${y} H${x + w - r} Q${x + w} ${y} ${x + w} ${y + r} V${y + h} Z`; };
const rightRound = (x, y, w, h, r) => { r = Math.min(r, h / 2, w); return w <= 0 ? '' : `M${x} ${y} H${x + w - r} Q${x + w} ${y} ${x + w} ${y + r} V${y + h - r} Q${x + w} ${y + h} ${x + w - r} ${y + h} H${x} Z`; };
function niceMax(v) { if (v <= 0) return 1; const p = Math.pow(10, Math.floor(Math.log10(v))), n = v / p; return (n <= 1 ? 1 : n <= 2 ? 2 : n <= 2.5 ? 2.5 : n <= 5 ? 5 : 10) * p; }

// рейсы по дням: две линии (прилёты/вылеты), будущее — пунктир на подложке
function chartDaily() {
  const el = $('chart-daily'), d = STATE.daily || []; if (!el) return;
  $('daily-legend').innerHTML = `<span><i style="background:${C1}"></i>Прилёты</span><span><i style="background:${C2}"></i>Вылеты</span><span><i class="dash"></i>План (будущие даты)</span>`;
  if (!d.length) { el.innerHTML = '<div class="chart-empty">Нет данных</div>'; return; }
  const W = Math.max(520, $('chart-daily').clientWidth - 28), H = 250, L = 34, R = 12, T = 12, B = 26, iw = W - L - R, ih = H - T - B;
  const max = niceMax(Math.max(2, ...d.map(x => Math.max(x.arrivals, x.departures))));
  const X = i => L + (d.length === 1 ? iw / 2 : i * iw / (d.length - 1)), Y = v => T + ih - v / max * ih;
  const ti = d.findIndex(x => x.date === STATE.today);
  const ticks = [0, max / 2, max].map(v => `<line x1="${L}" x2="${W - R}" y1="${Y(v)}" y2="${Y(v)}"/>`).join('');
  const yl = [0, max / 2, max].map(v => `<text x="${L - 8}" y="${Y(v) + 4}" text-anchor="end">${Number.isInteger(v) ? v : v.toFixed(1)}</text>`).join('');
  const xl = d.map((x, i) => ((i % 5 === 0 && (ti < 0 || Math.abs(i - ti) > 2)) || i === ti) ? `<text x="${X(i)}" y="${H - 6}" text-anchor="middle"${i === ti ? ' font-weight="800" fill="#6d28d9"' : ''}>${i === ti ? 'сегодня' : dmy(x.date)}</text>` : '').join('');
  const line = (key, color) => {
    const past = d.map((x, i) => [i, x]).filter(([i, x]) => !x.future), fut = d.map((x, i) => [i, x]).filter(([i, x]) => x.future || i === ti);
    const path = pts => pts.map(([i, x], j) => (j ? 'L' : 'M') + X(i).toFixed(1) + ' ' + Y(x[key]).toFixed(1)).join(' ');
    return `<path d="${path(past)}" fill="none" stroke="${color}" stroke-width="2" stroke-linejoin="round"/>` +
      (fut.length > 1 ? `<path d="${path(fut)}" fill="none" stroke="${color}" stroke-width="2" stroke-dasharray="5 4" opacity=".75"/>` : '');
  };
  const fx = ti >= 0 ? X(ti) : W - R;
  el.innerHTML = `<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="Рейсы по дням">
    <rect class="future" x="${fx}" y="${T}" width="${W - R - fx}" height="${ih}"/>
    <g class="grid">${ticks}</g><g class="axis">${yl}${xl}</g>
    ${ti >= 0 ? `<line class="today-line" x1="${fx}" x2="${fx}" y1="${T}" y2="${T + ih}"/>` : ''}
    ${line('arrivals', C1)}${line('departures', C2)}
    <line class="cross" id="dx" x1="0" x2="0" y1="${T}" y2="${T + ih}" visibility="hidden"/>
    <g id="dmk" visibility="hidden"><circle id="dm1" r="4.5" fill="${C1}" stroke="#fff" stroke-width="2"/><circle id="dm2" r="4.5" fill="${C2}" stroke="#fff" stroke-width="2"/></g>
    <rect class="hit" id="dhit" x="${L}" y="${T}" width="${iw}" height="${ih}"/></svg>`;
  const svg = el.querySelector('svg'), hit = svg.querySelector('#dhit');
  hit.addEventListener('mousemove', ev => {
    const pt = svg.createSVGPoint(); pt.x = ev.clientX; pt.y = ev.clientY;
    const p = pt.matrixTransform(svg.getScreenCTM().inverse());
    const i = Math.max(0, Math.min(d.length - 1, Math.round((p.x - L) / iw * (d.length - 1)))), x = d[i];
    const cx = svg.querySelector('#dx'); cx.setAttribute('x1', X(i)); cx.setAttribute('x2', X(i)); cx.setAttribute('visibility', 'visible');
    svg.querySelector('#dmk').setAttribute('visibility', 'visible');
    svg.querySelector('#dm1').setAttribute('cx', X(i)); svg.querySelector('#dm1').setAttribute('cy', Y(x.arrivals));
    svg.querySelector('#dm2').setAttribute('cx', X(i)); svg.querySelector('#dm2').setAttribute('cy', Y(x.departures));
    const dt = new Date(x.date + 'T00:00:00');
    showTip(`<div class="h">${DOW[dt.getDay()]}, ${dt.getDate()} ${MON[dt.getMonth()]}${x.future ? ' · план' : ''}</div>
      <div class="r"><span><i style="background:${C1}"></i>Прилёты</span><b>${x.arrivals}</b></div>
      <div class="r"><span><i style="background:${C2}"></i>Вылеты</span><b>${x.departures}</b></div>`, ev);
  });
  hit.addEventListener('mouseleave', () => { hideTip(); svg.querySelector('#dx').setAttribute('visibility', 'hidden'); svg.querySelector('#dmk').setAttribute('visibility', 'hidden'); });
}

// авиакомпании: горизонтальные бары по числу рейсов за месяц
function chartAirlines() {
  const el = $('chart-airlines'), d = STATE.airlines || []; if (!el) return;
  if (!d.length) { el.innerHTML = '<div class="chart-empty">В этом месяце рейсов пока нет</div>'; return; }
  const W = Math.max(360, $('chart-airlines').clientWidth - 28), rowH = 30, T = 4, LW = Math.min(230, W * .42), R = 34, H = T + d.length * rowH;
  const max = Math.max(...d.map(x => x.flights)), bw = W - LW - R;
  const mx = Math.floor(LW / 7.2), short = s => s.length > mx ? s.slice(0, mx - 1) + '…' : s;
  el.innerHTML = `<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="Рейсы по авиакомпаниям"><g>${d.map((x, i) => {
    const y = T + i * rowH, w = Math.max(2, x.flights / max * bw);
    return `<g class="row" data-i="${i}"><text class="lbl2" x="${LW - 10}" y="${y + 19}" text-anchor="end">${esc(short(x.name))}</text>
      <path class="bar" d="${rightRound(LW, y + 7, w, 16, 4)}" fill="${C1}"/>
      <text class="lbl" x="${LW + w + 6}" y="${y + 19.5}">${x.flights}</text>
      <rect class="hit" x="0" y="${y}" width="${W}" height="${rowH}"/></g>`; }).join('')}</g></svg>`;
  const g = el.querySelector('svg > g');
  el.querySelectorAll('.row').forEach(r => {
    r.addEventListener('mousemove', ev => { const x = d[+r.dataset.i]; g.classList.add('dimmed'); el.querySelectorAll('.bar').forEach(b => b.classList.remove('on')); r.querySelector('.bar').classList.add('on');
      showTip(`<div class="h">${esc(x.name)}</div><div class="r"><span>Рейсов за месяц</span><b>${x.flights}</b></div>${x.usd ? `<div class="r"><span>Выручка USD</span><b>$${fmtInt(x.usd)}</b></div>` : ''}${x.uzs ? `<div class="r"><span>Выручка UZS</span><b>${fmtInt(x.uzs)}</b></div>` : ''}`, ev); });
    r.addEventListener('mouseleave', () => { hideTip(); g.classList.remove('dimmed'); });
  });
}

// выручка по месяцам: вертикальные бары, одна валюта на график
function chartRevenue(elId, cur) {
  const el = $(elId); if (!el) return; let d = (STATE.revenue || []).slice();
  while (d.length > 1 && !d[0].USD && !d[0].UZS) d.shift();   // до запуска системы данных нет
  if (!d.some(x => x[cur])) { el.innerHTML = '<div class="chart-empty">Нет утверждённых актов в этой валюте</div>'; return; }
  const W = Math.max(320, el.clientWidth - 28), H = 230, L = 8, R = 8, T = 24, B = 26, ih = H - T - B, slot = (W - L - R) / d.length, bw = Math.min(56, slot * .56);
  const max = niceMax(Math.max(...d.map(x => x[cur])));
  const color = cur === 'USD' ? '#16a34a' : '#0d9488';
  el.innerHTML = `<svg viewBox="0 0 ${W} ${H}" role="img" aria-label="Выручка ${cur} по месяцам">
    <g class="grid"><line x1="${L}" x2="${W - R}" y1="${T + ih}" y2="${T + ih}"/></g><g class="bars">${d.map((x, i) => {
      const v = x[cur], h = v / max * ih, cx = L + slot * i + slot / 2, y = T + ih - h, cm = x.month === (STATE.today || '').slice(0, 7);
      return `<g class="col" data-i="${i}"><path class="bar" d="${topRound(cx - bw / 2, y, bw, h, 4)}" fill="${color}"${cm ? ' opacity=".6"' : ''}/>
        ${v ? `<text class="lbl" x="${cx}" y="${y - 6}" text-anchor="middle">${cur === 'USD' ? '$' + compact(v) : compact(v)}</text>` : ''}
        <text class="axis" x="${cx}" y="${H - 7}" text-anchor="middle" fill="#7b8aa0" font-size="11.5"${cm ? ' font-weight="800"' : ''}>${x.label}${cm ? ' *' : ''}</text>
        <rect class="hit" x="${cx - slot / 2}" y="${T - 20}" width="${slot}" height="${ih + 20}"/></g>`; }).join('')}</g></svg>`;
  el.querySelectorAll('.col').forEach(c => {
    c.addEventListener('mousemove', ev => { const x = d[+c.dataset.i], cm = x.month === (STATE.today || '').slice(0, 7);
      showTip(`<div class="h">${x.label} ${x.month.slice(0, 4)}${cm ? ' · месяц ещё идёт' : ''}</div><div class="r"><span>Выручка</span><b>${fmtMoney(x[cur], cur)}</b></div><div class="r"><span>Актов (все валюты)</span><b>${x.acts}</b></div>`, ev); });
    c.addEventListener('mouseleave', hideTip);
  });
}

// ─── списки ────────────────────────────────────────────────
function renderUpcoming() {
  const d = STATE.upcoming || []; if (!$('upcoming')) return;
  if (!d.length) { $('upcoming').innerHTML = '<div class="nobody">На сегодня и завтра рейсов нет</div>'; return; }
  let last = '';
  $('upcoming').innerHTML = `<div class="tscroll"><table class="ptable"><thead><tr><th>Время</th><th></th><th>Рейс</th><th>Авиакомпания</th><th>Борт / тип</th><th>Маршрут</th><th>МС№</th></tr></thead><tbody>${d.map(f => {
    const sep = f.date !== last ? `<tr class="day-sep"><td colspan="7">${dayWord(f.date)}</td></tr>` : ''; last = f.date;
    return sep + `<tr data-stand="${esc(f.stand || '')}"><td class="mono">${f.time || '—'}</td><td><span class="pill ${f.op === 'arrival' ? 'arr' : 'dep'}">${f.op === 'arrival' ? 'ПРИЛЁТ' : 'ВЫЛЕТ'}</span></td>
      <td class="mono">${esc(f.number)}</td><td>${esc(f.airline || '—')}</td><td><span class="mono">${esc(f.reg || '—')}</span> <small>${esc(f.type || '')}</small></td>
      <td>${f.op === 'arrival' ? 'из ' : 'в '}${esc(f.route || '—')} ${f.intl ? '<span class="pill intl">INT</span>' : ''}</td><td>${f.stand ? `<span class="sid" style="font-size:12px">${esc(f.stand)}</span>` : '<small>—</small>'}</td></tr>`; }).join('')}</tbody></table></div>`;
  $('upcoming').querySelectorAll('tr[data-stand]').forEach(tr => tr.addEventListener('click', () => { const s = tr.dataset.stand; if (s) { select(mapIdFor(s)); window.scrollTo({ top: $('wrap2d').closest('.card').offsetTop - 10, behavior: 'smooth' }); } }));
}
function renderActs() {
  const d = STATE.recent_acts || []; if (!$('acts')) return;
  if (!d.length) { $('acts').innerHTML = '<div class="nobody">Утверждённых актов пока нет</div>'; return; }
  $('acts').innerHTML = `<div class="tscroll"><table class="ptable"><thead><tr><th>Акт</th><th>Рейс / борт</th><th>Авиакомпания</th><th class="num">Сумма с НДС</th><th>Утверждён</th></tr></thead><tbody>${d.map(a => {
    const at = parseDT(a.at);
    return `<tr style="cursor:default"><td class="mono">${esc(a.number)}<br><span class="pill ${a.op === 'arrival' ? 'arr' : 'dep'}">${a.op === 'arrival' ? 'прилёт' : 'вылет'}</span></td>
      <td><span class="mono">${esc(a.flight)}</span><br><small>${esc(a.reg || '')}</small></td><td>${esc(a.airline || '—')}</td>
      <td class="num"><b>${fmtMoney(a.sum, a.cur)}</b></td><td>${at ? dayWord(a.at.slice(0, 10)) + ', ' + fmtHM(at) : '—'}</td></tr>`; }).join('')}</tbody></table></div>`;
}

// ─── сборка ────────────────────────────────────────────────
function indexStands() { ST = {}; (STATE.stands || []).forEach(s => { ST[s.code] = s; }); }
function renderMap() { drawStands(); render3D(); renderStandStats(); }
function renderAll() {
  indexStands(); renderKpis(); renderMap(); renderSide(); renderParked();
  chartDaily(); chartAirlines(); chartRevenue('chart-usd', 'USD'); chartRevenue('chart-uzs', 'UZS');
  renderUpcoming(); renderActs(); renderUpd();
}
function renderUpd() {
  const u = $('upd'), d = parseDT((STATE.generated_at || '').slice(0, 19));
  u.classList.toggle('stale', Date.now() - LAST_OK > REFRESH_MS * 3);
  u.querySelector('span').textContent = d ? 'обновлено ' + fmtHM(d) + ':' + pad(d.getSeconds()) : 'обновлено —';
}
async function refresh() {
  try {
    const r = await fetch(STATE_URL, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
    if (r.status === 401 || r.redirected || !(r.headers.get('content-type') || '').includes('json')) { location.href = '/login'; return; }
    if (!r.ok) throw new Error(r.status);
    STATE = await r.json(); LAST_OK = Date.now(); renderAll();
  } catch (e) { renderUpd(); }
}
function tickClock() {
  const n = new Date();
  $('clock').textContent = fmtHM(n);
  $('date').textContent = `${DOW[n.getDay()]}, ${n.getDate()} ${MON[n.getMonth()]}`;
}

document.getElementById('scheme').innerHTML = baseSvg() + '<g id="stands-layer"></g>';
document.querySelectorAll('.vtog button').forEach(b => b.addEventListener('click', () => setView(b.dataset.v === '3d')));
$('q').addEventListener('input', e => { QUERY = e.target.value; renderMap(); });
$('filter-note').addEventListener('click', () => setFilter(FILTER_ST));
$('btn-board').addEventListener('click', () => {
  if (TABLO_ONLY) {   // на /tablo страница и так в режиме табло — кнопка только разворачивает на весь экран
    if (document.fullscreenElement) document.exitFullscreen().catch(() => {});
    else if (document.documentElement.requestFullscreen) document.documentElement.requestFullscreen().catch(() => {});
    return;
  }
  const on = document.body.classList.toggle('board'); $('board-lbl').textContent = on ? 'Выйти из табло' : 'Табло';
  if (on && document.documentElement.requestFullscreen) document.documentElement.requestFullscreen().catch(() => {});
  if (!on && document.fullscreenElement) document.exitFullscreen().catch(() => {});
  if (VIEW3D) fit3D();
});
if (document.body.classList.contains('board')) $('board-lbl').textContent = TABLO_ONLY ? 'На весь экран' : 'Выйти из табло';
if (TABLO_ONLY) document.addEventListener('fullscreenchange', () => { $('board-lbl').textContent = document.fullscreenElement ? 'Свернуть' : 'На весь экран'; if (VIEW3D) fit3D(); });
let RZ = 0; window.addEventListener('resize', () => { if (VIEW3D) fit3D(); clearTimeout(RZ); RZ = setTimeout(() => { chartDaily(); chartAirlines(); chartRevenue('chart-usd', 'USD'); chartRevenue('chart-uzs', 'UZS'); }, 150); });
document.addEventListener('keydown', e => { if (e.key === 'Escape' && SELECTED) select(SELECTED); });

tickClock(); setInterval(tickClock, 1000 * 10);
renderAll(); setView(VIEW3D);
setInterval(refresh, REFRESH_MS);
setInterval(() => { renderUpd(); }, 15000);
})();
