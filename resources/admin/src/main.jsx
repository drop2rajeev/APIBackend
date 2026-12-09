import { lazy, StrictMode, Suspense, useSyncExternalStore } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter, Navigate, Route, Routes } from 'react-router';
import '../../css/shared/design.css';
import { getSession, subscribe } from './api.js';

// Theme: remembered per browser, follows the system on the first visit (as design.js).
document.documentElement.dataset.theme = localStorage.getItem('theme') ?? (matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark');

const Login = lazy(() => import('./pages/Login.jsx'));
const ForgotPassword = lazy(() => import('./pages/ForgotPassword.jsx'));
const ResetPassword = lazy(() => import('./pages/ResetPassword.jsx'));
const VerifyEmail = lazy(() => import('./pages/VerifyEmail.jsx'));
const SocialCallback = lazy(() => import('./pages/SocialCallback.jsx'));
const Shell = lazy(() => import('./Shell.jsx'));
const Home = lazy(() => import('./pages/Home.jsx'));
const AuditLog = lazy(() => import('./pages/AuditLog.jsx'));
const Plans = lazy(() => import('./pages/Plans.jsx'));
// Hidden testing tool: only in the dev server, so a production build never contains it.
const DevClearLimits = import.meta.env.DEV ? lazy(() => import('./pages/DevClearLimits.jsx')) : null;

const useSession = () => useSyncExternalStore(subscribe, getSession);

function SignedIn({ children }) {
    return useSession() ? children : <Navigate to="/login" replace />;
}

function SignedOut({ children }) {
    return useSession() ? <Navigate to="/" replace /> : children;
}

createRoot(document.getElementById('root')).render(
    <StrictMode>
        <BrowserRouter>
            <Suspense fallback={null}>
                <Routes>
                    <Route element={<SignedIn><Shell /></SignedIn>}>
                        <Route index element={<Home />} />
                        <Route path="plans" element={<Plans />} />
                        <Route path="audit-log" element={<AuditLog />} />
                    </Route>
                    <Route path="/login" element={<SignedOut><Login /></SignedOut>} />
                    <Route path="/forgot-password" element={<ForgotPassword />} />
                    <Route path="/reset-password" element={<ResetPassword />} />
                    <Route path="/verify-email" element={<VerifyEmail />} />
                    <Route path="/auth/:provider/callback" element={<SignedOut><SocialCallback /></SignedOut>} />
                    {DevClearLimits && <Route path="/dev/clear-limits" element={<DevClearLimits />} />}
                    <Route path="*" element={<Navigate to="/" replace />} />
                </Routes>
            </Suspense>
        </BrowserRouter>
    </StrictMode>,
);
