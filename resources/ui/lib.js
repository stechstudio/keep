// The token arrives after # in the address, where browsers never send it to a server.
// Take it out of the address bar, and keep it for this tab so that reloading works.
const arrived = location.hash.slice(1);

if (arrived) {
  sessionStorage.setItem('token', arrived);
  history.replaceState(null, '', '/');
}

// Pasting a new address into this tab only changes the part after #, which doesn't load the page again.
addEventListener('hashchange', () => location.reload());

const token = sessionStorage.getItem('token') ?? '';

/** A request that Keep refused, with the reason in plain words. */
export class Refusal extends Error {
  constructor(status, { message, reason }) {
    super(message);
    this.status = status;
    this.reason = reason;
  }
}

async function reach(request) {
  try {
    return await request();
  } catch {
    throw new Refusal(0, { message: 'Keep has stopped. Run keep ui again, and open the new address.', reason: 'stopped' });
  }
}

/**
 * After Keep stops, another program can get the same port. So before this page sends the token or a
 * value, whoever answers has to prove that it already knows the token.
 */
async function isSameKeep() {
  const nonce = crypto.randomUUID();
  const response = await fetch('/hello', { headers: { 'X-Keep-Nonce': nonce } });
  const bytes = (text) => new TextEncoder().encode(text);
  const key = await crypto.subtle.importKey('raw', bytes(token), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
  const proof = new Uint8Array(await crypto.subtle.sign('HMAC', key, bytes(`keep-ui:${nonce}`)));

  return await response.text() === Array.from(proof, (byte) => byte.toString(16).padStart(2, '0')).join('');
}

/** Asks Keep to do something. */
export async function ask(action, fields = {}) {
  if (token === '' || !await reach(isSameKeep)) {
    throw new Refusal(401, { message: 'This page no longer has access. Open the address in your terminal again.', reason: 'token' });
  }

  const [response, answer] = await reach(async () => {
    const response = await fetch(`/api/${action}`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Keep-Token': token },
      body: JSON.stringify(fields),
    });

    return [response, await response.json()];
  });

  if (!response.ok) {
    throw new Refusal(response.status, answer);
  }

  return answer;
}

/**
 * Makes an element. Text always goes in as text, never as HTML.
 *
 * h('button', { class: 'button', onclick: save }, 'Save')
 */
export function h(tag, attributes = {}, ...children) {
  const element = document.createElement(tag);

  for (const [name, value] of Object.entries(attributes)) {
    if (name.startsWith('on')) {
      element.addEventListener(name.slice(2), value);
    } else if (name in element && typeof value !== 'string') {
      element[name] = value;
    } else if (value !== null && value !== undefined && value !== false) {
      element.setAttribute(name, value === true ? '' : value);
    }
  }

  element.append(...children.flat().filter((child) => child !== null && child !== undefined && child !== false));

  return element;
}

export function icon(name) {
  const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
  const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');

  svg.setAttribute('class', 'icon');
  svg.setAttribute('aria-hidden', 'true');
  use.setAttribute('href', `#${name}`);
  svg.append(use);

  return svg;
}

/** Joins names the way a sentence does. */
export const list = new Intl.ListFormat('en');

const relative = new Intl.RelativeTimeFormat('en', { numeric: 'auto' });
const absolute = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });

/** A date the way people say it, with the exact one on hover. */
export function when(iso) {
  const date = new Date(iso);
  const seconds = (date - Date.now()) / 1000;
  const [unit, size] = [
    ['year', 31536000], ['month', 2592000], ['week', 604800], ['day', 86400], ['hour', 3600], ['minute', 60],
  ].find(([, size]) => Math.abs(seconds) >= size) ?? [null, 1];

  const words = unit ? relative.format(Math.round(seconds / size), unit) : 'just now';

  return h('time', { datetime: iso, title: absolute.format(date) }, words[0].toUpperCase() + words.slice(1));
}

let toastTimer;

/** Says what happened. A message with something to do stays until it is closed. */
export function toast(message, { note = null, stay = false, failed = false } = {}) {
  clearToast();
  document.getElementById('toast').append(h('div', { class: 'toast-body' },
    icon(failed ? 'exclamation-circle' : 'check'),
    h('div', {}, h('p', {}, message), note && h('p', { class: 'quiet' }, note)),
    h('button', { type: 'button', class: 'button icon-only small ghost', 'aria-label': 'Close message', onclick: clearToast }, icon('x-mark')),
  ));

  if (!stay) {
    toastTimer = setTimeout(clearToast, 6000);
  }
}

export function clearToast() {
  clearTimeout(toastTimer);
  document.getElementById('toast').replaceChildren();
}
