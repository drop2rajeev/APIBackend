import { useEffect, useRef, useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router';
import { api, device, setSession, socialStateKey } from '../api.js';
import { Alert, AuthLayout } from '../components.jsx';

export default function SocialCallback() {
    const { provider } = useParams();
    const [query] = useSearchParams();
    const [error, setError] = useState('');
    const hasCalled = useRef(false);

    useEffect(() => {
        if (hasCalled.current) {
            return;
        }
        hasCalled.current = true;

        const code = query.get('code');
        const state = query.get('state');
        const storedState = sessionStorage.getItem(socialStateKey(provider));

        if (query.get('error')) {
            setError('The sign-in was cancelled. Please start again.');

            return;
        }
        // Login-CSRF check: only a sign-in this browser started may finish here.
        if (!['google', 'github'].includes(provider) || !code || !state || state !== storedState) {
            setError('This sign-in could not be confirmed. Please start again from the sign-in page.');

            return;
        }

        sessionStorage.removeItem(socialStateKey(provider));
        // The SignedOut guard sends the page to / once the session is stored.
        api(`/v1/admin/auth/social/${provider}/callback`, { method: 'POST', body: { code, state, ...device() } })
            .then((json) => setSession(json.data))
            .catch((failure) => setError(failure.message));
    }, [provider, query]);

    return (
        <AuthLayout title="Signing you in" subtitle={error ? 'The sign-in did not finish.' : 'One moment…'}>
            <Alert>{error}</Alert>
            {error && <Link className="btn primary block lg" to="/login">Back to sign in</Link>}
        </AuthLayout>
    );
}
