import { useMemo, useState } from 'react';
import { t } from '@/lib/i18n';
import { ago, d, isBn, money } from '@/Components/CallCenter/helpers';
import { findDuplicateTrxIds, hasAmountMismatch } from '@/Components/CallCenter/callCenterLogic';
import AdminShell, { Alert, Badge, Empty, Modal, PageHeader, Tabs, Who, useCcaToast, useWrite } from './AdminShell';

const KIND_LABEL = { package: 'Package', number: 'Own number', minutes: 'Minutes', renewal: 'Renewal' };
const STATUS = {
    pending: ['Pending', 'wr'],
    approved: ['Approved', 'ok'],
    rejected: ['Rejected', 'er'],
};

function effectText(p, bonus) {
    const meta = p.meta || {};
    if (p.kind === 'package') {
        return t(':shop gets :name package (:staff staff)', {
            shop: p.shop, name: meta.packageName || '', staff: d(meta.staffLimit),
        });
    }
    if (p.kind === 'number') return t(':shop gets number :number', { shop: p.shop, number: meta.number || '' });
    if (p.kind === 'minutes') {
        const oldBal = Number(p.balanceMinutes) || 0;
        const add = (Number(meta.minutes) || 0) + (Number(bonus) || 0);
        return isBn()
            ? `${p.shop}-এর ব্যালেন্সে ${d(add)} মিনিট যোগ হবে (${d(oldBal)} → ${d(oldBal + add)})`
            : `${p.shop} balance gets ${add} min added (${oldBal} → ${oldBal + add})`;
    }
    return isBn()
        ? `${p.shop}-এর মাসিক ফি পরিশোধ ধরা হবে, কল আবার চালু হবে ও ৩০ দিন বাড়বে`
        : `${p.shop} fee marked paid, calls resume, +30 days`;
}

export default function Approvals({ counts = {}, payments = [] }) {
    const [status, setStatus] = useState('pending');
    const [kind, setKind] = useState('all');
    const [review, setReview] = useState(null);
    const [rejecting, setRejecting] = useState(false);
    const [extension, setExtension] = useState('');
    const [bonus, setBonus] = useState(0);
    const [reason, setReason] = useState('');
    const [extError, setExtError] = useState('');
    const [reasonError, setReasonError] = useState('');
    const write = useWrite();
    const notify = useCcaToast();

    const dupSet = useMemo(() => new Set(findDuplicateTrxIds(payments)), [payments]);
    const pendingCount = payments.filter((p) => p.status === 'pending').length;
    const rows = useMemo(() => payments
        .filter((p) => (status === 'all' || p.status === status) && (kind === 'all' || p.kind === kind))
        .sort((a, b) => (a.status === 'pending' ? 0 : 1) - (b.status === 'pending' ? 0 : 1) || a.agoMin - b.agoMin),
    [payments, status, kind]);

    const openReview = (p) => {
        if (p.status !== 'pending') { notify(t('Already handled'), true); return; }
        setReview(p); setRejecting(false); setExtension(p.meta?.extension || '');
        setBonus(0); setReason(''); setExtError(''); setReasonError('');
    };

    const approve = () => {
        if (review.kind === 'number' && !/^\d{3,6}$/.test(extension.trim())) {
            setExtError(t('Enter a 3-6 digit extension')); return;
        }
        const data = review.kind === 'number'
            ? { extension: extension.trim() }
            : review.kind === 'minutes'
                ? { bonus_minutes: Math.max(0, parseInt(bonus, 10) || 0) }
                : {};
        write('post', `/admin/call-center/approvals/${review.id}/approve`, data, {
            toast: 'Approved, the seller sees it right away',
            onSuccess: () => setReview(null),
            onError: (errors) => { if (errors?.extension) setExtError(errors.extension); },
        });
    };

    const reject = () => {
        if (!reason.trim()) { setReasonError(t('Please add a reason')); return; }
        write('post', `/admin/call-center/approvals/${review.id}/reject`, { reason: reason.trim() }, {
            toast: 'Payment rejected',
            onSuccess: () => { setReview(null); setRejecting(false); },
        });
    };

    const mismatch = review && hasAmountMismatch({ paid: review.amount, expected: review.expected });
    const isDuplicateReview = review && (review.duplicate || dupSet.has(String(review.trx || '').trim().toUpperCase()));

    return (
        <AdminShell page="approvals" counts={counts}>
            <PageHeader title={t('Approvals')}
                subtitle={t('All seller payments in one place. Verify, then approve.')} />
            <div className="cca-tabsrow">
                <Tabs value={status} onChange={setStatus} items={[
                    ['pending', `${t('Pending')} ${d(pendingCount)}`],
                    ['approved', t('Approved')],
                    ['rejected', t('Rejected')],
                    ['all', t('All')],
                ]} />
                <Tabs value={kind} onChange={setKind} items={[
                    ['all', t('All types')],
                    ['package', t('Package')],
                    ['number', t('Own number')],
                    ['minutes', t('Minutes')],
                    ['renewal', t('Renewal')],
                ]} />
            </div>

            <div className="cca-tw">
                {rows.length === 0 ? <Empty icon="check" title={t('Nothing here')} /> : (
                    <table className="cca-tbl">
                        <thead><tr>
                            <th>{t('Seller')}</th><th>{t('For')}</th><th>{t('Amount')}</th>
                            <th>{t('Payment')}</th><th>{t('Status')}</th><th />
                        </tr></thead>
                        <tbody>
                            {rows.map((p) => {
                                const [label, tone] = STATUS[p.status] || [p.status, 'mu'];
                                const differs = p.status === 'pending' && hasAmountMismatch({ paid: p.amount, expected: p.expected });
                                const isDup = p.duplicate || dupSet.has(String(p.trx || '').trim().toUpperCase());
                                return (
                                    <tr key={p.id}>
                                        <td data-label={t('Seller')}><Who shop={p.shop} sub={p.owner} /></td>
                                        <td data-label={t('For')}>
                                            <div>
                                                <div className="cca-b6">{p.title}</div>
                                                <div className="cca-xs cca-mut">{t(KIND_LABEL[p.kind] || p.kind)} · {ago(p.agoMin)}</div>
                                            </div>
                                        </td>
                                        <td data-label={t('Amount')}>
                                            <div>
                                                <b>{money(p.amount)}</b>
                                                {differs ? <div className="cca-xs cca-mut">{t('Expected :amount', { amount: money(p.expected) })}</div> : null}
                                            </div>
                                        </td>
                                        <td data-label={t('Payment')}>
                                            <div className="cca-xs">
                                                <div><b>{p.method}</b> · {p.from}</div>
                                                <div>TrxID: <b>{p.trx}</b></div>
                                                {p.status === 'pending' ? (
                                                    <div className="cca-row" style={{ gap: 4, marginTop: 4 }}>
                                                        {differs
                                                            ? <Badge tone="er">{t('Amount differs')}</Badge>
                                                            : <Badge tone="ok">{t('Amount OK')}</Badge>}
                                                        {isDup ? <Badge tone="er">{t('Duplicate TrxID')}</Badge> : null}
                                                    </div>
                                                ) : null}
                                            </div>
                                        </td>
                                        <td data-label={t('Status')}>
                                            <div>
                                                <Badge tone={tone}>{t(label)}</Badge>
                                                {p.rejectReason ? <div className="cca-xs cca-mut" style={{ marginTop: 4 }}>{p.rejectReason}</div> : null}
                                            </div>
                                        </td>
                                        <td data-label="">
                                            {p.status === 'pending' ? (
                                                <div className="cca-acts">
                                                    <button type="button" className="cca-btn cca-s" onClick={() => openReview(p)}>
                                                        {t('Review payment')}
                                                    </button>
                                                </div>
                                            ) : null}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                )}
            </div>

            {review && !rejecting ? (
                <Modal title={t('Verify payment')} description={`${review.shop} · ${review.title}`}
                    onClose={() => setReview(null)}>
                    <div className="cca-brk">
                        <div className="cca-kv"><span>{t('Amount')}</span><b>{money(review.amount)}</b></div>
                        <div className="cca-kv"><span>{t('Expected')}</span><span>{money(review.expected)}</span></div>
                        <div className="cca-kv"><span>{review.method}</span><span>{review.from}</span></div>
                        <div className="cca-kv"><span>TrxID</span><b>{review.trx}</b></div>
                    </div>
                    <div style={{ marginTop: 12 }}>
                        {mismatch ? <Alert>{t('Amount does not match. Check in the bKash/Nagad app.')}</Alert> : null}
                        {isDuplicateReview ? <Alert>{t('This TrxID was used before.')}</Alert> : null}
                    </div>
                    <p className="cca-sm">{effectText(review, bonus)}</p>
                    {review.kind === 'number' ? (
                        <>
                            <label className="cca-f" htmlFor="cca-ext">{t('SIP extension (number ↔ seller mapping)')}</label>
                            <input id="cca-ext" className="cca-inp" value={extension} placeholder="1003"
                                onChange={(e) => { setExtension(e.target.value); setExtError(''); }} />
                            {extError ? <div className="cca-err">{extError}</div> : null}
                        </>
                    ) : null}
                    {review.kind === 'minutes' ? (
                        <>
                            <label className="cca-f" htmlFor="cca-bonus">{t('Bonus minutes (optional)')}</label>
                            <input id="cca-bonus" className="cca-inp" type="number" min="0" value={bonus}
                                onChange={(e) => setBonus(e.target.value)} />
                        </>
                    ) : null}
                    <div className="cca-mact">
                        <button type="button" className="cca-btn cca-out" onClick={() => setRejecting(true)}>{t('Reject')}</button>
                        <button type="button" className="cca-btn cca-ghost" onClick={() => setReview(null)}>{t('Back')}</button>
                        <button type="button" className="cca-btn" onClick={approve}>{t('Approve')}</button>
                    </div>
                </Modal>
            ) : null}

            {review && rejecting ? (
                <Modal title={t('Reason for rejecting')} description={t('The seller will see this.')}
                    onClose={() => setRejecting(false)}>
                    <input className="cca-inp" value={reason} placeholder={t('e.g. Transaction ID did not match')}
                        onChange={(e) => { setReason(e.target.value); setReasonError(''); }} />
                    {reasonError ? <div className="cca-err">{reasonError}</div> : null}
                    <div className="cca-mact">
                        <button type="button" className="cca-btn cca-out" onClick={() => setRejecting(false)}>{t('Back')}</button>
                        <button type="button" className="cca-btn cca-des" onClick={reject}>{t('Reject')}</button>
                    </div>
                </Modal>
            ) : null}
        </AdminShell>
    );
}
