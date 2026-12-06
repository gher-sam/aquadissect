import { signOutPending } from './sessionAccess.js';

const csrfToken = globalThis.document?.querySelector('meta[name="csrf-token"]')?.content || '';
const baseUrl = String(globalThis.window?.AQUADISSECT_BASE_URL || '').replace(/\/$/, '');

export function appUrl(path = '') {
  const normalizedPath = path === '' || path.startsWith('/') ? path : `/${path}`;

  return `${baseUrl}${normalizedPath}` || '/';
}

export function workspaceHeaders() {
  const actor = globalThis.window?.AQUADISSECT_BOOTSTRAP?.user;
  return actor ? { 'X-Aqua-Workspace': actor.id + '|' + actor.role } : {};
}

export async function request(path, { method = 'GET', body, signal, headers = {} } = {}) {
  if (path !== '/api/logout' && signOutPending()) {
    throw Object.assign(new Error('Reconnect to finish signing out, then sign in again.'), { status: 401 });
  }
  const isFormData = body instanceof FormData;
  const response = await fetch(appUrl(path), {
    method,
    signal,
    credentials: 'same-origin',
    cache: 'no-store',
    headers: {
      Accept: 'application/json',
      ...(isFormData ? {} : { 'Content-Type': 'application/json' }),
      'X-CSRF-TOKEN': csrfToken,
      ...(path.startsWith('/api/teaching-modules') ? workspaceHeaders() : {}),
      ...headers,
    },
    body: body === undefined ? undefined : (isFormData ? body : JSON.stringify(body)),
  });
  const data = await response.json().catch(() => ({}));

  if (!response.ok) {
    if ([401, 419].includes(response.status) || (response.status === 403 && data.passwordChangeRequired)) {
      window.dispatchEvent(new CustomEvent('aquadissect-authorization-lost'));
    }
    if (response.status === 403 && data.passwordChangeRequired) {
      window.location.assign(data.passwordChangeUrl || appUrl('/change-password'));
    }
    if ([401, 419].includes(response.status) && window.AQUADISSECT_BOOTSTRAP?.user) {
      window.location.assign(appUrl('/login'));
    }
    const validationMessage = Object.values(data.errors || {}).flat()[0];
    throw Object.assign(new Error(validationMessage || data.message || 'The request could not be completed.'), { status: response.status });
  }

  return data;
}
