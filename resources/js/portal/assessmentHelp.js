import { appUrl, request } from './api.js';
import { signOutPending } from './sessionAccess.js';

const active = new Map();
let channel;
const user = () => window.AQUADISSECT_BOOTSTRAP?.user;
export const scoredHelpActive = () => active.size > 0;

export function helpRequest(path, options = {}) {
  const actor = user();
  if (!actor || signOutPending()) return Promise.reject(new Error('Sign in to open help.'));
  return request(path, { ...options, headers: { 'X-Aqua-Workspace': actor.id + '|' + actor.role } });
}

function announce() {
  window.dispatchEvent(new Event('aquadissect-help-mode'));
  channel?.postMessage('refresh');
}

function release(token, unloading = false) {
  if (!token || signOutPending()) return;
  const path = '/api/help/assessments/' + token;
  if (unloading) {
    void fetch(appUrl(path), { method: 'DELETE', credentials: 'same-origin', keepalive: true,
      headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' } }).catch(() => {});
  } else void helpRequest(path, { method: 'DELETE' }).then(announce, () => {});
}

export function stopScoredHelp(key, unloading = false) {
  const item = active.get(key);
  if (!item) return;
  active.delete(key);
  release(item.token, unloading);
  announce();
}

async function maintain(key, item) {
  if (item.pending || !navigator.onLine || signOutPending()) return;
  item.pending = true;
  try {
    if (item.token) await helpRequest('/api/help/assessments/' + item.token, { method: 'PUT' });
    else {
      const { token } = await helpRequest('/api/help/assessments', { method: 'POST' });
      if (active.get(key) !== item) { release(token); return; }
      item.token = token;
      announce();
    }
  } catch (error) {
    if (error.status === 410 && active.get(key) === item) {
      item.token = null;
      queueMicrotask(() => maintain(key, item));
    }
  } finally { item.pending = false; }
}

function start(key, token = null) {
  if (active.has(key) || !user() || signOutPending()) return;
  const item = { token, pending: false };
  active.set(key, item);
  announce();
  if (!token) void maintain(key, item);
}

export function guardPairedHelp(token, signal) {
  if (!token) return;
  if (signal.aborted) { release(token); return; }
  start(token, token);
  signal.addEventListener('abort', () => stopScoredHelp(token), { once: true });
}

export function setupScoredHelp() {
  if (!user() || signOutPending()) return;
  if ('BroadcastChannel' in window) {
    channel = new BroadcastChannel('aquadissect-help-' + user().id);
    channel.onmessage = () => window.dispatchEvent(new Event('aquadissect-help-mode'));
  }
  function inspect() {
    const showing = selector => {
      const node = document.querySelector(selector);
      return node && !node.closest('[hidden]');
    };
    for (const [key, selector] of [['lesson', '#quiz'], ['safety', '[data-scored-tool-activity="true"]']]) {
      if (showing(selector)) start(key);
      else stopScoredHelp(key);
    }
  }
  const observer = new MutationObserver(inspect);
  observer.observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ['hidden', 'data-scored-tool-activity'] });
  const renew = () => { inspect(); active.forEach((item, key) => { void maintain(key, item); }); };
  const timer = setInterval(renew, 60000);
  window.addEventListener('online', renew);
  window.addEventListener('focus', renew);
  window.addEventListener('pagehide', () => {
    observer.disconnect();
    clearInterval(timer);
    for (const key of active.keys()) stopScoredHelp(key, true);
    channel?.close();
  }, { once: true });
  inspect();
}
