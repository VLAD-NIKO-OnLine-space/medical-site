// «Макеты для печати»: накладывает QR и коды комплектов на заготовки типографии и отдаёт готовые PDF.
// Всё в браузере (pdf-lib): страницы заготовки встраиваются в итоговый PDF один раз и переиспользуются на каждом
// комплекте — файл на 100 врачей весит почти как сама заготовка. QR — векторный, 100 % чёрного (CMYK), на белой подложке;
// код — шрифтом Inter ExtraBold (встраивается). Места — в мм от левого верхнего угла страницы (с вылетами).
(() => {
  const root = document.querySelector("[data-layouts]");
  if (!root || !window.PDFLib) return;
  const { PDFDocument, cmyk, rgb } = PDFLib;
  const MM = 72 / 25.4;
  const api = root.dataset.api;
  const fontUrl = root.dataset.font;
  const BLACK = cmyk(0, 0, 0, 1);
  const WHITE = cmyk(0, 0, 0, 0);
  const SAMPLE = { id: 0, name: "", promo: "1234", access: "5678", promo_qr: "https://bestoncolog.ru/?s=1234", access_qr: "https://bestoncolog.ru/vrach/?k=5678&t=sample" };
  // под этими именами заказ идёт в типографии — не менять
  const FILE_NAMES = { patient: "Видеогид_пациент", doctor: "Видеогид_врач" };
  let fontBytes;
  const templates = {};

  const getFont = async () => (fontBytes ??= await (await fetch(fontUrl)).arrayBuffer());
  const getTemplate = async (kind, version) => {
    const key = kind + version;
    if (!templates[key]) {
      const res = await fetch(`${api}?template=${kind}&v=${version}`, { credentials: "same-origin" });
      if (!res.ok) throw new Error("заготовка не загрузилась");
      templates[key] = await res.arrayBuffer();
    }
    return templates[key];
  };

  // QR вектором: белая подложка на всё место, модули — с полем в 2 модуля внутри (для считывания на цветном фоне)
  const drawQr = (page, text, x, top, size, pageH) => {
    const q = qrcode(0, "M");
    q.addData(text);
    q.make();
    const n = q.getModuleCount();
    const cell = size / (n + 4);
    page.drawRectangle({ x, y: pageH - top - size, width: size, height: size, color: WHITE });
    let path = "";
    for (let r = 0; r < n; r++) {
      for (let c = 0; c < n; c++) {
        // соседние тёмные модули в строке — одним прямоугольником: меньше векторов, нет щелей при печати
        if (!q.isDark(r, c)) continue;
        let run = 1;
        while (c + run < n && q.isDark(r, c + run)) run++;
        path += `M${(c + 2) * cell} ${(r + 2) * cell}h${run * cell}v${cell}h${-run * cell}z`;
        c += run - 1;
      }
    }
    page.drawSvgPath(path, { x, y: pageH - top, color: BLACK });
  };

  // код: size — высота цифр в мм; у Inter высота цифр ≈ 0,727 кегля
  const drawCode = (page, font, text, x, top, size, pageH) => {
    const fontSize = size / 0.727;
    page.drawText(text, { x, y: pageH - top - size, size: fontSize, font, color: BLACK, characterSpacing: fontSize * 0.04 });
  };

  /** Итоговый PDF одного макета для списка комплектов: на каждый комплект — все страницы заготовки с QR и кодами. */
  const buildPdf = async (layout, kind, kits, { outline = false } = {}) => {
    const src = await PDFDocument.load(await getTemplate(kind, layout.version));
    const doc = await PDFDocument.create();
    doc.registerFontkit(fontkit);
    const font = await doc.embedFont(await getFont(), { subset: true });
    const srcPages = src.getPages();
    const embedded = await doc.embedPages(srcPages);
    for (const kit of kits) {
      srcPages.forEach((sp, i) => {
        const box = sp.getMediaBox();
        const page = doc.addPage([box.width, box.height]);
        page.drawPage(embedded[i], { x: 0, y: 0, width: box.width, height: box.height });
        // обрез и вылеты — как в заготовке (относительно её MediaBox)
        for (const [get, set] of [["getTrimBox", "setTrimBox"], ["getBleedBox", "setBleedBox"]]) {
          const b = sp[get]();
          if (b && (b.width < box.width - 0.5 || b.height < box.height - 0.5)) page[set](b.x - box.x, b.y - box.y, b.width, b.height);
        }
        const pageH = box.height;
        for (const s of layout.slots.filter((s) => s.page === i + 1)) {
          const [x, top, size] = [s.x * MM, s.y * MM, s.size * MM];
          if (s.item.endsWith("_qr")) drawQr(page, kit[s.item], x, top, size, pageH);
          else drawCode(page, font, kit[s.item], x, top, size, pageH);
          if (outline) {
            const fs = size / 0.727;
            const w = s.item.endsWith("_qr") ? size : font.widthOfTextAtSize(kit[s.item], fs) + fs * 0.04 * (kit[s.item].length - 1);
            page.drawRectangle({ x, y: pageH - top - size, width: w, height: size, borderColor: rgb(0.85, 0.1, 0.6), borderWidth: 0.8, borderDashArray: [3, 2] });
          }
        }
        // № комплекта мелко на вылете (за линией обреза — отрежется): типография видит, чей это экземпляр
        const trim = page.getTrimBox();
        if (kit.id && trim.y >= 2 * MM) page.drawText(`BestOncolog · комплект № ${kit.id}`, { x: trim.x, y: trim.y / 2 - 2, size: 5, font, color: BLACK });
      });
    }
    return doc.save();
  };

  const download = (bytes, name) => {
    const a = document.createElement("a");
    a.href = URL.createObjectURL(new Blob([bytes], { type: "application/pdf" }));
    a.download = name;
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 60000);
  };

  const readSlots = (form) => [...form.querySelectorAll("[data-slot-rows] tr")].map((tr) => {
    const v = (k) => tr.querySelector(`[data-slot="${k}"]`).value.trim().replace(",", ".");
    return { page: +v("page"), item: v("item"), x: +v("x"), y: +v("y"), size: +v("size") };
  }).filter((s) => s.item && s.size > 0 && Number.isFinite(s.x) && Number.isFinite(s.y));

  // дроп-зона: показать выбранный файл; перетаскивание подсвечивает зону
  for (const drop of root.querySelectorAll("[data-drop]")) {
    const input = drop.querySelector("[data-pdf]");
    const name = drop.querySelector("[data-drop-name]");
    input.addEventListener("change", () => {
      drop.classList.toggle("drop--file", !!input.files[0]);
      if (input.files[0]) name.textContent = input.files[0].name;
    });
    for (const ev of ["dragenter", "dragover"]) drop.addEventListener(ev, () => drop.classList.add("drop--over"));
    for (const ev of ["dragleave", "drop"]) drop.addEventListener(ev, () => drop.classList.remove("drop--over"));
  }

  // загрузка заготовки: браузер читает число страниц и размеры, сервер проверяет и сохраняет
  for (const form of root.querySelectorAll("[data-upload]")) {
    const need = { patient: 2, doctor: 4 }[form.querySelector("[name=kind]").value];
    form.addEventListener("submit", async (e) => {
      e.preventDefault();
      const file = form.querySelector("[data-pdf]").files[0];
      if (!file) return;
      try {
        const pdf = await PDFDocument.load(await file.arrayBuffer());
        const sizes = pdf.getPages().map((p) => { const b = p.getMediaBox(); return [b.width / MM, b.height / MM]; });
        if (sizes.length !== need) {
          alert(`В заготовке ${sizes.length} стр., а нужно ${need}. Попросите типографию прислать файл с ${need} страницами по порядку.`);
          return;
        }
        form.querySelector("[data-meta]").value = JSON.stringify({ sizes });
        form.submit();
      } catch (err) {
        alert("Не получилось открыть PDF (" + err.message + "). Если файл защищён паролем — попросите типографию прислать без защиты.");
      }
    });
  }

  // предпросмотр: пробный PDF с кодами 1234 / 5678 и пунктиром мест — страницы картинками (pdf.js), листаются стрелками;
  // по умолчанию показана страница, где стоит первое место (там, что настраиваешь)
  const pdfjsReady = import(root.dataset.pdfjs).then((m) => {
    m.GlobalWorkerOptions.workerSrc = root.dataset.pdfjsWorker;
    return m;
  });
  for (const section of root.querySelectorAll("[data-layout][data-version]")) {
    const kind = section.dataset.layout;
    const form = section.querySelector("[data-slots-form]");
    const box = section.querySelector("[data-preview]");
    const canvas = box.querySelector("canvas");
    const label = box.querySelector("[data-page-label]");
    let doc;
    let pageNo = 0;
    let timer;
    let drawing = Promise.resolve();
    const layoutNow = () => ({ version: section.dataset.version, slots: readSlots(form) });
    const show = () => (drawing = drawing.then(async () => {
      const page = await doc.getPage(pageNo);
      const base = page.getViewport({ scale: 1 });
      const scale = (canvas.parentElement.clientWidth * devicePixelRatio) / base.width;
      const vp = page.getViewport({ scale });
      canvas.width = vp.width;
      canvas.height = vp.height;
      await page.render({ canvasContext: canvas.getContext("2d"), viewport: vp }).promise;
      label.textContent = `Стр. ${pageNo} из ${doc.numPages}`;
      box.querySelector("[data-page=prev]").disabled = pageNo <= 1;
      box.querySelector("[data-page=next]").disabled = pageNo >= doc.numPages;
    }));
    const render = async () => {
      try {
        const pdfjs = await pdfjsReady;
        const layout = layoutNow();
        const bytes = await buildPdf(layout, kind, [SAMPLE], { outline: true });
        doc = await pdfjs.getDocument({ data: bytes }).promise;
        if (!pageNo) pageNo = layout.slots[0]?.page ?? 1;
        pageNo = Math.min(pageNo, doc.numPages);
        box.classList.remove("preview--error");
        await show();
      } catch (err) {
        box.classList.add("preview--error");
        label.textContent = "Предпросмотр не получился: " + err.message;
      }
    };
    box.querySelector("[data-page=prev]").addEventListener("click", () => { pageNo--; show(); });
    box.querySelector("[data-page=next]").addEventListener("click", () => { pageNo++; show(); });
    // меняешь место на другой странице — предпросмотр переходит к ней
    form.addEventListener("change", (e) => {
      const row = e.target.closest("tr");
      const p = row && +row.querySelector('[data-slot="page"]').value;
      if (p) pageNo = p;
    });
    form.addEventListener("input", () => {
      clearTimeout(timer);
      timer = setTimeout(render, 500);
    });
    section.querySelector("[data-sample]").addEventListener("click", async () => {
      download(await buildPdf(layoutNow(), kind, [SAMPLE]), `${FILE_NAMES[kind]}_проба.pdf`);
    });
    render();
  }

  // сборка для типографии: по одному PDF на каждый макет, в нём подряд все комплекты диапазона
  const build = root.querySelector("[data-build]");
  build?.addEventListener("click", async () => {
    const status = root.querySelector("[data-build-status]");
    const from = +root.querySelector("[data-from]").value || 1;
    const to = +root.querySelector("[data-to]").value || from;
    const which = [...root.querySelectorAll("[data-which]:checked")].map((c) => c.value);
    if (!which.length) return;
    build.disabled = true;
    try {
      status.classList.remove("get__status--ok");
      status.textContent = "Собираю…";
      const data = await (await fetch(`${api}?kits=1&from=${Math.min(from, to)}&to=${Math.max(from, to)}`, { credentials: "same-origin" })).json();
      if (!data.kits.length) {
        status.textContent = "В этом диапазоне нет действующих комплектов.";
        return;
      }
      const range = `${data.kits[0].id}-${data.kits[data.kits.length - 1].id}`;
      for (const kind of which) {
        status.textContent = `Собираю: ${kind === "patient" ? "листовки" : "буклеты"} (${data.kits.length} шт.)…`;
        download(await buildPdf(data.layouts[kind], kind, data.kits), `${FILE_NAMES[kind]}.pdf`);
      }
      status.textContent = `Готово: ${data.kits.length} ${data.kits.length % 10 === 1 && data.kits.length % 100 !== 11 ? "комплект" : "комплектов"} (№ ${range.replace("-", "–")}). В каждом файле комплекты идут подряд, номер комплекта — мелко на вылете.`;
      status.classList.add("get__status--ok");
    } catch (err) {
      status.textContent = "Не получилось собрать: " + err.message;
    } finally {
      build.disabled = false;
    }
  });
})();
