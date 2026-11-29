const banner = document.querySelector("[data-cookie-banner]");
const key = "bestoncolog_cookie_consent";
const cookiePrefix = key + "=";

function isChoice(value) {
  return value === "accepted" || value === "necessary";
}

function savedChoice() {
  try {
    const choice = localStorage.getItem(key);
    if (isChoice(choice)) return choice;
  } catch {
    // Некоторые настройки браузера блокируют localStorage.
  }

  try {
    const cookie = document.cookie.split("; ").find(item => item.startsWith(cookiePrefix));
    const choice = cookie?.slice(cookiePrefix.length);
    return isChoice(choice) ? choice : null;
  } catch {
    return null;
  }
}

function saveChoice(choice) {
  try {
    localStorage.setItem(key, choice);
  } catch {
    const secure = location.protocol === "https:" ? "; Secure" : "";
    document.cookie = cookiePrefix + choice + "; Path=/; Max-Age=31536000; SameSite=Lax" + secure;
  }
}

let selected;
function updateBanner() {
  const choice = selected ?? savedChoice();
  banner.hidden = isChoice(choice);
  if (choice === "accepted") document.dispatchEvent(new Event("analytics-consent"));
}

banner.addEventListener("click", event => {
  const choice = event.target.closest("[data-cookie-choice]")?.dataset.cookieChoice;
  if (!isChoice(choice)) return;

  selected = choice;
  try {
    saveChoice(choice);
  } catch {
    // Текущая страница запомнит выбор, даже если браузер запретил оба хранилища.
  }
  updateBanner();
});

window.addEventListener("pageshow", updateBanner);
window.addEventListener("storage", event => {
  if (event.key === key || event.key === null) updateBanner();
});
updateBanner();
