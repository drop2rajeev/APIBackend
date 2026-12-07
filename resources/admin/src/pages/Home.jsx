import { useOutletContext } from 'react-router';
import { Icon } from '../components.jsx';

export default function Home() {
    const { person, error } = useOutletContext();

    return (
        <>
            <div className="page-head"><div><h1>Welcome</h1><div className="sub">You are signed in to the control centre.</div></div></div>
            {(person || !error) && (
                <div className="card" style={{ maxWidth: 640 }}>
                    {person ? (
                        <div className="row">
                            <div className="grow">
                                <b>{person.name}</b><br />
                                <small><Icon name="mail" /> {person.email}</small>
                            </div>
                            <span className={`badge ${person.email_verified ? 'ok' : 'warn'}`}>{person.email_verified ? 'Email verified' : 'Email not verified'}</span>
                        </div>
                    ) : (
                        <p className="muted" style={{ margin: 0 }}>Loading your profile…</p>
                    )}
                </div>
            )}
        </>
    );
}
