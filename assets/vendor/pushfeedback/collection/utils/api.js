export class WidgetApiError extends Error {
  constructor(status, message) {
    super(message);
    this.status = status;
    this.name = 'WidgetApiError';
  }
}
function projectUrl(project) {
  return `https://app.pushfeedback.com/api/v2/projects/${encodeURIComponent(project)}/`;
}
function headers(apiKey) {
  return apiKey ? { Authorization: `Api-Key ${apiKey}` } : {};
}
async function responseError(response) {
  const text = await response.text();
  let message = text || `Request failed (${response.status}).`;
  try {
    const data = JSON.parse(text);
    if (typeof data.error === 'string') {
      message = data.error;
    }
    else if (data && typeof data === 'object') {
      const fields = Object.entries(data)
        .filter(([, errors]) => Array.isArray(errors))
        .map(([field, errors]) => `${field}: ${errors.join(' ')}`);
      if (fields.length)
        message = fields.join(' ');
    }
  }
  catch (_a) {
    // Proxies may return plain text or HTML instead of the API's JSON errors.
  }
  return new WidgetApiError(response.status, message);
}
const pendingConfigurations = new Map();
export function getProjectConfiguration(project, apiKey) {
  // Buttons and their modals may load together. Share only in-flight reads,
  // scoped to the same project and credential; subsequent reads stay fresh.
  const key = JSON.stringify([project, apiKey]);
  const pending = pendingConfigurations.get(key);
  if (pending)
    return pending;
  const request = fetchProjectConfiguration(project, apiKey);
  pendingConfigurations.set(key, request);
  const clear = () => pendingConfigurations.delete(key);
  request.then(clear, clear);
  return request;
}
async function fetchProjectConfiguration(project, apiKey) {
  var _a, _b, _c, _d, _e;
  const response = await fetch(projectUrl(project), { headers: headers(apiKey) });
  if (!response.ok)
    throw await responseError(response);
  const data = await response.json();
  // Anonymous responses use ProjectConfig; keyed responses use Project with
  // nested reCAPTCHA settings. Both include the same capability list.
  return {
    whitelabel: data.whitelabel === true,
    recaptchaEnabled: ((_b = (_a = data.recaptcha) === null || _a === void 0 ? void 0 : _a.enabled) !== null && _b !== void 0 ? _b : data.recaptcha_enabled) === true,
    recaptchaSiteKey: (_e = (_d = (_c = data.recaptcha) === null || _c === void 0 ? void 0 : _c.site_key) !== null && _d !== void 0 ? _d : data.recaptcha_site_key) !== null && _e !== void 0 ? _e : null,
    feedbackEventsEnabled: Array.isArray(data.features) && data.features.includes('feedback_events'),
  };
}
export async function submitFeedback(feedback, apiKey) {
  let rating = feedback.rating;
  if (feedback.ratingMode === 'thumbs') {
    // Keep public rating="1" (like) / rating="0" (dislike) and the modal's
    // historical internal dislike value 5. Only the HTTP values change.
    if (rating === 1)
      rating = 5;
    else if (rating === 0 || rating === 5)
      rating = 0;
  }
  const body = Object.assign(Object.assign({ url: feedback.url, message: feedback.message, rating, rating_mode: feedback.ratingMode, session: feedback.session, metadata: feedback.metadata, email: feedback.email }, (feedback.screenshot && { screenshot: feedback.screenshot })), (feedback.recaptchaToken && { recaptcha_token: feedback.recaptchaToken }));
  const response = await fetch(projectUrl(feedback.project) + 'feedback/', {
    method: 'POST',
    headers: Object.assign({ 'Content-Type': 'application/json' }, headers(apiKey)),
    body: JSON.stringify(body),
  });
  if (response.status !== 201)
    throw await responseError(response);
  const created = await response.json();
  if (typeof (created === null || created === void 0 ? void 0 : created.slug) !== 'string' || !created.slug) {
    throw new Error('The API returned an invalid feedback response.');
  }
  // Preserve feedbackSent's existing shape and widget rating values. The v2
  // response is an object, and its slug replaces the former string response.
  return Object.assign(Object.assign({}, feedback), { id: created.slug });
}
export function feedbackError(error) {
  return {
    status: error instanceof WidgetApiError ? error.status : 500,
    message: error instanceof WidgetApiError ? error.message : error,
  };
}
