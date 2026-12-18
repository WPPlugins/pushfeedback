export function loadRecaptchaScript(siteKey) {
  if (!siteKey ||
    window['grecaptcha'] ||
    document.querySelector('script[src*="google.com/recaptcha"]')) {
    return;
  }
  const script = document.createElement('script');
  script.src = `https://www.google.com/recaptcha/api.js?render=${encodeURIComponent(siteKey)}`;
  script.async = true;
  script.defer = true;
  document.head.appendChild(script);
}
export async function getRecaptchaToken(siteKey) {
  if (!siteKey)
    return null;
  try {
    let attempts = 0;
    while (!window['grecaptcha'] && attempts < 50) {
      await new Promise((resolve) => setTimeout(resolve, 100));
      attempts++;
    }
    if (!window['grecaptcha'])
      return null;
    return await new Promise((resolve, reject) => {
      window['grecaptcha'].ready(async () => {
        try {
          resolve(await window['grecaptcha'].execute(siteKey, { action: 'submit_feedback' }));
        }
        catch (error) {
          reject(error);
        }
      });
    });
  }
  catch (_a) {
    return null;
  }
}
