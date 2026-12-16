// вход: показать/скрыть пароль
const form = document.querySelector("[data-login-form]");

if (form) {
  const toggle = form.querySelector("[data-password-toggle]");
  const password = form.querySelector("#login-password");

  toggle.addEventListener("click", () => {
    const show = password.type === "password";
    password.type = show ? "text" : "password";
    toggle.setAttribute("aria-pressed", String(show));
    toggle.setAttribute("aria-label", show ? "Скрыть пароль" : "Показать пароль");
    password.focus();
  });

  // повторная отправка, пока сервер отвечает, не нужна
  form.addEventListener("submit", () => {
    form.querySelector("[type=submit]").disabled = true;
  });
}

// оплата: кнопка неактивна, пока не отмечены все согласия (сервер всё равно проверяет их сам)
const payForm = document.querySelector("[data-pay-form]");

if (payForm) {
  const submit = payForm.querySelector("[type=submit]");
  const checks = [...payForm.querySelectorAll("input[type=checkbox][required]")];
  const update = () => {
    submit.disabled = !checks.every((c) => c.checked);
  };
  checks.forEach((c) => c.addEventListener("change", update));
  update();
  payForm.addEventListener("submit", () => {
    submit.disabled = true;
  });
}

// промокод: 4 цифры — сразу показать сумму со скидкой (на кнопке и рядом с полем). Действует ли код, проверяет сервер при оплате
const promo = payForm?.querySelector("[data-promo]");

if (promo) {
  const price = +payForm.dataset.price;
  const discount = +payForm.dataset.discount;
  const total = payForm.querySelector("[data-promo-total]");
  const amount = payForm.querySelector("[data-pay-amount]");
  const rub = (n) => `${n.toLocaleString("ru-RU").replace(/\s/g, "\u00a0")}\u00a0₽`;
  const sync = () => {
    // сервер только что отклонил этот код (data-promo-bad) — скидку не обещаем, пока его не исправят
    const on = promo.value.replace(/\D/g, "").length === 4 && !promo.hasAttribute("data-promo-bad");
    total.hidden = !on;
    amount.textContent = rub(on ? price - discount : price);
  };
  promo.addEventListener("input", () => {
    promo.removeAttribute("data-promo-bad");
    promo.removeAttribute("aria-invalid");
    sync();
  });
  sync();
}
