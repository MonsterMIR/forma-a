<?php
/**
 * ДОБАВЛЕНО (09.12.2026, раунд 230): панель директора. Разметка-каркас;
 * всё содержимое рисует /assets/director/director.js из встроенного JSON
 * (и затем обновляет из /director/state каждые 30 с).
 */
?>
<section class="kpis" id="kpis" aria-label="Ключевые показатели"></section>

<section class="toolbar card">
  <div class="stats" id="stand-stats"></div>
  <div class="search"><svg class="icon" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg><input id="q" placeholder="Найти борт, рейс, стоянку…" autocomplete="off"></div>
  <div class="vtog" title="Вид схемы"><button type="button" data-v="2d">2D</button><button type="button" data-v="3d">3D</button></div>
</section>

<section class="card scheme-card">
  <div id="scene3d" class="hidden"><div class="plane3d" id="plane3d"></div></div>
  <div class="scheme-wrap" id="wrap2d"><svg id="scheme" viewBox="0 0 1920 418" role="img" aria-label="Схема перрона"></svg></div>
  <div class="scheme-foot">
    <span class="lg"><i style="background:#22c55e;box-shadow:0 0 6px #22c55e"></i>Свободна</span>
    <span class="lg"><i style="background:#ef4444"></i>Занята (колодки установлены)</span>
    <span class="lg"><i style="background:#f59e0b"></i>Запланирована (МС№ назначен)</span>
    <span id="extra-stands"></span>
    <span class="lg hint"><svg class="icon" viewBox="0 0 24 24"><path d="M9 9l10 4-4 2-2 4z"/><path d="M5 3v4M3 5h4"/></svg>Нажмите на стоянку — подробности справа</span>
    <span id="filter-note" class="hidden"></span>
  </div>
</section>

<div class="work">
  <section class="card list-card">
    <div class="lc-head"><h3><svg class="icon" viewBox="0 0 24 24"><path d="M17.8 19.2 16 11l3.5-3.5C21 6 21.5 4 21 3c-1-.5-3 0-4.5 1.5L13 8 4.8 6.2c-.5-.1-.9.1-1.1.5l-.3.5c-.2.5-.1 1 .3 1.3L9 12l-2 3H4l-1 1 3 2 2 3 1-1v-3l3-2 3.5 5.3c.3.4.8.5 1.3.3l.5-.2c.4-.3.6-.7.5-1.2z"/></svg>Сейчас на перроне</h3><span id="parked-count"></span></div>
    <div id="parked"></div>
  </section>
  <aside class="side card" id="side"></aside>
</div>

<div class="grid2 analytics">
  <section class="card chart-card wide">
    <div class="lc-head"><h3>Рейсы по дням</h3><span class="sub">30 дней назад и 7 дней вперёд (план)</span></div>
    <div class="legend" id="daily-legend"></div>
    <div class="chart" id="chart-daily"></div>
  </section>
  <section class="card chart-card">
    <div class="lc-head"><h3>Авиакомпании</h3><span class="sub" id="air-sub">рейсов в этом месяце</span></div>
    <div class="chart" id="chart-airlines"></div>
  </section>
</div>

<div class="grid2 analytics">
  <section class="card chart-card">
    <div class="lc-head"><h3>Выручка, USD</h3><span class="sub">утверждённые акты по месяцам, с НДС</span></div>
    <div class="chart" id="chart-usd"></div>
  </section>
  <section class="card chart-card">
    <div class="lc-head"><h3>Выручка, UZS</h3><span class="sub">утверждённые акты по месяцам, с НДС</span></div>
    <div class="chart" id="chart-uzs"></div>
  </section>
</div>

<div class="grid2 analytics">
  <section class="card list-card">
    <div class="lc-head"><h3>Ближайшие рейсы</h3><span class="sub">сегодня и завтра</span></div>
    <div id="upcoming"></div>
  </section>
  <section class="card list-card">
    <div class="lc-head"><h3>Последние утверждённые акты</h3></div>
    <div id="acts"></div>
  </section>
</div>

<script type="application/json" id="initial-state"><?= json_encode($state, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
