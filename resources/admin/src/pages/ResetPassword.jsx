import { useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { api } from '../api.js';
import { Alert, AuthLayout, PasswordInput } from '../components.jsx';

export default function ResetPassword() {
    const navigate = useNavigate();
    const [query] = useSearchParams();
    const token = query.get('token') ?? '';
    const email = query.get('email') ?? '';
    const [form, setForm] = useState({ password: '', password_confirmation: '' });
    const [error, setError] = useState('');
    const [isBusy, setIsBusy] = useState(false);

    const update = (event) => setForm({ ...form, [event.target.name]: event.target.value });

    async function submit(event) {
        event.preventDefault();
        setIsBusy(true);
        setError('');
        try {
            const json = await api('/v1/admin/auth/reset-password', { method: 'POST', body: { email, token, ...form } });
            navigate('/login', { replace: true, state: { notice: json.message } });
        } catch (failure) {
            setError(failure.message);
            setIsBusy(false);
        }
    }

    if (!token || !email) {
        return (
            <AuthLayout title="Set a new password" subtitle="This reset link is incomplete.">
                <Alert>Open the link from the email again, or ask for a new one.</Alert>
                <Link className="btn primary block lg" to="/forgot-password">Send a new link</Link>
            </AuthLayout>
        );
    }

    return (
        <AuthLayout title="Set a new password" subtitle={`For ${email}. Every device signs out once it is changed.`}>
            <Alert>{error}</Alert>
            <form onSubmit={submit}>
                <input type="email" value={email} autoComplete="username" readOnly hidden />
                <div className="field">
                    <label htmlFor="password">New password</label>
                    <PasswordInput id="password" name="password" value={form.password} onChange={update} autoComplete="new-password" required autoFocus />
                    <div className="hint">8 to 72 characters.</div>
                </div>
                <div className="field">
                    <label htmlFor="password_confirmation">Confirm new password</label>
                    <PasswordInput id="password_confirmation" name="password_confirmation" value={form.password_confirmation} onChange={update} autoComplete="new-password" required />
                </div>
                <button type="submit" className="btn primary block lg" disabled={isBusy}>{isBusy ? 'Saving…' : 'Change password'}</button>
            </form>
            <p className="mt"><Link to="/login">Back to sign in</Link></p>
        </AuthLayout>
    );
}
