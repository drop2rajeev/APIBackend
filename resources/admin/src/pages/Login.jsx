import { useEffect, useState } from 'react';
import { Link, useLocation } from 'react-router';
import { api, device, setSession, socialStateKey } from '../api.js';
import { Alert, AuthLayout, PasswordInput, formatWait, useWait } from '../components.jsx';

const SOCIAL = {
    google: ['Continue with Google', <svg key="g" width="18" height="18" viewBox="0 0 48 48" aria-hidden="true"><path fill="#FFC107" d="M43.6 20.5H42V20H24v8h11.3C33.7 32.7 29.2 36 24 36c-6.6 0-12-5.4-12-12s5.4-12 12-12c3.1 0 5.8 1.2 7.9 3.1l5.7-5.7C34 6.1 29.3 4 24 4 12.9 4 4 12.9 4 24s8.9 20 20 20 20-8.9 20-20c0-1.3-.1-2.4-.4-3.5z" /><path fill="#FF3D00" d="m6.3 14.7 6.6 4.8C14.7 15.1 19 12 24 12c3.1 0 5.8 1.2 7.9 3.1l5.7-5.7C34 6.1 29.3 4 24 4 16.3 4 9.7 8.3 6.3 14.7z" /><path fill="#4CAF50" d="M24 44c5.2 0 9.9-2 13.4-5.2l-6.2-5.2A11.9 11.9 0 0 1 24 36c-5.2 0-9.6-3.3-11.3-8l-6.5 5C9.5 39.6 16.2 44 24 44z" /><path fill="#1976D2" d="M43.6 20.5H42V20H24v8h11.3a12 12 0 0 1-4.1 5.6l6.2 5.2C37 39.2 44 34 44 24c0-1.3-.1-2.4-.4-3.5z" /></svg>],
    github: ['Continue with GitHub', <svg key="h" width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 .5A11.5 11.5 0 0 0 8.4 22.9c.6.1.8-.3.8-.6v-2c-3.2.7-3.9-1.5-3.9-1.5-.5-1.3-1.3-1.7-1.3-1.7-1-.7.1-.7.1-.7 1.2.1 1.8 1.2 1.8 1.2 1 1.8 2.7 1.3 3.4 1 .1-.8.4-1.3.7-1.6-2.6-.3-5.3-1.3-5.3-5.7 0-1.3.5-2.3 1.2-3.1-.1-.3-.5-1.5.1-3.1 0 0 1-.3 3.2 1.2a11 11 0 0 1 5.8 0c2.2-1.5 3.2-1.2 3.2-1.2.6 1.6.2 2.8.1 3.1.8.8 1.2 1.9 1.2 3.1 0 4.4-2.7 5.4-5.3 5.7.4.4.8 1.1.8 2.2v3.3c0 .3.2.7.8.6A11.5 11.5 0 0 0 12 .5z" /></svg>],
};

export default function Login() {
    const notice = useLocation().state?.notice;
    const [form, setForm] = useState({ email: '', password: '' });
    const [error, setError] = useState('');
    const [isBusy, setIsBusy] = useState(false);
    const [providers, setProviders] = useState([]);
    const [waitSeconds, startWait] = useWait('admin-login', form.email);

    useEffect(() => {
        api('/v1/admin/auth/social/providers')
            .then((json) => setProviders((Array.isArray(json.data) ? json.data : []).filter((provider) => SOCIAL[provider])))
            .catch(() => setProviders([]));
    }, []);

    const update = (event) => setForm({ ...form, [event.target.name]: event.target.value });

    async function submit(event) {
        event.preventDefault();
        setIsBusy(true);
        setError('');
        try {
            const json = await api('/v1/admin/auth/login', { method: 'POST', body: { ...form, ...device() } });
            // The SignedOut guard sends the page to / once the session is stored.
            setSession(json.data);
        } catch (failure) {
            setError(failure.message);
            startWait(failure);
            setIsBusy(false);
        }
    }

    async function startSocial(provider) {
        setIsBusy(true);
        setError('');
        try {
            const json = await api(`/v1/admin/auth/social/${provider}/redirect`);
            sessionStorage.setItem(socialStateKey(provider), json.data.state);
            window.location.assign(json.data.url);
        } catch (failure) {
            setError(failure.message);
            setIsBusy(false);
        }
    }

    return (
        <AuthLayout title="Sign in" subtitle="Sign in to the control centre">
            <Alert type="ok">{notice}</Alert>
            <Alert>{error}</Alert>
            <form onSubmit={submit}>
                <div className="field">
                    <label htmlFor="email">Email</label>
                    <input id="email" name="email" type="email" value={form.email} onChange={update} placeholder="you@company.com" autoComplete="username" required autoFocus />
                </div>
                <div className="field">
                    <div className="row between"><label htmlFor="password" style={{ margin: 0 }}>Password</label><Link to="/forgot-password" style={{ fontSize: 12 }}>Forgot password?</Link></div>
                    <div className="mt-s"><PasswordInput id="password" name="password" value={form.password} onChange={update} placeholder="••••••••••••" autoComplete="current-password" required /></div>
                </div>
                <button type="submit" className="btn primary block lg" disabled={isBusy || waitSeconds > 0}>{waitSeconds > 0 ? `Try again in ${formatWait(waitSeconds)}` : isBusy ? 'Signing in…' : 'Sign in'}</button>
            </form>

            {providers.length > 0 && (
                <>
                    <div className="divider">or continue with</div>
                    <div className="stack" style={{ gap: 8 }}>
                        {providers.map((provider) => (
                            <button key={provider} type="button" className="btn block social" onClick={() => startSocial(provider)} disabled={isBusy}>
                                {SOCIAL[provider][1]}{SOCIAL[provider][0]}
                            </button>
                        ))}
                    </div>
                </>
            )}
        </AuthLayout>
    );
}
