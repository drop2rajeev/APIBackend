import { useEffect, useState } from 'react';
import { authApi, signOut } from '../api.js';
import { Alert, Icon, ThemeToggle } from '../components.jsx';

// No sidebar yet: the shell's top bar and main area without the side offset.
const FULL_WIDTH = { marginLeft: 0 };

export default function Home() {
    const [person, setPerson] = useState(null);
    const [error, setError] = useState('');
    const [isBusy, setIsBusy] = useState(false);

    useEffect(() => {
        authApi('/v1/admin/auth/my-profile')
            .then((json) => setPerson(json.data))
            .catch((failure) => setError(failure.message));
    }, []);

    async function end(everywhere) {
        setIsBusy(true);
        // signOut clears the session even when the call fails; the guard then shows /login.
        await signOut(everywhere).catch(() => {});
    }

    const initials = (person?.name ?? '').split(' ').filter(Boolean).slice(0, 2).map((word) => word[0].toUpperCase()).join('');

    return (
        <>
            <header className="top" style={FULL_WIDTH}>
                <div className="brand" style={{ padding: 0 }}><div className="brand-mark">A</div>BizDesk Admin</div>
                <div className="top-actions" style={{ marginLeft: 'auto' }}>
                    <ThemeToggle />
                </div>
            </header>
            <main className="main" style={{ maxWidth: 640, margin: '0 auto' }}>
                <div className="page-head"><div><h1>Welcome</h1><div className="sub">You are signed in to the control centre.</div></div></div>
                <Alert>{error}</Alert>
                <div className="card">
                    {person ? (
                        <div className="row">
                            <span className="avatar">{initials}</span>
                            <div className="grow">
                                <b>{person.name}</b><br />
                                <small><Icon name="mail" /> {person.email}</small>
                            </div>
                            <span className={`badge ${person.email_verified ? 'ok' : 'warn'}`}>{person.email_verified ? 'Email verified' : 'Email not verified'}</span>
                        </div>
                    ) : (
                        !error && <p className="muted" style={{ margin: 0 }}>Loading your profile…</p>
                    )}
                    <hr />
                    <div className="row">
                        <button type="button" className="btn" onClick={() => end(false)} disabled={isBusy}><Icon name="logout" />Sign out</button>
                        <button type="button" className="btn danger" onClick={() => end(true)} disabled={isBusy}>Sign out of all devices</button>
                    </div>
                </div>
            </main>
        </>
    );
}
