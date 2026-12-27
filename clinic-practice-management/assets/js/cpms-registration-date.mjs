// Load the shared calendar when the verified registration details become visible.
export async function attach(input) {
  if (!input || input.dataset.cpmsJalaliEnhanced === '1') return;
  if (!document.querySelector('link[href*="/cpms-jalali-date.css"]')) {
    const style = document.createElement('link');
    style.rel = 'stylesheet';
    style.href = new URL('../css/cpms-jalali-date.css', import.meta.url).href;
    document.head.appendChild(style);
  }
  if (!window.CpmsJalali) await import('./cpms-jalali-date.js');
  input.parentNode.classList.add('cpms-registration-calendar');
  window.CpmsJalali.enhanceField(input);
  input.hidden = true;
  const label = input.labels && input.labels[0];
  const entry = input.parentNode.querySelector('.cpms-jalali-entry');
  if (label && entry) label.htmlFor = entry.id;
}
