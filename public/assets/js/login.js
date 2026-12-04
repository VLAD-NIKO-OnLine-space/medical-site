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
