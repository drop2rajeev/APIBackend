import { useCallback, useEffect, useState } from 'react';

// Only the design.js icons this app uses (plus eye-off), drawn with the design's svg.i style.
const ICONS = {
    activity: '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>',
    alert: '<path d="M10.3 3.9L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><path d="M12 9v4M12 17h.01"/>',
    check: '<path d="M20 6L9 17l-5-5"/>',
    clock: '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
    edit: '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>',
    eye: '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8S1 12 1 12z"/><circle cx="12" cy="12" r="3"/>',
    eyeOff: '<path d="M17.9 17.9A10.8 10.8 0 0 1 12 20C5 20 1 12 1 12a19.8 19.8 0 0 1 5.1-5.9M9.9 4.2A10 10 0 0 1 12 4c7 0 11 8 11 8a19.9 19.9 0 0 1-2.2 3.2M14.1 14.1a3 3 0 1 1-4.2-4.2"/><path d="M1 1l22 22"/>',
    filter: '<path d="M22 3H2l8 9.5V19l4 2v-8.5z"/>',
    home: '<path d="M3 11l9-8 9 8"/><path d="M5 10v10h14V10"/>',
    lock: '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
    logout: '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/>',
    mail: '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 6l-10 7L2 6"/>',
    menu: '<path d="M3 6h18M3 12h18M3 18h18"/>',
    moon: '<path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/>',
    plus: '<path d="M12 5v14M5 12h14"/>',
    shield: '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
    tag: '<path d="M20.6 13.4l-7.2 7.2a2 2 0 0 1-2.8 0L2 12V2h10l8.6 8.6a2 2 0 0 1 0 2.8z"/><circle cx="7" cy="7" r="1.5"/>',
    sun: '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
    trash: '<path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6"/>',
    x: '<path d="M18 6L6 18M6 6l12 12"/>',
};

export function Icon({ name }) {
    return <svg className="i" viewBox="0 0 24 24" aria-hidden="true" dangerouslySetInnerHTML={{ __html: ICONS[name] }} />;
}

export function Alert({ type = 'bad', children }) {
    return children ? (
        <div className={`alert ${type}`} role={type === 'bad' ? 'alert' : 'status'}>
            <Icon name={type === 'ok' ? 'check' : 'alert'} />
            <div className="grow">{children}</div>
        </div>
    ) : null;
}

/** The design's .modal-back dialog: closes on Esc or a click on the backdrop. */
export function Modal({ id, onClose, children }) {
    useEffect(() => {
        const closeOnEscape = (event) => event.key === 'Escape' && onClose();
        document.addEventListener('keydown', closeOnEscape);

        return () => document.removeEventListener('keydown', closeOnEscape);
    }, [onClose]);

    return (
        <div className="modal-back" id={id} onClick={(event) => event.target === event.currentTarget && onClose()}>
            <div className="modal" role="dialog" aria-modal="true">{children}</div>
        </div>
    );
}

export function PasswordInput(props) {
    const [isVisible, setIsVisible] = useState(false);

    return (
        <div className="eye">
            <input {...props} type={isVisible ? 'text' : 'password'} />
            <button type="button" onClick={() => setIsVisible(!isVisible)} aria-label={isVisible ? 'Hide password' : 'Show password'} title={isVisible ? 'Hide password' : 'Show password'}>
                <Icon name={isVisible ? 'eyeOff' : 'eye'} />
            </button>
        </div>
    );
}

/** Light / dark, remembered per browser; main.jsx applies the first value before render. */
export function ThemeToggle({ style }) {
    const [theme, setTheme] = useState(document.documentElement.dataset.theme);

    function toggle() {
        const next = theme === 'dark' ? 'light' : 'dark';
        document.documentElement.dataset.theme = next;
        localStorage.setItem('theme', next);
        setTheme(next);
    }

    return (
        <button type="button" className="icon-btn" style={style} onClick={toggle} title="Light / dark" aria-label="Switch light / dark theme">
            <Icon name={theme === 'dark' ? 'sun' : 'moon'} />
        </button>
    );
}

export function AuthLayout({ title, subtitle, children }) {
    return (
        <div className="auth">
            <div className="auth-hero">
                <div className="brand"><div className="brand-mark">A</div>BizDesk Admin</div>
                <div>
                    <h1>The <span className="gradient-text">control centre</span> for every client, plan and job.</h1>
                    <p className="muted" style={{ maxWidth: 460, marginTop: 14 }}>Super admins only. Each admin verifies their email before signing in.</p>
                    <div className="row mt">
                        <span className="badge"><Icon name="shield" />Email verified admins</span>
                        <span className="badge"><Icon name="lock" />Locked after failed tries</span>
                        <span className="badge"><Icon name="clock" />Idle logout</span>
                    </div>
                </div>
                <div className="faint" style={{ fontSize: 12 }}>No registration. Admin accounts are created by the server team.</div>
            </div>
            <div className="auth-form">
                <ThemeToggle style={{ position: 'fixed', top: 16, right: 16 }} />
                <div className="box">
                    <h1>{title}</h1>
                    {subtitle && <p className="muted mt-s mb">{subtitle}</p>}
                    {children}
                </div>
            </div>
        </div>
    );
}

/** Waits the API set (429 Retry-After), per email, as { email: endsAtMs }; expired entries are dropped on every write. */
function readWaits(key) {
    try {
        return JSON.parse(localStorage.getItem(key)) ?? {};
    } catch {
        return {};
    }
}

/** Seconds left on this email's stored wait; 0 once it ended. */
function storedWait(key, email) {
    return Math.max(0, Math.ceil(((readWaits(key)[email] ?? 0) - Date.now()) / 1000));
}

/** A form's wait for the email typed now: the button stays blocked only for that email, across a refresh; the API still enforces it. */
export function useWait(name, email) {
    const key = `wait:${name}`;
    const currentEmail = String(email ?? '').trim().toLowerCase();
    const [secondsLeft, setSecondsLeft] = useState(() => storedWait(key, currentEmail));

    useEffect(() => {
        setSecondsLeft(storedWait(key, currentEmail));
    }, [key, currentEmail]);

    useEffect(() => {
        if (secondsLeft === 0) {
            return undefined;
        }
        const timer = setTimeout(() => setSecondsLeft(storedWait(key, currentEmail)), 1000);

        return () => clearTimeout(timer);
    }, [key, currentEmail, secondsLeft]);

    /** Start the wait for this email when the failure carries one; other failures change nothing. */
    const startFrom = useCallback((failure) => {
        if (failure?.retryAfter > 0) {
            const now = Date.now();
            const waits = Object.fromEntries(Object.entries(readWaits(key)).filter(([, endsAt]) => endsAt > now));
            localStorage.setItem(key, JSON.stringify({ ...waits, [currentEmail]: now + failure.retryAfter * 1000 }));
            setSecondsLeft(storedWait(key, currentEmail));
        }
    }, [key, currentEmail]);

    return [secondsLeft, startFrom];
}

/** Drops every stored wait; call it only after the API confirmed it cleared its limits. */
export function clearWaits() {
    Object.keys(localStorage).filter((key) => key.startsWith('wait:')).forEach((key) => localStorage.removeItem(key));
}

/** 25 → "0:25", 299 → "4:59". */
export function formatWait(seconds) {
    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}
