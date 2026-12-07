import { Fragment, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useSearchParams } from 'react-router';
import '../../../css/admin/admin.css';
import { authApi } from '../api.js';
import { Alert, Icon, Modal } from '../components.jsx';

// The API's list filters; the URL query holds them, so a refresh keeps the view.
const FILTER_KEYS = ['module_name', 'action', 'admin_id', 'record_id', 'from', 'to'];
// Tabs are presets of module_name + action.
const TABS = [
    ['All', '', ''],
    ['Sign-in attempts', 'sign_in', ''],
    ['Failed sign-ins', 'sign_in', 'failed'],
];
const LONG_VALUE = 80;

const formatDate = (iso) => new Date(iso).toLocaleDateString(undefined, { day: '2-digit', month: 'short', year: 'numeric' });
const formatTime = (iso) => new Date(iso).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit', second: '2-digit' });
const formatShort = (iso) => `${new Date(iso).toLocaleDateString(undefined, { day: '2-digit', month: 'short' })}, ${new Date(iso).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' })}`;
const formatValue = (value) => (value === null || value === undefined ? '—' : JSON.stringify(value));
const isChange = (value) => value !== null && typeof value === 'object' && !Array.isArray(value) && ('old' in value || 'new' in value) && Object.keys(value).every((key) => key === 'old' || key === 'new');

/** One page of audit entries for a query string, with "load more" through the before_id cursor. */
function useAuditLogs(query) {
    const [state, setState] = useState({ rows: [], nextBeforeId: null, isLoading: true, error: '' });
    const latestRequest = useRef(0);

    const fetchPage = useCallback(async (beforeId) => {
        const requestId = ++latestRequest.current;
        setState((current) => ({ ...current, isLoading: true, error: '' }));
        const params = new URLSearchParams(query);
        if (beforeId) {
            params.set('before_id', beforeId);
        }
        try {
            const json = await authApi(`/v1/admin/audit-logs${params.size ? `?${params}` : ''}`);
            if (requestId === latestRequest.current) {
                setState((current) => ({ rows: beforeId ? [...current.rows, ...json.data] : json.data, nextBeforeId: json.meta?.next_before_id ?? null, isLoading: false, error: '' }));
            }
        } catch (failure) {
            if (requestId === latestRequest.current) {
                setState((current) => ({ rows: beforeId ? current.rows : [], nextBeforeId: beforeId ? current.nextBeforeId : null, isLoading: false, error: failure.message }));
            }
        }
    }, [query]);

    useEffect(() => {
        fetchPage(null);
    }, [fetchPage]);

    return { ...state, loadMore: () => fetchPage(state.nextBeforeId) };
}

/** changed_values: {field: {old, new}} as old → new, anything else as key: value; long values fold into <details>. */
function Details({ values }) {
    const entries = values && typeof values === 'object' ? Object.entries(values) : [];
    if (!entries.length) {
        return <span className="faint">—</span>;
    }

    return entries.map(([key, value]) => {
        if (isChange(value)) {
            return <div className="chg" key={key}><span className="mono">{key}</span> <span className="old">{formatValue(value.old)}</span> → <span className="new">{formatValue(value.new)}</span></div>;
        }
        const text = typeof value === 'string' ? value : formatValue(value);
        if (text.length > LONG_VALUE) {
            return (
                <details key={key}>
                    <summary>{key}: {text}</summary>
                    <pre className="out">{typeof value === 'string' ? value : JSON.stringify(value, null, 4)}</pre>
                </details>
            );
        }

        return <div className="ctx" key={key}>{key}: {text}</div>;
    });
}

/** Right-hand drawer: every entry of one module_name + record_id, newest first. */
function RecordTrail({ record, onClose, onShowInTable }) {
    const query = useMemo(() => new URLSearchParams({ module_name: record.module_name, record_id: record.record_id }).toString(), [record]);
    const { rows, nextBeforeId, isLoading, error, loadMore } = useAuditLogs(query);

    return (
        <Modal id="trail" onClose={onClose}>
            <div className="row between mb">
                <div><div className="t-sub">{record.module_label} · record #{record.record_id}</div><h2>Record trail</h2></div>
                <button type="button" className="btn sm ghost" onClick={onClose} aria-label="Close"><Icon name="x" /></button>
            </div>
            <p className="t-sub">Every audit entry for this record, newest first. Same as filtering by Area + Record #.</p>
            <Alert>{error}</Alert>
            <div className="tl mt">
                {rows.map((row) => (
                    <div className="ev" key={row.application_log_id}>
                        <div className="row between"><span className="badge">{row.action_label}</span><span className="t-sub">{formatShort(row.created_at)} · {row.admin?.name ?? '—'}</span></div>
                        <div className="mt-s"><Details values={row.changed_values} /></div>
                    </div>
                ))}
            </div>
            {isLoading && <p className="muted">Loading…</p>}
            {!isLoading && !error && !rows.length && <div className="empty">No entries for this record.</div>}
            {nextBeforeId && !isLoading && <button type="button" className="btn block" onClick={loadMore}>Load more</button>}
            <button type="button" className="btn block mt" onClick={onShowInTable}><Icon name="filter" />Show in the table</button>
        </Modal>
    );
}

const formatOffset = (seconds) => `UTC${seconds < 0 ? '−' : '+'}${String(Math.floor(Math.abs(seconds) / 3600)).padStart(2, '0')}:${String((Math.abs(seconds) % 3600) / 60).padStart(2, '0')}`;
const yesNo = (flag) => (flag ? 'Yes' : 'No');

/** Small modal: where an IP is, from the API (private ranges answer with a message, public ones are cached server-side). */
function IpDetails({ ip, onClose }) {
    const [state, setState] = useState({ details: null, error: '' });

    useEffect(() => {
        authApi(`/v1/admin/audit-logs/ip/${encodeURIComponent(ip)}`)
            .then((json) => setState({ details: json.data, error: '' }))
            .catch((failure) => setState({ details: null, error: failure.message }));
    }, [ip]);

    const details = state.details;
    const rows = details && !details.is_private ? [
        ['Location', [details.city, details.region, details.country].filter(Boolean).join(', ')],
        ['Country code', details.country_code],
        ['Continent', details.continent],
        ['District', details.district],
        ['ZIP / PIN', details.zip],
        ['Coordinates', details.latitude !== null && details.longitude !== null ? `${details.latitude}, ${details.longitude}` : null],
        ['Timezone', details.timezone && `${details.timezone}${details.utc_offset_seconds !== null ? ` (${formatOffset(details.utc_offset_seconds)})` : ''}`],
        ['Currency', details.currency],
        ['ISP', details.isp],
        ['Organisation', details.organisation],
        ['AS', [details.as_number, details.as_name].filter(Boolean).join(' · ')],
        ['Hostname', details.hostname],
        ['Mobile network', yesNo(details.is_mobile)],
        ['Proxy / VPN', yesNo(details.is_proxy)],
        ['Hosting / data centre', yesNo(details.is_hosting)],
    ].filter(([, value]) => value) : [];

    return (
        <Modal id="ip-details" onClose={onClose}>
            <div className="row between mb">
                <div><div className="t-sub">IP address</div><h2 className="mono">{ip}</h2></div>
                <button type="button" className="btn sm ghost" onClick={onClose} aria-label="Close"><Icon name="x" /></button>
            </div>
            <Alert>{state.error}</Alert>
            {!details && !state.error && <p className="muted">Looking up…</p>}
            {details?.is_private && <p className="muted">{details.message}</p>}
            {rows.length > 0 && <dl className="dl">{rows.map(([label, value]) => <Fragment key={label}><dt>{label}</dt><dd>{value}</dd></Fragment>)}</dl>}
        </Modal>
    );
}

export default function AuditLog() {
    const [searchParams, setSearchParams] = useSearchParams();
    const [filterOptions, setFilterOptions] = useState({ modules: [], actions: {}, admins: [] });
    const [filtersError, setFiltersError] = useState('');
    const [trailRecord, setTrailRecord] = useState(null);
    const [lookupIp, setLookupIp] = useState(null);

    const filters = Object.fromEntries(FILTER_KEYS.map((key) => [key, searchParams.get(key) ?? '']));
    const query = useMemo(() => new URLSearchParams(FILTER_KEYS.map((key) => [key, searchParams.get(key) ?? '']).filter(([, value]) => value)).toString(), [searchParams]);
    const { rows, nextBeforeId, isLoading, error, loadMore } = useAuditLogs(query);

    useEffect(() => {
        authApi('/v1/admin/audit-logs/filters')
            .then((json) => setFilterOptions(json.data))
            .catch((failure) => setFiltersError(failure.message));
    }, []);

    // The chosen module's actions; with no module every action once.
    const actionOptions = useMemo(() => {
        const lists = filters.module_name ? [filterOptions.actions?.[filters.module_name] ?? []] : Object.values(filterOptions.actions ?? {});

        return [...new Map(lists.flat().map((option) => [option.value, option])).values()];
    }, [filterOptions, filters.module_name]);

    function setFilters(changes) {
        setSearchParams((current) => {
            const next = new URLSearchParams(current);
            Object.entries(changes).forEach(([key, value]) => (value ? next.set(key, value) : next.delete(key)));

            return next;
        });
    }

    function chooseModule(moduleName) {
        const keepsAction = (filterOptions.actions?.[moduleName] ?? []).some((option) => option.value === filters.action);
        setFilters({ module_name: moduleName, action: !moduleName || keepsAction ? filters.action : '' });
    }

    function commitRecord(event) {
        const recordId = event.target.value.trim();
        if (recordId !== filters.record_id) {
            setFilters({ record_id: recordId });
        }
    }

    return (
        <>
            <div className="page-head">
                <div><div className="crumbs">Security / Audit log</div><h1>Audit log</h1><div className="sub">Every super-admin write and sign-in attempt. Secrets and passwords are never logged.</div></div>
            </div>

            <div className="row mb">
                {TABS.map(([label, moduleName, action]) => (
                    <button type="button" key={label} className={`chip${filters.module_name === moduleName && filters.action === action ? ' active' : ''}`} onClick={() => setFilters({ module_name: moduleName, action })}>{label}</button>
                ))}
            </div>

            <Alert>{filtersError}</Alert>
            <Alert>{error}</Alert>

            <div className="card flush">
                <div className="toolbar filters">
                    <div className="field"><label htmlFor="f-module">Area</label>
                        <select id="f-module" value={filters.module_name} onChange={(event) => chooseModule(event.target.value)}>
                            <option value="">All</option>
                            {filterOptions.modules?.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
                        </select>
                    </div>
                    <div className="field"><label htmlFor="f-action">Action</label>
                        <select id="f-action" value={filters.action} onChange={(event) => setFilters({ action: event.target.value })}>
                            <option value="">All</option>
                            {actionOptions.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
                        </select>
                    </div>
                    <div className="field"><label htmlFor="f-admin">Admin</label>
                        <select id="f-admin" value={filters.admin_id} onChange={(event) => setFilters({ admin_id: event.target.value })}>
                            <option value="">All</option>
                            {filterOptions.admins?.map((admin) => <option key={admin.admin_id} value={admin.admin_id} title={admin.email}>{admin.name}</option>)}
                        </select>
                    </div>
                    <div className="field"><label htmlFor="f-record">Record #</label>
                        <input id="f-record" type="number" min="1" key={filters.record_id} defaultValue={filters.record_id} onBlur={commitRecord} onKeyDown={(event) => event.key === 'Enter' && commitRecord(event)} />
                    </div>
                    <div className="field"><label htmlFor="f-from">From</label>
                        <input id="f-from" type="date" value={filters.from} onChange={(event) => setFilters({ from: event.target.value })} />
                    </div>
                    <div className="field"><label htmlFor="f-to">To</label>
                        <input id="f-to" type="date" value={filters.to} onChange={(event) => setFilters({ to: event.target.value })} />
                    </div>
                    <button type="button" className="btn ghost reset" onClick={() => setSearchParams({})}>Reset</button>
                </div>
                <div className="table-wrap"><table>
                    <thead><tr><th>#</th><th>When</th><th>Admin</th><th>Area</th><th>Action</th><th>Record</th><th>Details</th><th>IP</th></tr></thead>
                    <tbody>
                        {rows.map((row) => (
                            <tr key={row.application_log_id}>
                                <td>{row.application_log_id}</td>
                                <td className="nowrap">{formatDate(row.created_at)}<div className="t-sub">{formatTime(row.created_at)}</div></td>
                                <td>{row.admin
                                    ? <>{row.admin.name}<div className="t-sub">{row.admin.email}</div></>
                                    : <><span className="faint">—</span>{row.changed_values?.email && <div className="t-sub">{row.changed_values.email}</div>}</>}
                                </td>
                                <td>{row.module_label}</td>
                                <td><span className="badge">{row.action_label}</span></td>
                                <td>{row.record_id
                                    ? <a href="#trail" onClick={(event) => { event.preventDefault(); setTrailRecord(row); }}>{row.record_id}</a>
                                    : <span className="faint">—</span>}
                                </td>
                                <td className="det"><Details values={row.changed_values} /></td>
                                <td className="nowrap">{row.ip_address
                                    ? <a href="#ip-details" className="mono" title="Show where this IP is" onClick={(event) => { event.preventDefault(); setLookupIp(row.ip_address); }}>{row.ip_address}</a>
                                    : <span className="faint">—</span>}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table></div>
                {!isLoading && !error && !rows.length && <div className="empty">No entries match these filters.</div>}
                <div className="pager">
                    {isLoading ? 'Loading…' : `Showing ${rows.length} ${rows.length === 1 ? 'entry' : 'entries'}`}
                    {nextBeforeId && !isLoading && <button type="button" className="btn sm" onClick={loadMore}>Load more</button>}
                </div>
            </div>

            {lookupIp && <IpDetails ip={lookupIp} onClose={() => setLookupIp(null)} />}

            {trailRecord && (
                <RecordTrail
                    record={trailRecord}
                    onClose={() => setTrailRecord(null)}
                    onShowInTable={() => {
                        setSearchParams({ module_name: trailRecord.module_name, record_id: String(trailRecord.record_id) });
                        setTrailRecord(null);
                    }}
                />
            )}
        </>
    );
}
