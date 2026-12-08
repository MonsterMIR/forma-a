/**
 * Раунд 201. Рендерит готовый самодостаточный HTML (подписи/QR уже
 * инлайнены как data:-URI вызывающим кодом — ActPdfService::generate())
 * в PDF через headless Chromium (Puppeteer) — тот же движок, что печатает
 * страницу, когда пользователь сам жмёт "Печать" в браузере. Заменяет
 * dompdf как основной механизм генерации PDF для вложений в письмах:
 * dompdf не является настоящим браузером и у него накопился целый ряд
 * собственных особенностей (раунды 195/199/200), не имеющих отношения к
 * самой вёрстке — тогда как headless Chromium воспроизводит именно то,
 * что видно по кнопке "Печать", без точечных обходов под конкретный движок.
 *
 * Вызывается из PHP (ActPdfService::generateViaChromium()) как:
 *   node render.js <входной .html> <выходной .pdf>
 * Код возврата 0 + непустой выходной файл = успех. Любая ошибка — код
 * возврата 1, подробности в stderr; вызывающий код просто откатывается
 * на dompdf как на запасной вариант.
 *
 * ИЗМЕНЕНО (08.12.2026, раунд 229, по жалобе пользователя на акт
 * № 0411/XX-VHRDI — "акт выглядит иначе, чем остальные"): расследование
 * показало, что сам HTML/CSS не виноват — акт просто попал в dompdf-
 * фолбэк (иначе выглядящий: больше страниц, другие отступы), потому что
 * ОДНА попытка puppeteer.launch() в тот момент не удалась. Нагрузочная
 * проверка (8 и 16 параллельных вызовов) показала, что на сервере почти
 * полностью исчерпан swap (7.9 из 8 ГБ использовано даже в простое) —
 * при параллельных запусках Chromium ощутимо замедляется (до ~15-17с на
 * один рендер при 16 одновременных вместо обычных ~2с), то есть рендер
 * иногда просто не укладывается в разумное время/память с первой попытки.
 * Это отдельная, инфраструктурная проблема (нехватка памяти на сервере),
 * решение которой (увеличение RAM/swap или лимит на параллельные рендеры)
 * — не код, см. отчёт пользователю. Но раз Chromium почти всегда отрабатывает
 * нормально при повторной попытке (сама проблема — по природе временная,
 * связанная с моментной нагрузкой), добавлена одна повторная попытка
 * ПЕРЕД тем, как сдаться и откатиться на dompdf — это должно закрыть
 * подавляющее большинство случаев "иначе выглядящего" акта без необходимости
 * трогать разметку/вёрстку print.php вообще.
 */
const fs = require('fs');
const puppeteer = require('puppeteer');

async function renderOnce(html, outPath) {
  const browser = await puppeteer.launch({
    headless: 'new',
    args: ['--no-sandbox', '--disable-setuid-sandbox'],
  });
  try {
    const page = await browser.newPage();
    // Активируем именно print-правила CSS (@media print в print.php) —
    // то же самое, что браузер делает сам при реальной печати/"Сохранить
    // как PDF", и ровно то, что раньше (до раунда 199) не включалось
    // в dompdf по умолчанию.
    await page.emulateMediaType('print');
    await page.setContent(html, { waitUntil: 'networkidle0' });
    await page.pdf({
      path: outPath,
      printBackground: true,   // сохраняем цветные плашки шапки/заголовков таблиц
      preferCSSPageSize: true, // уважаем @page { size: A4 portrait; margin: 6mm 7mm; } из print.php
    });
  } finally {
    await browser.close();
  }
}

(async () => {
  const [, , htmlPath, outPath] = process.argv;
  if (!htmlPath || !outPath) {
    console.error('usage: node render.js <input.html> <output.pdf>');
    process.exit(2);
  }

  const html = fs.readFileSync(htmlPath, 'utf8');

  const MAX_ATTEMPTS = 2;
  let lastErr = null;
  for (let attempt = 1; attempt <= MAX_ATTEMPTS; attempt++) {
    try {
      await renderOnce(html, outPath);
      lastErr = null;
      break;
    } catch (err) {
      lastErr = err;
      console.error(`RENDER_ATTEMPT_${attempt}_FAILED:`, err && err.stack ? err.stack : err);
      // Небольшая пауза перед повтором — даёт моменту нагрузки (если
      // причина в нём) шанс спасть, вместо немедленного повторного удара
      // по тем же ресурсам.
      if (attempt < MAX_ATTEMPTS) {
        await new Promise((resolve) => setTimeout(resolve, 1000));
      }
    }
  }

  if (lastErr) {
    throw lastErr;
  }
})().catch((err) => {
  console.error('RENDER_ERROR:', err && err.stack ? err.stack : err);
  process.exit(1);
});
