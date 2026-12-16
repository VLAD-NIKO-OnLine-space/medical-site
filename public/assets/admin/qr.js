// QR-коды комплектов врачей («Врачи» и лист печати): рисует qrcode-generator (MIT) прямо в браузере.
// [data-qr="ссылка"] — куда нарисовать, [data-qr-save] внутри [data-qr-box] — скачать этот QR файлом SVG для типографии.
// Уровень коррекции M — визитка переживёт небольшие загибы и потёртости; рамка 4 модуля — по стандарту QR.
for (const box of document.querySelectorAll("[data-qr]")) {
  const qr = qrcode(0, "M");
  qr.addData(box.dataset.qr);
  qr.make();
  box.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 16, scalable: true });
}

document.addEventListener("click", (e) => {
  const btn = e.target.closest("[data-qr-save]");
  if (!btn) return;
  const box = btn.closest("[data-qr-box]").querySelector("[data-qr]");
  const a = document.createElement("a");
  a.href = URL.createObjectURL(new Blob([box.innerHTML], { type: "image/svg+xml" }));
  a.download = box.dataset.file;
  a.click();
  URL.revokeObjectURL(a.href);
});
