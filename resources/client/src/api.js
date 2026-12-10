import { onUnmounted, ref, shallowRef, watch } from 'vue';

// Client API: fetch + bearer tokens in localStorage, one shared in-flight refresh on a 401.
export const API_BASE = (import.meta.env.VITE_API_URL || 'http://localhost:8000/api').replace(/\/+$/, '');

const SESSION_KEY = 'client_session';
const DEVICE_KEY = 'device_id';

/** The page a signed-out visitor asked for, opened after sign-in. */
export const AFTER_SIGN_IN_KEY = 'after_sign_in';
let refreshing = null;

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

/** The token pair of this browser; null when signed out. */
export const session = shallowRef(readSession());

/** Store a sign-in / refresh answer's token pair; null signs out this browser. */
export function setSession(data) {
    session.value = data
        ? { access_token: data.access_token, refresh_token: data.refresh_token, client_id: data.client_id ?? null }
        : null;
    session.value ? localStorage.setItem(SESSION_KEY, JSON.stringify(session.value)) : localStorage.removeItem(SESSION_KEY);
}

// Another tab signed in, refreshed or signed out.
window.addEventListener('storage', (event) => {
    if (event.key !== SESSION_KEY) {
        return;
    }

    const previousClientId = session.value?.client_id ?? null;
    session.value = readSession();

    // Another tab opened a different workplace: this tab reloads so it never shows the old account's data.
    if (session.value && (session.value.client_id ?? null) !== previousClientId) {
        window.location.reload();
    }
});

/** One id per browser, so a new sign-in here replaces this browser's old token rows. */
function deviceId() {
    let id = localStorage.getItem(DEVICE_KEY);
    if (!id) {
        // randomUUID needs a secure context; getRandomValues works on plain http too.
        const randomHex = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('');
        id = crypto.randomUUID?.() ?? randomHex();
        localStorage.setItem(DEVICE_KEY, id);
    }

    return id;
}

/** Device fields every sign-in sends; the token row shows them as the device. */
export function device() {
    const ua = navigator.userAgent;
    // First match wins: Edge and Opera also say "Chrome", Chrome also says "Safari".
    const firstMatch = (patterns, fallback) => patterns.find(([pattern]) => pattern.test(ua))?.[1] ?? fallback;

    const browser = firstMatch([
        [/Edg\//, 'Edge'],
        [/OPR\//, 'Opera'],
        [/Firefox\//, 'Firefox'],
        [/Chrome\//, 'Chrome'],
        [/Safari\//, 'Safari'],
    ], 'Browser');

    const os = firstMatch([
        [/Windows/, 'Windows'],
        [/Android/, 'Android'],
        [/iPhone|iPad/, 'iOS'],
        [/Mac OS/, 'macOS'],
        [/Linux/, 'Linux'],
    ], 'unknown OS');

    return { device_id: deviceId(), device_type: 'web', device_name: `${browser} on ${os}` };
}

/** One request without session handling; a path is relative to API_BASE, a full URL is used as-is; a FormData body goes as multipart; asBlob returns a file. */
export async function api(path, { method = 'GET', body, token, asBlob = false } = {}) {
    const headers = { Accept: 'application/json' };
    const isFormData = body instanceof FormData;
    // The browser sets the multipart boundary itself, so a FormData body gets no Content-Type here.
    if (body !== undefined && !isFormData) {
        headers['Content-Type'] = 'application/json';
    }
    if (token) {
        headers.Authorization = `Bearer ${token}`;
    }

    let response;
    try {
        const url = path.startsWith('http') ? path : API_BASE + path;
        const payload = body === undefined || isFormData ? body : JSON.stringify(body);

        response = await fetch(url, { method, headers, body: payload });
    } catch {
        throw new ApiError('Could not reach the server. Check your connection and try again.', 0);
    }

    if (asBlob && response.ok) {
        return response.blob();
    }

    const json = await response.json().catch(() => null);
    if (!response.ok) {
        // The API writes every message and decides every wait; Retry-After only drives the button countdown.
        const retryAfter = Number(response.headers.get('Retry-After'));

        const waitSeconds = response.status === 429 && retryAfter > 0 ? retryAfter : 0;

        throw new ApiError(
            json?.message || 'Something went wrong. Please try again.',
            response.status,
            json?.errors ?? null,
            waitSeconds,
        );
    }

    return json;
}

/** Waits the API set (429 Retry-After), per email, as { email: endsAtMs }; expired entries are dropped on every write. */
function readWaits(key) {
    try {
        return JSON.parse(localStorage.getItem(key)) ?? {};
    } catch {
        return {};
    }
}

/** A form's wait for the email typed now: the button stays blocked only for that email, across a refresh; the API still enforces it. */
export function useWait(name, email) {
    const key = `wait:${name}`;
    const secondsLeft = ref(0);
    const currentEmail = () => String(email() ?? '').trim().toLowerCase();
    let timer = null;

    const tick = () => {
        secondsLeft.value = Math.max(0, Math.ceil(((readWaits(key)[currentEmail()] ?? 0) - Date.now()) / 1000));
        if (secondsLeft.value === 0) {
            clearInterval(timer);
            timer = null;
        } else {
            timer ??= setInterval(tick, 1000);
        }
    };

    /** Start the wait for this email when the failure carries one; other failures change nothing. */
    const startFrom = (failure) => {
        if (failure?.retryAfter > 0) {
            const now = Date.now();
            const waits = Object.fromEntries(Object.entries(readWaits(key)).filter(([, endsAt]) => endsAt > now));
            localStorage.setItem(key, JSON.stringify({ ...waits, [currentEmail()]: now + failure.retryAfter * 1000 }));
            tick();
        }
    };

    watch(email, tick, { immediate: true });
    onUnmounted(() => clearInterval(timer));

    return { secondsLeft, startFrom };
}

/** Drops every stored wait; call it only after the API confirmed it cleared its limits. */
export function clearWaits() {
    Object.keys(localStorage).filter((key) => key.startsWith('wait:')).forEach((key) => localStorage.removeItem(key));
}

/** 25 → "0:25", 299 → "4:59". */
export function formatWait(seconds) {
    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}

/** Swap the token pair once, however many requests hit a 401 together. */
function refreshSession() {
    refreshing ??= (async () => {
        const usedToken = session.value?.refresh_token;
        try {
            const json = await api('/v1/auth/refresh', { method: 'POST', token: usedToken });
            setSession(json.data);
        } catch (error) {
            // Another tab may have refreshed first: its new pair is already in storage.
            const stored = readSession();
            if (stored && stored.refresh_token !== usedToken) {
                session.value = stored;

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

/** A signed-in request: on a 401 it refreshes once and retries; a failed refresh signs out (App.vue then shows /login). */
export async function authApi(path, options = {}) {
    const token = session.value?.access_token;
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

    if (session.value?.access_token === token) {
        await refreshSession();
    }
    if (!session.value) {
        throw new ApiError('Your session has ended. Please sign in again.', 401);
    }

    try {
        return await api(path, { ...options, token: session.value.access_token });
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
        await authApi(everywhere ? '/v1/auth/logout-all' : '/v1/auth/logout', { method: 'POST' });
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

export const socialStateKey = (provider) => `client_social_state:${provider}`;
