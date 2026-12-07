import { useState } from 'react';
import { Link } from 'react-router';
import { api } from '../api.js';
import { Alert, AuthLayout, formatWait, useWait } from '../components.jsx';

export default function ForgotPassword() {
    const [email, setEmail] = useState('');
    const [result, setResult] = useState({ type: 'bad', message: '' });
    const [isBusy, setIsBusy] = useState(false);
    const [waitSeconds, startWait] = useWait('admin-forgot-password', email);

    async function submit(event) {
        event.preventDefault();
        setIsBusy(true);
        try {
            const json = await api('/v1/admin/auth/forgot-password', { method: 'POST', body: { email } });
            setResult({ type: 'ok', message: json.message });
        } catch (failure) {
            setResult({ type: 'bad', message: failure.message });
            startWait(failure);
        } finally {
            setIsBusy(false);
        }
    }

    return (
        <AuthLayout title="Forgot password" subtitle="Enter your email and we will send a link to set a new password.">
            <Alert type={result.type}>{result.message}</Alert>
            <form onSubmit={submit}>
                <div className="field">
                    <label htmlFor="email">Email</label>
                    <input id="email" type="email" value={email} onChange={(event) => setEmail(event.target.value)} placeholder="you@company.com" autoComplete="username" required autoFocus />
                </div>
                <button type="submit" className="btn primary block lg" disabled={isBusy || waitSeconds > 0}>{waitSeconds > 0 ? `Try again in ${formatWait(waitSeconds)}` : isBusy ? 'Sending…' : 'Send reset link'}</button>
            </form>
            <p className="mt"><Link to="/login">Back to sign in</Link></p>
        </AuthLayout>
    );
}
