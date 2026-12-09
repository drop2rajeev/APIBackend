import { useCallback, useEffect, useMemo, useState } from 'react';
import '../../../css/admin/admin.css';
import { authApi } from '../api.js';
import { Alert, Icon, Modal, PasswordInput } from '../components.jsx';

const EMPTY_PLAN = { plan_name: '', duration_count: '', price: '', strike_price: '', max_users: '', max_warehouses: '', sort_order: '' };
const LIMIT_FIELDS = ['max_users', 'max_warehouses'];

const formatMoney = (value) => (value === null || value === undefined || value === '' ? '' : `₹${Number(value).toLocaleString('en-IN', { maximumFractionDigits: 2 })}`);
const formatLimit = (value) => (value === null ? 'Unlimited' : value);
const monthsLabel = (count) => `${count} month${count === 1 ? '' : 's'}`;
// Blank inputs go to the API as null (no strike price, unlimited users / warehouses).
const toPayload = (form, fields) => Object.fromEntries(fields.map((field) => [field, form[field] === '' || form[field] === null ? null : form[field]]));

/** Admin → Plans & prices: the tier × duration price matrix, the free trial, add / edit modal and on / off sale. */
export default function Plans() {
    const [plans, setPlans] = useState(null);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const [editing, setEditing] = useState(null);
    const [deleting, setDeleting] = useState(null);

    const load = useCallback(async () => {
        try {
            setPlans((await authApi('/v1/admin/plans')).data);
        } catch (failure) {
            setError(failure.message);
        }
    }, []);

    useEffect(() => {
        load();
    }, [load]);

    // Tiers in sort order, durations ascending; each cell is the plan of that tier and duration, if any.
    const matrix = useMemo(() => {
        const paid = plans?.plans ?? [];
        const tiers = [...new Set(paid.map((plan) => plan.plan_name))];
        const durations = [...new Set(paid.map((plan) => plan.duration_count))].sort((first, second) => first - second);
        const byCell = Object.fromEntries(paid.map((plan) => [`${plan.plan_name}|${plan.duration_count}`, plan]));

        return { tiers, durations, byCell };
    }, [plans]);

    async function changeSaleStatus(plan) {
        setError('');
        try {
            await authApi(`/v1/admin/plans/${plan.plan_id}/status`, { method: 'PATCH', body: { is_active: !plan.is_active } });
            setNotice(`${plan.plan_name} · ${monthsLabel(plan.duration_count)} is now ${plan.is_active ? 'off sale' : 'on sale'}.`);
            await load();
        } catch (failure) {
            setError(failure.message);
        }
    }

    function saved(message) {
        setEditing(null);
        setNotice(message);
        load();
    }

    return (
        <>
            <div className="page-head">
                <div>
                    <div className="crumbs">Customers / Plans &amp; prices</div>
                    <h1>Plans &amp; prices</h1>
                    <div className="sub">Prices exclude GST. Changes apply to new purchases and renewals only; live subscriptions keep what they bought.</div>
                </div>
                <div className="actions">
                    <button type="button" className="btn primary" onClick={() => setEditing({ ...EMPTY_PLAN })}><Icon name="plus" />Add plan</button>
                </div>
            </div>

            <Alert>{error}</Alert>
            <Alert type="ok">{notice}</Alert>

            <div className="card flush">
                <div className="card-head"><h2>Price matrix</h2><span className="muted">price · strike price · per month · on / off sale</span></div>
                <div className="table-wrap">
                    <table className="matrix">
                        <thead>
                            <tr><th>Duration</th>{matrix.tiers.map((tier) => <th key={tier}>{tier}</th>)}</tr>
                        </thead>
                        <tbody>
                            {plans === null && !error && <tr><td colSpan={matrix.tiers.length + 1} className="muted">Loading…</td></tr>}
                            {plans && !matrix.durations.length && <tr><td colSpan={2} className="muted">No paid plans yet. Add one.</td></tr>}
                            {matrix.durations.map((months) => (
                                <tr key={months}>
                                    <td className="t-main">{monthsLabel(months)}</td>
                                    {matrix.tiers.map((tier) => {
                                        const plan = matrix.byCell[`${tier}|${months}`];

                                        return (
                                            <td key={tier}>
                                                {plan ? (
                                                    <div className={`price-cell${plan.is_active ? '' : ' off'}`}>
                                                        <div>
                                                            <div className="t-main">{formatMoney(plan.price)}</div>
                                                            {plan.strike_price && <div className="strike">{formatMoney(plan.strike_price)}</div>}
                                                            <div className="t-sub">{formatMoney(plan.price_per_month)} / month</div>
                                                        </div>
                                                        <div className="price-actions">
                                                            <input type="checkbox" className="switch" checked={plan.is_active} onChange={() => changeSaleStatus(plan)} title={plan.is_active ? 'On sale: click to stop selling' : 'Off sale: click to sell'} aria-label={`${tier} ${monthsLabel(months)} on sale`} />
                                                            <button type="button" className="btn sm ghost" onClick={() => setEditing(plan)} aria-label={`Edit ${tier} ${monthsLabel(months)}`}><Icon name="edit" /></button>
                                                        </div>
                                                    </div>
                                                ) : <span className="faint">—</span>}
                                            </td>
                                        );
                                    })}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>

            <div className="grid g-side mt">
                {plans?.trial ? <TrialCard trial={plans.trial} onSaved={saved} onStatus={changeSaleStatus} /> : <div className="card muted">{plans ? 'No free trial plan seeded.' : 'Loading…'}</div>}
                <div className="card">
                    <h3>Rules shown to clients</h3>
                    <ul className="muted" style={{ paddingLeft: 18, margin: '10px 0 0' }}>
                        <li>The free trial is given once per client account.</li>
                        <li>A plan off sale is hidden from buyers; live subscriptions keep running.</li>
                        <li>A blank limit means unlimited.</li>
                        <li>Every change is written to the audit log.</li>
                    </ul>
                </div>
            </div>

            {editing && <PlanModal plan={editing} onClose={() => setEditing(null)} onSaved={saved} onDelete={() => { setDeleting(editing); setEditing(null); }} />}
            {deleting && <DeletePlanModal plan={deleting} onClose={() => setDeleting(null)} onDeleted={(message) => { setDeleting(null); saved(message); }} />}
        </>
    );
}

/** The one free-trial row: length in days, limits and on / off; its price is always 0. */
function TrialCard({ trial, onSaved, onStatus }) {
    const [form, setForm] = useState(trial);
    const [failure, setFailure] = useState(null);
    const [isSaving, setIsSaving] = useState(false);

    useEffect(() => setForm(trial), [trial]);

    async function save(event) {
        event.preventDefault();
        setIsSaving(true);
        setFailure(null);
        try {
            await authApi(`/v1/admin/plans/${trial.plan_id}`, { method: 'PUT', body: toPayload(form, ['duration_count', ...LIMIT_FIELDS]) });
            onSaved('Free trial saved. New trials use it; running trials keep their days.');
        } catch (caught) {
            setFailure(caught);
        } finally {
            setIsSaving(false);
        }
    }

    return (
        <form className="card" onSubmit={save}>
            <div className="card-head"><h2><Icon name="clock" /> Free trial</h2><span className="muted">price always ₹0</span></div>
            <Alert>{failure && !failure.errors ? failure.message : ''}</Alert>
            <div className="form-grid">
                <Field label="Trial length" name="duration_count" form={form} setForm={setForm} failure={failure} addon="days" hint="1 to 365 days, given once per client account." />
                <Field label="Max users" name="max_users" form={form} setForm={setForm} failure={failure} hint="Blank = unlimited." />
                <Field label="Max warehouses" name="max_warehouses" form={form} setForm={setForm} failure={failure} hint="Blank = unlimited." />
                <div className="field">
                    <label>Offer</label>
                    <label className="check"><input type="checkbox" className="switch" checked={trial.is_active} onChange={() => onStatus(trial)} /> Offer a trial to new clients</label>
                </div>
            </div>
            <div className="row" style={{ justifyContent: 'flex-end' }}><button type="submit" className="btn primary" disabled={isSaving}>{isSaving ? 'Saving…' : 'Save trial'}</button></div>
        </form>
    );
}

/** Add a paid plan (no plan_id yet) or edit one; the API checks every field and answers field errors. */
function PlanModal({ plan, onClose, onSaved, onDelete }) {
    const isNew = !plan.plan_id;
    const [form, setForm] = useState(() => Object.fromEntries(Object.keys(EMPTY_PLAN).map((field) => [field, plan[field] ?? ''])));
    const [failure, setFailure] = useState(null);
    const [isSaving, setIsSaving] = useState(false);

    async function save(event) {
        event.preventDefault();
        setIsSaving(true);
        setFailure(null);
        try {
            const body = toPayload(form, Object.keys(EMPTY_PLAN).filter((field) => field !== 'sort_order' || form.sort_order !== ''));
            await authApi(isNew ? '/v1/admin/plans' : `/v1/admin/plans/${plan.plan_id}`, { method: isNew ? 'POST' : 'PUT', body });
            onSaved(`${form.plan_name} · ${monthsLabel(Number(form.duration_count))} ${isNew ? 'added' : 'saved'}.`);
        } catch (caught) {
            setFailure(caught);
            setIsSaving(false);
        }
    }

    return (
        <Modal id="plan-edit" onClose={onClose}>
            <form onSubmit={save}>
                <h2>{isNew ? 'Add plan' : `Edit ${plan.plan_name} · ${monthsLabel(plan.duration_count)}`}</h2>
                <Alert>{failure && !failure.errors ? failure.message : ''}</Alert>
                <div className="form-grid mt">
                    <Field label="Tier name" name="plan_name" form={form} setForm={setForm} failure={failure} type="text" hint="e.g. Base, Silver, Platinum." />
                    <Field label="Duration" name="duration_count" form={form} setForm={setForm} failure={failure} addon="months" />
                    <Field label="Price (excl. GST)" name="price" form={form} setForm={setForm} failure={failure} prefix="₹" />
                    <Field label="Strike price" name="strike_price" form={form} setForm={setForm} failure={failure} prefix="₹" hint="Shown crossed out; blank = no saving shown." />
                    <Field label="Max users" name="max_users" form={form} setForm={setForm} failure={failure} hint="Blank = unlimited." />
                    <Field label="Max warehouses" name="max_warehouses" form={form} setForm={setForm} failure={failure} hint="Blank = unlimited." />
                    <Field label="Sort order" name="sort_order" form={form} setForm={setForm} failure={failure} hint={isNew ? 'Blank = after the last plan.' : 'Lower shows first.'} />
                </div>
                <div className="row mt" style={{ justifyContent: 'flex-end' }}>
                    {!isNew && <button type="button" className="btn danger" style={{ marginRight: 'auto' }} onClick={onDelete}><Icon name="trash" />Delete</button>}
                    <button type="button" className="btn" onClick={onClose}>Cancel</button>
                    <button type="submit" className="btn primary" disabled={isSaving}>{isSaving ? 'Saving…' : isNew ? 'Add plan' : 'Save'}</button>
                </div>
            </form>
        </Modal>
    );
}

/** Soft delete after the admin re-enters their password; buyers no longer see it, bought subscriptions keep it. */
function DeletePlanModal({ plan, onClose, onDeleted }) {
    const [password, setPassword] = useState('');
    const [failure, setFailure] = useState(null);
    const [isDeleting, setIsDeleting] = useState(false);
    const label = `${plan.plan_name} · ${monthsLabel(plan.duration_count)}`;

    async function confirmDelete(event) {
        event.preventDefault();
        setIsDeleting(true);
        setFailure(null);
        try {
            await authApi(`/v1/admin/plans/${plan.plan_id}`, { method: 'DELETE', body: { password } });
            onDeleted(`${label} deleted.`);
        } catch (caught) {
            setFailure(caught);
            setIsDeleting(false);
        }
    }

    return (
        <Modal id="plan-delete" onClose={onClose}>
            <form onSubmit={confirmDelete}>
                <h2>Delete {label}?</h2>
                <p className="muted mt-s">It disappears from this page and from buyers. Businesses that already bought it keep their subscription. Adding the same tier and months again brings it back.</p>
                <Alert>{failure && !failure.errors ? failure.message : ''}</Alert>
                <div className={`field mt${failure?.errors?.password ? ' err' : ''}`}>
                    <label htmlFor="plan-delete-password">Your password</label>
                    <PasswordInput id="plan-delete-password" value={password} onChange={(event) => setPassword(event.target.value)} autoComplete="current-password" required autoFocus />
                    {failure?.errors?.password && <div className="hint">{failure.errors.password[0]}</div>}
                </div>
                <div className="row mt" style={{ justifyContent: 'flex-end' }}>
                    <button type="button" className="btn" onClick={onClose}>Cancel</button>
                    <button type="submit" className="btn danger" disabled={isDeleting || !password}>{isDeleting ? 'Deleting…' : 'Delete plan'}</button>
                </div>
            </form>
        </Modal>
    );
}

/** One labelled input with optional ₹ prefix / unit addon and the API's field error under it. */
function Field({ label, name, form, setForm, failure, type = 'number', prefix, addon, hint }) {
    const fieldError = failure?.errors?.[name]?.[0];
    const input = <input id={`plan-${name}`} type={type} min={type === 'number' ? 0 : undefined} step={type === 'number' ? 'any' : undefined} value={form[name] ?? ''} onChange={(event) => setForm({ ...form, [name]: event.target.value })} aria-invalid={Boolean(fieldError)} />;

    return (
        <div className={`field${fieldError ? ' err' : ''}`}>
            <label htmlFor={`plan-${name}`}>{label}</label>
            {prefix || addon ? <div className="input-group">{prefix && <span className="addon">{prefix}</span>}{input}{addon && <span className="addon">{addon}</span>}</div> : input}
            {fieldError ? <div className="hint">{fieldError}</div> : hint && <div className="hint">{hint}</div>}
        </div>
    );
}
