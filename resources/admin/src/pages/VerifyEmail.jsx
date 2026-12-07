import { useEffect, useRef, useState } from 'react';
import { Link, useSearchParams } from 'react-router';
import { api, ownApiUrl } from '../api.js';
import { Alert, AuthLayout } from '../components.jsx';

export default function VerifyEmail() {
    const [query] = useSearchParams();
    // Normalised first, so a "../" cannot walk out of the verify endpoint.
    const url = ownApiUrl(query.get('url') ?? '', '/v1/admin/auth/verify-email/');
    const [result, setResult] = useState(url ? null : { type: 'bad', message: 'This verification link is invalid. Sign in to get a new one.' });
    const hasCalled = useRef(false);

    useEffect(() => {
        if (!url || hasCalled.current) {
            return;
        }
        hasCalled.current = true;
        api(url)
            .then((json) => setResult({ type: 'ok', message: `${json.message}. You can sign in now.` }))
            .catch((failure) => setResult({ type: 'bad', message: failure.message }));
    }, [url]);

    return (
        <AuthLayout title="Verify email" subtitle={result ? 'Email verification' : 'Checking your link…'}>
            {result && <Alert type={result.type}>{result.message}</Alert>}
            {result && <Link className="btn primary block lg" to="/login">Go to sign in</Link>}
        </AuthLayout>
    );
}
