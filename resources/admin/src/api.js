// Admin API client: fetch + bearer tokens in localStorage, one shared in-flight refresh on a 401.
export const API_BASE = (import.meta.env.VITE_API_URL || 'http://localhost:8000/api').replace(/\/+$/, '');

const SESSION_KEY = 'admin_session';
const DEVICE_KEY = 'device_id';
const listeners = new Set();
let session = readSession();
let refreshing = null;
// GETs in flight by path + token: a second caller (StrictMode's dev re-run, two components) shares the first request.
const pendingGets = new Map();

export class ApiError extends Error {
    constructor(message, status, errors = null, retryAfter = 0) {
        super(message);
        this.status = status;
        this.errors = errors;
        this.retryAfter = retryAfter;
    }
}

function readSession() {
    try {
        const stored = JSON.parse(localStorage.getItem(SESSION_KEY));

        return stored?.access_token && stored?.refresh_token ? stored : null;
    } catch {
        return null;
    }
}

export function getSession() {
    return session;
}

export function subscribe(listener) {
    listeners.add(listener);

    return () => listeners.delete(listener);
}

/** Store a sign-in / refresh answer's token pair; null signs out this browser. */
export function setSession(data) {
    session = data ? { access_token: data.access_token, refresh_token: data.refresh_token } : null;
    session ? localStorage.setItem(SESSION_KEY, JSON.stringify(session)) : localStorage.removeItem(SESSION_KEY);
    listeners.forEach((listener) => listener());
}

// Another tab signed in, refreshed or signed out.
window.addEventListener('storage', (event) => {
    if (event.key === SESSION_KEY) {
        session = readSession();
        listeners.forEach((listener) => listener());
    }
});

/** One id per browser, so a new sign-in here replaces this browser's old token rows. */
function deviceId() {
    let id = localStorage.getItem(DEVICE_KEY);
    if (!id) {
        // randomUUID needs a secure context; getRandomValues works on plain http too.
        id = crypto.randomUUID?.() ?? Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('');
        localStorage.setItem(DEVICE_KEY, id);
    }

    return id;
}

/** Device fields every sign-in sends; the token row shows them as the device. */
export function device() {
    const ua = navigator.userAgent;
    const browser = /Edg\//.test(ua) ? 'Edge' : /OPR\//.test(ua) ? 'Opera' : /Firefox\//.test(ua) ? 'Firefox' : /Chrome\//.test(ua) ? 'Chrome' : /Safari\//.test(ua) ? 'Safari' : 'Browser';
    const os = /Windows/.test(ua) ? 'Windows' : /Android/.test(ua) ? 'Android' : /iPhone|iPad/.test(ua) ? 'iOS' : /Mac OS/.test(ua) ? 'macOS' : /Linux/.test(ua) ? 'Linux' : 'unknown OS';

    return { device_id: deviceId(), device_type: 'web', device_name: `${browser} on ${os}` };
}

/** One request without session handling; a path is relative to API_BASE, a full URL is used as-is; one network call per GET at a time. */
export function api(path, options = {}) {
    if ((options.method ?? 'GET') !== 'GET') {
        return send(path, options);
    }
    const key = `${options.token ?? ''} ${path}`;
    if (!pendingGets.has(key)) {
        pendingGets.set(key, send(path, options).finally(() => pendingGets.delete(key)));
    }

    return pendingGets.get(key);
}

async function send(path, { method = 'GET', body, token } = {}) {
    const headers = { Accept: 'application/json' };
    if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
    }
    if (token) {
        headers.Authorization = `Bearer ${token}`;
    }

    let response;
    try {
        response = await fetch(path.startsWith('http') ? path : API_BASE + path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) });
    } catch {
        throw new ApiError('Could not reach the server. Check your connection and try again.', 0);
    }

    const json = await response.json().catch(() => null);
    if (!response.ok) {
        // The API writes every message and decides every wait; Retry-After only drives the button countdown.
        const retryAfter = Number(response.headers.get('Retry-After'));

        throw new ApiError(json?.message || 'Something went wrong. Please try again.', response.status, json?.errors ?? null, response.status === 429 && retryAfter > 0 ? retryAfter : 0);
    }

    return json;
}

/** Swap the token pair once, however many requests hit a 401 together. */
function refreshSession() {
    refreshing ??= (async () => {
        const usedToken = session?.refresh_token;
        try {
            const json = await api('/v1/admin/auth/refresh', { method: 'POST', token: usedToken });
            setSession(json.data);
        } catch (error) {
            // Another tab may have refreshed first: its new pair is already in storage.
            const stored = readSession();
            if (stored && stored.refresh_token !== usedToken) {
                session = stored;

                return;
            }
            // A network blip, rate limit or server error keeps the session for the next try.
            if (error.status >= 400 && error.status < 500 && error.status !== 429) {
                setSession(null);
            }

            throw error;
        }
    })().finally(() => {
        refreshing = null;
    });

    return refreshing;
}

/** A signed-in request: on a 401 it refreshes once and retries; a failed refresh signs out (the guard then shows /login). */
export async function authApi(path, options = {}) {
    const token = session?.access_token;
    if (!token) {
        throw new ApiError('Please sign in.', 401);
    }

    try {
        return await api(path, { ...options, token });
    } catch (error) {
        if (error.status !== 401) {
            throw error;
        }
    }

    if (session?.access_token === token) {
        await refreshSession();
    }
    if (!session) {
        throw new ApiError('Your session has ended. Please sign in again.', 401);
    }

    try {
        return await api(path, { ...options, token: session.access_token });
    } catch (error) {
        if (error.status === 401) {
            setSession(null);
        }

        throw error;
    }
}

/** Ends the session on the server (this device or all), then here whatever the answer. */
export async function signOut(everywhere = false) {
    try {
        await authApi(everywhere ? '/v1/admin/auth/logout-all' : '/v1/admin/auth/logout', { method: 'POST' });
    } finally {
        setSession(null);
    }
}

/** The normalised URL when it is our own signed verify endpoint under path, else null: the page never fetches a URL someone else put in the link. */
export function ownApiUrl(url, path) {
    try {
        const href = new URL(url).href;

        return href.startsWith(API_BASE + path) ? href : null;
    } catch {
        return null;
    }
}

export const socialStateKey = (provider) => `admin_social_state:${provider}`;
