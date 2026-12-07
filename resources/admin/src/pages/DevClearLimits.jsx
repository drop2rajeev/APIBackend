import { useState } from 'react';
import { Link } from 'react-router';
import { api } from '../api.js';
import { Alert, AuthLayout, clearWaits } from '../components.jsx';

export default function DevClearLimits() {
    const [result, setResult] = useState({ type: 'bad', message: '' });
    const [isBusy, setIsBusy] = useState(false);

    async function clearLimits() {
        setIsBusy(true);
        try {
            const json = await api('/v1/dev/clear-limits', { method: 'POST' });
            // The browser's waits go only once the API says it cleared its own.
            if (json.data === true) {
                clearWaits();
                setResult({ type: 'ok', message: json.message });
            } else {
                setResult({ type: 'bad', message: 'The API did not clear the limits; nothing was changed here.' });
            }
        } catch (failure) {
            setResult({ type: 'bad', message: failure.message });
        } finally {
            setIsBusy(false);
        }
    }

    return (
        <AuthLayout title="Clear limits" subtitle="Testing only: unlocks every email and network in the API, then this browser’s waits.">
            <Alert type={result.type}>{result.message}</Alert>
            <button type="button" className="btn primary block lg" disabled={isBusy} onClick={clearLimits}>{isBusy ? 'Clearing…' : 'Clear all limits'}</button>
            <p className="mt"><Link to="/login">Back to sign in</Link></p>
        </AuthLayout>
    );
}
