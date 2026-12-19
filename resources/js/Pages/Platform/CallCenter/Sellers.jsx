import { useMemo, useState } from 'react';
import { t } from '@/lib/i18n';
import { d, isBn, money } from '@/Components/CallCenter/helpers';
import { validateMinuteAdjustment, validatePackageChangeStaffLimit } from '@/Components/CallCenter/callCenterLogic';
import AdminShell, { AIcon, Badge, Confirm, Empty, Modal, PageHeader, Stat, Tabs, Who, useWrite } from './AdminShell';

const STEP_LABELS = ['Package', 'Number', 'Staff', 'Minutes', 'Test call'];

export function sellerState(s) {
    const done = (s.setup || []).filter(Boolean).length;
    if (s.suspended) return ['Suspended', 'er'];
    if (s.due) return ['Fee due', 'er'];
    if (s.requestedNumber) return ['Awaiting number', 'wr'];
    if (!s.package) return ['Not started', 'mu'];
    if (done < 5) return ['Setting up', 'in'];
    return ['Active', 'ok'];
}
const isActive = (s) => !s.suspended && !s.due && (s.setup || []).every(Boolean) && (s.setup || []).length === 5;
const isLow = (s) => s.ever && Number(s.minutes) < 30;

export default function Sellers({ counts = {}, sellers = [], packages = [] }) {
    const [q, setQ] = useState('');
    const [filter, setFilter] = useState('all');
    const [detail, setDetail] = useState(null);
    const [sub, setSub] = useState(null); // adjust | fee | suspend | release | package
    const [adjMinutes, setAdjMinutes] = useState('');
    const [adjReason, setAdjReason] = useState('');
    const [adjErrors, setAdjErrors] = useState({});
    const [chosenPkg, setChosenPkg] = useState(null);
    const [pkgError, setPkgError] = useState('');
    const write = useWrite();

    // Keep detail in sync with fresh props after a write.
    const seller = detail ? sellers.find((s) => s.id === detail.id) || detail : null;

    const rows = useMemo(() => sellers.filter((s) => {
        const hay = `${s.shop} ${s.owner} ${s.phone}`.toLowerCase();
        if (q && !hay.includes(q.toLowerCase())) return false;
        if (filter === 'active') return isActive(s);
        if (filter === 'setting') return (s.setup || []).filter(Boolean).length < 5;
        if (filter === 'low') return isLow(s);
        if (filter === 'due') return !!s.due;
        if (filter === 'suspended') return !!s.suspended;
        return true;
    }), [sellers, q, filter]);

    const act = (path, data, toast, backToDetail = true) => write('post',
        `/admin/call-center/sellers/${seller.id}/${path}`, data || {}, {
            toast,
            onSuccess: () => setSub(backToDetail ? null : sub),
        });

    const saveAdjust = () => {
        const errors = {};
        const res = validateMinuteAdjustment(seller.minutes, adjMinutes);
        if (!res.ok) {
            errors.minutes = res.reason === 'Resulting minutes cannot be negative'
                ? t('Balance would go negative')
                : t('Enter a non-zero number');
        }
        if (!adjReason.trim()) {
            errors.reason = t('Add a reason');
        }
        if (Object.keys(errors).length > 0) {
            setAdjErrors(errors);
            return;
        }
        setAdjErrors({});
        act('adjust-minutes', { minutes: Number(adjMinutes), reason: adjReason.trim() }, 'Balance updated');
    };

    const savePackage = () => {
        const pkg = packages.find((p) => p.id === chosenPkg);
        const res = validatePackageChangeStaffLimit(seller.staff, pkg?.staffLimit);
        if (!res.ok) {
            setPkgError(isBn()
                ? `এই সেলারের ${d(seller.staff)} জন স্টাফ আছে, এই প্যাকেজে সীমা ${d(pkg.staffLimit)}`
                : t('Seller has more staff than this package allows'));
            return;
        }
        act('change-package', { package_id: chosenPkg }, 'Package changed');
    };

    const numberCell = (s) => {
        if (s.mode === 'shared') return t('Shared');
        if (s.number) return <b>{s.number}</b>;
        if (s.requestedNumber) return <span className="cca-mut">{s.requestedNumber} ({t('pending')})</span>;
        return <span className="cca-mut">—</span>;
    };

    return (
        <AdminShell page="sellers" counts={counts}>
            <PageHeader title={t('Seller Accounts')}
                subtitle={t('Package, number, minutes and status')} />
            <div className="cca-grid4">
                <Stat label={t('Sellers')} icon="users" value={d(sellers.length)} />
                <Stat label={t('Active')} icon="check" value={d(sellers.filter(isActive).length)} />
                <Stat label={t('Fee overdue')} icon="alert" value={d(sellers.filter((s) => s.due).length)} />
                <Stat label={t('Low minutes')} icon="clock" value={d(sellers.filter(isLow).length)}
                    footer={t('under 30 min')} />
            </div>

            <div className="cca-tw">
                <div className="cca-twh">
                    <input className="cca-inp cca-search" value={q} placeholder={t('Name or phone')}
                        onChange={(e) => setQ(e.target.value)} />
                    <Tabs value={filter} onChange={setFilter} items={[
                        ['all', t('All')], ['active', t('Active')], ['setting', t('Setting up')],
                        ['low', t('Low')], ['due', t('Due')], ['suspended', t('Suspended')],
                    ]} />
                </div>
                {rows.length === 0 ? <Empty icon="search" title={t('No sellers found')} /> : (
                    <table className="cca-tbl">
                        <thead><tr>
                            <th>{t('Seller')}</th><th>{t('Package')}</th><th>{t('Number')}</th>
                            <th>{t('Setup')}</th><th>{t('Minutes')}</th><th>{t('Status')}</th><th />
                        </tr></thead>
                        <tbody>
                            {rows.map((s) => {
                                const [label, tone] = sellerState(s);
                                const done = (s.setup || []).filter(Boolean).length;
                                return (
                                    <tr key={s.id}>
                                        <td data-label={t('Seller')}><Who shop={s.shop} sub={s.owner} /></td>
                                        <td data-label={t('Package')}>
                                            {s.package ? (
                                                <div>
                                                    <div className="cca-b6">{t(s.package.name)}</div>
                                                    <div className="cca-xs cca-mut">{d(s.staff)}/{d(s.package.staffLimit)} {t('staff')}</div>
                                                </div>
                                            ) : <span className="cca-mut">—</span>}
                                        </td>
                                        <td data-label={t('Number')}>{numberCell(s)}</td>
                                        <td data-label={t('Setup')}>
                                            <div style={{ minWidth: 90 }}>
                                                <div className="cca-xs">{d(done)}/{d(5)}</div>
                                                <div className="cca-stp">
                                                    {[0, 1, 2, 3, 4].map((i) => (
                                                        <i key={i} className={s.setup?.[i] ? 'cca-d' : ''} />
                                                    ))}
                                                </div>
                                            </div>
                                        </td>
                                        <td data-label={t('Minutes')}>
                                            {s.ever ? (
                                                <span className="cca-row" style={{ gap: 6 }}>
                                                    <b>{d(s.minutes)}</b>
                                                    {isLow(s) ? <Badge tone="wr">{t('Low')}</Badge> : null}
                                                </span>
                                            ) : <span className="cca-mut">—</span>}
                                        </td>
                                        <td data-label={t('Status')}><Badge tone={tone}>{t(label)}</Badge></td>
                                        <td data-label="">
                                            <div className="cca-acts">
                                                <button type="button" className="cca-btn cca-out cca-s"
                                                    onClick={() => { setDetail(s); setSub(null); }}>
                                                    {t('Details')}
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

            {seller && !sub ? (
                <Modal wide onClose={() => setDetail(null)} title={null}>
                    <div className="cca-row cca-spb">
                        <Who shop={seller.shop} sub={`${seller.owner} · ${seller.phone}`} />
                        <Badge tone={sellerState(seller)[1]}>{t(sellerState(seller)[0])}</Badge>
                    </div>
                    <div className="cca-g2e">
                        <div className="cca-brk">
                            <div className="cca-b6">{t('Setup progress')}</div>
                            {STEP_LABELS.map((label, i) => (
                                <div className="cca-kv" key={label}>
                                    <span>{t(label)}</span>
                                    {seller.setup?.[i]
                                        ? <Badge tone="ok">{t('Done')}</Badge>
                                        : <Badge tone="mu">{t('Pending step')}</Badge>}
                                </div>
                            ))}
                        </div>
                        <div className="cca-brk">
                            <div className="cca-b6">{t('Account')}</div>
                            <div className="cca-kv"><span>{t('Package')}</span>
                                <span>{seller.package ? `${t(seller.package.name)} · ${money(seller.package.price)}` : '—'}</span></div>
                            <div className="cca-kv"><span>{t('Number')}</span>
                                <span>{seller.mode === 'shared' ? t('Shared')
                                    : seller.number ? `${seller.number} (ext ${seller.ext || ''})` : '—'}</span></div>
                            <div className="cca-kv"><span>{t('Staff')}</span>
                                <span>{d(seller.staff)}{seller.package ? `/${d(seller.package.staffLimit)}` : ''}</span></div>
                            <div className="cca-kv"><span>{t('Balance')}</span>
                                <b>{d(seller.minutes)} {t('min')}</b></div>
                            <div className="cca-kv"><span>{t('Late time')}</span>
                                <span>{d(seller.late)} {t('min')}</span></div>
                            <div className="cca-kv"><span>{t('Next fee')}</span>
                                <span>{seller.renewDays > 0
                                    ? t(':count days', { count: d(seller.renewDays) })
                                    : seller.package ? t('Overdue') : '—'}</span></div>
                        </div>
                    </div>
                    {seller.package && seller.usage?.calls > 0 ? (
                        <div className="cca-brk">
                            <div className="cca-b6">{t('Last 7 days')}</div>
                            <div className="cca-g2e">
                                <div>
                                    <div className="cca-kv"><span>{t('Calls')}</span><b>{d(seller.usage.calls)}</b></div>
                                    <div className="cca-kv"><span>{t('Minutes used')}</span><b>{d(seller.usage.used)}</b></div>
                                </div>
                                <div>
                                    <div className="cca-kv"><span>{t('Not called')}</span><b>{d(seller.usage.notCalled)}</b></div>
                                    <div className="cca-kv"><span>{t('Late rate')}</span><b>{d(seller.usage.latePct)}%</b></div>
                                </div>
                            </div>
                        </div>
                    ) : null}
                    <div className="cca-row" style={{ marginTop: 16 }}>
                        {(seller.ever || seller.package) ? (
                            <button type="button" className="cca-btn cca-out cca-s" onClick={() => {
                                setAdjMinutes(''); setAdjReason(''); setAdjErrors({}); setSub('adjust');
                            }}>{t('Adjust minutes')}</button>
                        ) : null}
                        {seller.package ? (
                            <button type="button" className="cca-btn cca-out cca-s" onClick={() => setSub('fee')}>
                                {seller.due ? t('Mark fee paid') : t('Mark fee overdue')}
                            </button>
                        ) : null}
                        {seller.package ? (
                            <button type="button" className="cca-btn cca-out cca-s" onClick={() => {
                                setChosenPkg(seller.package.id); setPkgError(''); setSub('package');
                            }}>{t('Change package')}</button>
                        ) : null}
                        {seller.number ? (
                            <button type="button" className="cca-btn cca-out cca-s" onClick={() => setSub('release')}>
                                {t('Release number')}
                            </button>
                        ) : null}
                        {seller.package ? (seller.suspended ? (
                            <button type="button" className="cca-btn cca-s" onClick={() => setSub('activate')}>
                                {t('Activate')}
                            </button>
                        ) : (
                            <button type="button" className="cca-btn cca-des cca-s" onClick={() => setSub('suspend')}>
                                {t('Suspend')}
                            </button>
                        )) : null}
                    </div>
                    <div className="cca-mact">
                        <button type="button" className="cca-btn" onClick={() => setDetail(null)}>{t('Close')}</button>
                    </div>
                </Modal>
            ) : null}

            {seller && sub === 'adjust' ? (
                <Modal title={`${seller.shop}: ${t('Adjust minutes')}`}
                    description={t('Now: :minutes min. Positive adds, negative removes.', { minutes: d(seller.minutes) })}
                    onClose={() => setSub(null)}>
                    <label className="cca-f" htmlFor="cca-adj-min">{t('How many minutes')}</label>
                    <input id="cca-adj-min" className="cca-inp" type="number" value={adjMinutes}
                        onChange={(e) => setAdjMinutes(e.target.value)} />
                    {adjErrors.minutes ? <div className="cca-err">{adjErrors.minutes}</div> : null}
                    <label className="cca-f" htmlFor="cca-adj-reason">{t('Reason (required)')}</label>
                    <input id="cca-adj-reason" className="cca-inp" value={adjReason}
                        placeholder={t('e.g. cash payment, refund')}
                        onChange={(e) => setAdjReason(e.target.value)} />
                    {adjErrors.reason ? <div className="cca-err">{adjErrors.reason}</div> : null}
                    <div className="cca-mact">
                        <button type="button" className="cca-btn cca-out" onClick={() => setSub(null)}>{t('Cancel')}</button>
                        <button type="button" className="cca-btn" onClick={saveAdjust}>{t('Save')}</button>
                    </div>
                </Modal>
            ) : null}

            {seller && sub === 'fee' ? (
                <Confirm
                    title={seller.due ? t('Mark fee paid?') : t('Mark fee overdue?')}
                    body={seller.due ? t('Calls resume.') : t('Calls stop. Reports stay viewable.')}
                    confirmLabel={t('Yes')} danger={!seller.due}
                    onCancel={() => setSub(null)}
                    onConfirm={() => act(seller.due ? 'fee-paid' : 'fee-due', {}, 'Updated')} />
            ) : null}

            {seller && sub === 'suspend' ? (
                <Confirm title={t('Suspend?')}
                    body={<><b>{seller.shop}</b> {t('can no longer call.')}</>}
                    confirmLabel={t('Yes, suspend')} danger
                    onCancel={() => setSub(null)}
                    onConfirm={() => act('suspend', {}, 'Status changed')} />
            ) : null}

            {seller && sub === 'activate' ? (
                <Confirm title={t('Reactivate?')}
                    body={<><b>{seller.shop}</b> {t('can call again.')}</>}
                    confirmLabel={t('Yes, activate')}
                    onCancel={() => setSub(null)}
                    onConfirm={() => act('activate', {}, 'Status changed')} />
            ) : null}

            {seller && sub === 'release' ? (
                <Confirm title={t('Release the number?')}
                    body={isBn()
                        ? <><b>{seller.number}</b> {seller.shop}-এর কাছ থেকে নিয়ে আবার খালি করা হবে। সেলারকে নম্বরের ধাপে ফিরতে হবে।</>
                        : <><b>{seller.number}</b> {t('is taken back and made available. The seller returns to the number step.')}</>}
                    confirmLabel={t('Yes, release')} danger
                    onCancel={() => setSub(null)}
                    onConfirm={() => act('release-number', {}, 'Number released')} />
            ) : null}

            {seller && sub === 'package' ? (
                <Modal title={t('Change package')} description={seller.shop} onClose={() => setSub(null)}>
                    {packages.map((p) => (
                        <label className="cca-kv" key={p.id} style={{ cursor: 'pointer' }}>
                            <span className="cca-row" style={{ gap: 8 }}>
                                <input type="radio" name="cca-pkg" checked={chosenPkg === p.id}
                                    onChange={() => { setChosenPkg(p.id); setPkgError(''); }} />
                                <b>{t(p.name)}</b> · {money(p.price)} · {d(p.staffLimit)} {t('staff')}
                            </span>
                        </label>
                    ))}
                    {pkgError ? <div className="cca-err">{pkgError}</div> : null}
                    <div className="cca-mact">
                        <button type="button" className="cca-btn cca-out" onClick={() => setSub(null)}>{t('Cancel')}</button>
                        <button type="button" className="cca-btn" onClick={savePackage}>{t('Save')}</button>
                    </div>
                </Modal>
            ) : null}
        </AdminShell>
    );
}
