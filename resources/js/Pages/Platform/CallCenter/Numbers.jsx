import { useMemo, useState } from 'react';
import { t } from '@/lib/i18n';
import { d, money } from '@/Components/CallCenter/helpers';
import { isValidTollNumber096 } from '@/Components/CallCenter/callCenterLogic';
import AdminShell, { AIcon, Alert, Badge, Confirm, Empty, Modal, PageHeader, Stat, Tabs, Who, useWrite } from './AdminShell';

const STATUS = {
    available: ['Available', 'ok'],
    requested: ['Requested', 'wr'],
    assigned: ['Assigned', 'in'],
};
const BLANK = { number: '', provider: '', host: '', username: '', password: '', cost: '', sale: '' };

export default function Numbers({ counts = {}, numbers = [], shared = {}, income = {}, settings = {} }) {
    const [q, setQ] = useState('');
    const [status, setStatus] = useState('all');
    const [preview, setPreview] = useState(false);
    const [editing, setEditing] = useState(null); // null | 'new' | number row
    const [form, setForm] = useState(BLANK);
    const [errors, setErrors] = useState({});
    const [showPass, setShowPass] = useState(false);
    const [removing, setRemoving] = useState(null);
    const write = useWrite();

    const rows = useMemo(() => numbers.filter((n) =>
        (status === 'all' || n.status === status) && (!q || n.number.includes(q))), [numbers, status, q]);
    const available = numbers.filter((n) => n.status === 'available');
    const count = (st) => numbers.filter((n) => n.status === st).length;

    const openAdd = () => {
        setForm({ ...BLANK, sale: settings.numFee ?? '' }); setErrors({}); setShowPass(false); setEditing('new');
    };
    const openEdit = (n) => {
        setForm({
            number: n.number, provider: n.provider || '', host: n.host || '',
            username: n.username || '', password: '', cost: n.cost ?? '', sale: n.sale ?? '',
        });
        setErrors({}); setShowPass(false); setEditing(n);
    };

    const save = () => {
        const e = {};
        const isNew = editing === 'new';
        if (!isValidTollNumber096(form.number)) e.number = t('Enter an 11 digit number starting 096');
        else if (numbers.some((n) => n.number === form.number.trim() && (isNew || n.id !== editing.id))) {
            e.number = t('Number already exists');
        }
        if (!form.provider.trim()) e.provider = t('Enter provider');
        if (!form.host.trim()) e.host = t('Enter host');
        if (!form.username.trim()) e.username = t('Enter username');
        if (isNew && !form.password) e.password = t('Enter password');
        if (form.cost === '' || Number(form.cost) < 0 || Number.isNaN(Number(form.cost))) e.cost = t('Enter cost');
        if (form.sale === '' || !(Number(form.sale) > 0)) e.sale = t('Enter price');
        setErrors(e);
        if (Object.keys(e).length) return;
        const data = {
            number: form.number.trim(), provider: form.provider.trim(), host: form.host.trim(),
            username: form.username.trim(), password: form.password,
            cost: Number(form.cost), sale: Number(form.sale),
        };
        if (isNew) {
            write('post', '/admin/call-center/number-stock', data, {
                toast: 'Added, sellers can now see it', onSuccess: () => setEditing(null),
            });
        } else {
            write('put', `/admin/call-center/number-stock/${editing.id}`, data, {
                toast: 'Number updated', onSuccess: () => setEditing(null),
            });
        }
    };

    const field = (key, label, props = {}) => (
        <>
            <label className="cca-f" htmlFor={`cca-num-${key}`}>{label}</label>
            <input id={`cca-num-${key}`} className="cca-inp" value={form[key]}
                onChange={(ev) => setForm((f) => ({ ...f, [key]: ev.target.value }))} {...props} />
            {errors[key] ? <div className="cca-err">{errors[key]}</div> : null}
        </>
    );

    return (
        <AdminShell page="numbers" counts={counts}>
            <PageHeader title={t('Number Stock')}
                subtitle={t('Add numbers, set prices, see who has which')}
                action={<>
                    <button type="button" className="cca-btn cca-out" onClick={() => setPreview(true)}>
                        {t('Seller preview')}
                    </button>
                    <button type="button" className="cca-btn" onClick={openAdd}>
                        <AIcon name="plus" size={15} /> {t('Add number')}
                    </button>
                </>} />
            <div className="cca-grid4">
                <Stat label={t('Total numbers')} icon="phone" value={d(numbers.length)} />
                <Stat label={t('Available')} icon="check" value={d(count('available'))} footer={t('Ready to sell')} />
                <Stat label={t('Requested')} icon="clock" value={d(count('requested'))} footer={t('Awaiting approval')} />
                <Stat label={t('Assigned')} icon="users" value={d(count('assigned'))} footer={t('Live with sellers')} />
            </div>

            <div className="cca-g2e">
                <section className="cca-card">
                    <div className="cca-ch"><div><h3>{t('Income and profit')}</h3></div></div>
                    <div className="cca-cc">
                        <div className="cca-kv"><span className="cca-mut">{t('Sales income')}</span><b>{money(income.sales)}</b></div>
                        <div className="cca-kv"><span className="cca-mut">{t('Profit')}</span>
                            <b style={{ color: 'var(--cca-ok)' }}>{money(income.profit)}</b></div>
                        <div className="cca-kv"><span className="cca-mut">{t('Unsold value')}</span><b>{money(income.unsold)}</b></div>
                    </div>
                </section>
                <section className="cca-card">
                    <div className="cca-ch">
                        <div>
                            <h3>{t('Shared number')}</h3>
                            <p>{t('Used by sellers without their own number')}</p>
                        </div>
                    </div>
                    <div className="cca-cc">
                        <div className="cca-row cca-spb">
                            <b style={{ fontSize: 18 }}>{shared.number || '—'}</b>
                            <Badge tone="ok">{t('Active number')}</Badge>
                        </div>
                        <p className="cca-xs cca-mut" style={{ marginTop: 6 }}>
                            {t(':count sellers use it. Change it under Packages & Pricing.', { count: d(shared.users) })}
                        </p>
                    </div>
                </section>
            </div>

            <div className="cca-tw">
                <div className="cca-twh">
                    <input className="cca-inp cca-search" value={q} placeholder={t('Search number')}
                        onChange={(e) => setQ(e.target.value)} />
                    <Tabs value={status} onChange={setStatus} items={[
                        ['all', t('All')], ['available', t('Available')],
                        ['requested', t('Requested')], ['assigned', t('Assigned')],
                    ]} />
                </div>
                {rows.length === 0 ? (
                    <Empty icon="phone" title={t('No numbers found')} action={(
                        <button type="button" className="cca-btn cca-out cca-s"
                            onClick={() => { setStatus('all'); setQ(''); }}>
                            {t('Clear filters')}
                        </button>
                    )} />
                ) : (
                    <table className="cca-tbl">
                        <thead><tr>
                            <th>{t('Number')}</th><th>{t('Status')}</th><th>{t('Seller')}</th>
                            <th>{t('Extension')}</th><th>{t('Price')}</th><th />
                        </tr></thead>
                        <tbody>
                            {rows.map((n) => {
                                const [label, tone] = STATUS[n.status] || [n.status, 'mu'];
                                return (
                                    <tr key={n.id}>
                                        <td data-label={t('Number')}>
                                            <div>
                                                <div className="cca-b6">{n.number}</div>
                                                <div className="cca-xs cca-mut">{n.provider}</div>
                                            </div>
                                        </td>
                                        <td data-label={t('Status')}><Badge tone={tone}>{t(label)}</Badge></td>
                                        <td data-label={t('Seller')}>
                                            {n.shop ? <Who shop={n.shop} sub={n.packageName || ''} />
                                                : <span className="cca-mut">{t('Unassigned')}</span>}
                                        </td>
                                        <td data-label={t('Extension')}>
                                            {n.ext ? <b>{n.ext}</b> : <span className="cca-mut">—</span>}
                                        </td>
                                        <td data-label={t('Price')}>
                                            <div>
                                                <b>{money(n.sale)}</b>
                                                <div className="cca-xs cca-mut">{t('Cost :amount', { amount: money(n.cost) })}</div>
                                            </div>
                                        </td>
                                        <td data-label="">
                                            <div className="cca-acts">
                                                <button type="button" className="cca-btn cca-out cca-s" onClick={() => openEdit(n)}>
                                                    {t('Edit')}
                                                </button>
                                                <button type="button" className="cca-btn cca-ghost cca-s"
                                                    disabled={n.status !== 'available'} aria-label={t('Remove')}
                                                    onClick={() => setRemoving(n)}>
                                                    <AIcon name="trash" size={14} />
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                )}
            </div>

            {preview ? (
                <Modal title={t('What sellers see')}
                    description={t('Only available numbers, never SIP details.')}
                    onClose={() => setPreview(false)}>
                    {available.length === 0 ? <Empty icon="phone" title={t('No numbers free')} /> : (
                        <>
                            {available.length === 1 ? <Alert tone="wr">{t('Only 1 number left')}</Alert> : null}
                            {available.map((n) => (
                                <div className="cca-kv" key={n.id}>
                                    <b>{n.number}</b>
                                    <span>{money(n.sale)} + {money(settings.install)} {t('install')}</span>
                                </div>
                            ))}
                        </>
                    )}
                    <div className="cca-mact">
                        <button type="button" className="cca-btn" onClick={() => setPreview(false)}>{t('Close')}</button>
                    </div>
                </Modal>
            ) : null}

            {editing ? (
                <Modal title={editing === 'new' ? t('Add a new number') : t('Edit number')}
                    onClose={() => setEditing(null)}>
                    {field('number', t('Phone number'), { placeholder: '096XXXXXXXX' })}
                    {field('provider', t('Provider'))}
                    {field('host', t('SIP host'))}
                    {field('username', t('SIP username'))}
                    <label className="cca-f" htmlFor="cca-num-password">{t('SIP password')}</label>
                    <div className="cca-row" style={{ gap: 8 }}>
                        <input id="cca-num-password" className="cca-inp" style={{ flex: 1 }}
                            type={showPass ? 'text' : 'password'} value={form.password}
                            placeholder={editing !== 'new' && editing.hasPassword ? '••••••••' : ''}
                            onChange={(e) => setForm((f) => ({ ...f, password: e.target.value }))} />
                        <button type="button" className="cca-btn cca-out cca-s" aria-label={t('Show password')}
                            onClick={() => setShowPass((v) => !v)}>
                            <AIcon name="eye" size={16} />
                        </button>
                    </div>
                    {errors.password ? <div className="cca-err">{errors.password}</div> : null}
                    <div className="cca-g2e">
                        <div>{field('cost', t('Cost (৳)'), { type: 'number', min: '0' })}</div>
                        <div>{field('sale', t('Sale price (৳)'), { type: 'number', min: '0' })}</div>
                    </div>
                    <div className="cca-mact">
                        <button type="button" className="cca-btn cca-out" onClick={() => setEditing(null)}>{t('Cancel')}</button>
                        <button type="button" className="cca-btn" onClick={save}>{t('Save')}</button>
                    </div>
                </Modal>
            ) : null}

            {removing ? (
                <Confirm title={t('Remove number?')}
                    body={<><b>{removing.number}</b> {t('will be removed from stock.')}</>}
                    confirmLabel={t('Yes, remove')} danger
                    onCancel={() => setRemoving(null)}
                    onConfirm={() => write('delete', `/admin/call-center/number-stock/${removing.id}`, {}, {
                        toast: 'Removed', onSuccess: () => setRemoving(null),
                    })} />
            ) : null}
        </AdminShell>
    );
}
