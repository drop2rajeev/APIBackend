import { Suspense, useEffect, useRef, useState } from 'react';
import { NavLink, Outlet, useLocation } from 'react-router';
import { authApi, signOut } from './api.js';
import { Alert, Icon, Modal, ThemeToggle } from './components.jsx';

// Only pages that exist; a new page adds its link here.
const NAV = [
    ['', [['/', 'Home', 'home']]],
    ['Customers', [['/plans', 'Plans & prices', 'tag']]],
    ['Security', [['/audit-log', 'Audit log', 'activity']]],
];

/** Signed-in layout from Document/design/admin: sidebar, top bar with theme + profile menu; pages render in the Outlet. */
export default function Shell() {
    const [person, setPerson] = useState(null);
    const [error, setError] = useState('');
    const [isMenuOpen, setIsMenuOpen] = useState(false);
    const [isConfirmingAll, setIsConfirmingAll] = useState(false);
    const [isBusy, setIsBusy] = useState(false);
    const menuRef = useRef(null);
    const { pathname } = useLocation();

    useEffect(() => {
        authApi('/v1/admin/auth/my-profile')
            .then((json) => setPerson(json.data))
            .catch((failure) => setError(failure.message));
    }, []);

    // The mobile sidebar closes after every navigation.
    useEffect(() => {
        document.body.classList.remove('nav-open');
        setIsMenuOpen(false);
    }, [pathname]);

    useEffect(() => () => document.body.classList.remove('nav-open'), []);

    useEffect(() => {
        if (!isMenuOpen) {
            return undefined;
        }
        const closeOutside = (event) => !menuRef.current?.contains(event.target) && setIsMenuOpen(false);
        const closeOnEscape = (event) => event.key === 'Escape' && setIsMenuOpen(false);
        document.addEventListener('mousedown', closeOutside);
        document.addEventListener('keydown', closeOnEscape);

        return () => {
            document.removeEventListener('mousedown', closeOutside);
            document.removeEventListener('keydown', closeOnEscape);
        };
    }, [isMenuOpen]);

    async function end(everywhere) {
        setIsBusy(true);
        // signOut clears the session even when the call fails; the guard then shows /login.
        await signOut(everywhere).catch(() => {});
    }

    const initials = (person?.name ?? '').split(' ').filter(Boolean).slice(0, 2).map((word) => word[0].toUpperCase()).join('');

    return (
        <>
            <aside className="side">
                <div className="brand"><div className="brand-mark">A</div>BizDesk Admin</div>
                {NAV.map(([group, items]) => (
                    <div key={group || 'main'}>
                        {group && <div className="nav-group">{group}</div>}
                        <nav className="nav">
                            {items.map(([path, label, icon]) => (
                                <NavLink key={path} to={path} end><Icon name={icon} />{label}</NavLink>
                            ))}
                        </nav>
                    </div>
                ))}
            </aside>
            <header className="top">
                <button type="button" className="icon-btn menu-btn" onClick={() => document.body.classList.toggle('nav-open')} aria-label="Menu"><Icon name="menu" /></button>
                <div className="row"><span className="badge info">Super admin</span></div>
                <div className="top-actions">
                    <ThemeToggle />
                    <div className="dropdown" ref={menuRef}>
                        <button type="button" className="icon-btn" style={{ border: 0, background: 'none' }} onClick={() => setIsMenuOpen(!isMenuOpen)} aria-label="Account menu" aria-expanded={isMenuOpen}>
                            <span className="avatar">{initials || '·'}</span>
                        </button>
                        <div className="dropdown-menu" hidden={!isMenuOpen}>
                            <div style={{ padding: '8px 10px' }}><b>{person?.name ?? '…'}</b><br /><small>{person?.email}</small></div>
                            <button type="button" onClick={() => end(false)} disabled={isBusy}><Icon name="logout" />Sign out</button>
                            <button type="button" onClick={() => { setIsMenuOpen(false); setIsConfirmingAll(true); }} disabled={isBusy}><Icon name="shield" />Sign out of all devices</button>
                        </div>
                    </div>
                </div>
            </header>
            <main className="main">
                <Alert>{error}</Alert>
                <Suspense fallback={null}>
                    <Outlet context={{ person, error }} />
                </Suspense>
            </main>
            {isConfirmingAll && (
                <Modal onClose={() => setIsConfirmingAll(false)}>
                    <h2>Sign out of all devices?</h2>
                    <p className="muted">Every browser and app signed in to this account is signed out, this one included.</p>
                    <div className="row" style={{ justifyContent: 'flex-end' }}>
                        <button type="button" className="btn" onClick={() => setIsConfirmingAll(false)}>Cancel</button>
                        <button type="button" className="btn danger" onClick={() => end(true)} disabled={isBusy}><Icon name="logout" />Sign out everywhere</button>
                    </div>
                </Modal>
            )}
        </>
    );
}
