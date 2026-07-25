// Tags allowed in the rich-text props (privacy policy, reCAPTCHA notice,
// footer). These only ever need links and light inline emphasis.
const ALLOWED_TAGS = new Set([
  'A',
  'B',
  'BR',
  'CODE',
  'EM',
  'I',
  'P',
  'SMALL',
  'SPAN',
  'STRONG',
  'U',
]);
// No `class`: an injected class name cannot reach the host page's CSS (this
// renders inside a shadow root), but it could match the widget's own internal
// styles. The default prop values do not use classes, so dropping it is free.
const ALLOWED_ATTRS = new Set(['href', 'target', 'rel', 'title']);
// Schemes permitted in href. Anything else, notably javascript:, is dropped.
const SAFE_URL = /^(https?:|mailto:|tel:|#|\/|\.\/|\.\.\/)/i;
/**
 * Removes anything that can execute from a fragment: script and style
 * elements, event-handler attributes, javascript: URLs, and any tag not on the
 * allowlist. Text inside a disallowed tag is kept, so stripping a wrapper does
 * not silently delete the words inside it.
 */
function scrub(root) {
  const elements = Array.from(root.querySelectorAll('*'));
  for (const el of elements) {
    // The node may already have been removed along with an ancestor
    if (!root.contains(el)) {
      continue;
    }
    const tag = el.tagName.toUpperCase();
    if (tag === 'SCRIPT' || tag === 'STYLE' || tag === 'IFRAME' || tag === 'OBJECT') {
      el.remove();
      continue;
    }
    if (!ALLOWED_TAGS.has(tag)) {
      // Unwrap: keep the text, drop the element
      el.replaceWith(...Array.from(el.childNodes));
      continue;
    }
    for (const attr of Array.from(el.attributes)) {
      const name = attr.name.toLowerCase();
      if (name.startsWith('on') || !ALLOWED_ATTRS.has(name)) {
        el.removeAttribute(attr.name);
        continue;
      }
      if (name === 'href' && !SAFE_URL.test(attr.value.trim())) {
        el.removeAttribute(attr.name);
      }
    }
    // Links opening a new tab must not hand the opener over
    if (tag === 'A' && el.getAttribute('target') === '_blank') {
      el.setAttribute('rel', 'noopener noreferrer');
    }
  }
}
/**
 * Sanitizes a fragment of HTML for use with innerHTML.
 *
 * Prefers the browser's native Element.setHTML() where available, which parses
 * without executing. Otherwise parses in an inert document (no scripts run, no
 * images or other subresources are fetched) and scrubs the result.
 */
export function sanitizeHtml(html) {
  if (!html) {
    return '';
  }
  const template = document.createElement('template');
  // Native sanitizer, when the browser has it
  const withSetHtml = template;
  if (typeof withSetHtml.setHTML === 'function') {
    try {
      withSetHtml.setHTML(html);
      scrub(template.content);
      return template.innerHTML;
    }
    catch (_a) {
      // Fall through to the manual path
    }
  }
  // Inert parsing: content inside <template> is not rendered, so scripts do not
  // run and no subresource requests are made while we clean it up.
  template.innerHTML = html;
  scrub(template.content);
  return template.innerHTML;
}
