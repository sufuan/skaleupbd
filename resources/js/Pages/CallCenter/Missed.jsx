import { useEffect, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import CallCenterShell, { useCallCenter } from '@/Components/CallCenter/CallCenterShell';
import { AlertBox, Badge, Card, EmptyState, Icon, Modal, PageHeader } from '@/Components/CallCenter/Primitives';
import { ago, d, normalizeBdPhone } from '@/Components/CallCenter/helpers';
import { V5Icons } from '@/Components/CallCenter/V5Phone';
import { t } from '@/lib/i18n';

const RESULT_OPTIONS = [
    ['done', 'Talked (resolved)', 'Will be removed from the list'],
    ['not_interested', 'Not interested', 'Will be removed from the list'],
    ['later', 'Call again later', 'Will stay in the list'],
    ['wrong_number', 'Wrong number', 'Will be removed from the list'],
];

function NoteResultModal({ callbackId, onClose }) {
    const [picked, setPicked] = useState('');
    const [err, setErr] = useState('');
    const [busy, setBusy] = useState(false);

    const save = () => {
        if (!picked) {
            setErr(t('Please pick one'));
            return;
        }
        setErr('');
        setBusy(true);
        router.post(
            `/call-center/missed/${callbackId}/result`,
            { result: picked },
            {
                preserveScroll: true,
                onSuccess: () => onClose(),
                onError: (e) => setErr(e?.result || t('Please pick one')),
                onFinish: () => setBusy(false),
            }
        );
    };

    return (
        <Modal
            title={t('What happened?')}
            description={t('Pick one')}
            onClose={busy ? undefined : onClose}
        >
            <div style={{ display: 'grid', gap: 10 }}>
                {RESULT_OPTIONS.map(([val, titleKey, descKey]) => (
                    <label
                        key={val}
                        className={`cc2-rc ${picked === val ? 'on' : ''}`}
                        onClick={() => {
                            setPicked(val);
                            if (err) setErr('');
                        }}
                    >
                        <input
                            type="radio"
                            name="missed_result"
                            value={val}
                            checked={picked === val}
                            onChange={() => setPicked(val)}
                        />
                        <b>{t(titleKey)}</b>
                        <div className="cc2-xs cc2-mut">{t(descKey)}</div>
                    </label>
                ))}
            </div>
            {err ? <div className="cc2-err" role="alert">{err}</div> : null}
            <div className="cc2-mact">
                <button type="button" className="cc2-btn out" disabled={busy} onClick={onClose}>
                    {t('Cancel')}
                </button>
                <button type="button" className="cc2-btn" disabled={busy} onClick={save}>
                    {t('Save')}
                </button>
            </div>
        </Modal>
    );
}

function MissedBody({ rows: propRows = [] }) {
    const { startCall, shell, notify } = useCallCenter();
    const [rows, setRows] = useState(propRows);
    const [activeModalId, setActiveModalId] = useState(null);

    useEffect(() => {
        setRows(propRows);
    }, [propRows]);

    const handlePreviewSaved = (callbackId, result) => {
        if (result !== 'later') {
            setRows((prev) => prev.filter((x) => x.id !== callbackId));
        }
        notify(t('Saved'));
    };

    return (
        <>
            <PageHeader
                title={t('Missed Calls')}
                subtitle={t('Callback list for incoming calls nobody answered.')}
            />

            {shell.block_reason ? (
                <AlertBox tone="wr" icon="alert">{shell.block_reason}</AlertBox>
            ) : null}

            {rows.length === 0 ? (
                <Card>
                    <EmptyState icon="check" title={t('Everyone has been reached')} />
                </Card>
            ) : (
                <div className="cc2-tw">
                    {rows.map((m, idx) => {
                        const waNum = normalizeBdPhone(m.phone || '');
                        return (
                            <div key={m.id || `${m.phone}-${idx}`} className="cc2-list-row cc2-row cc2-spb">
                                <div>
                                    <b>{m.name}</b> <Badge tone="er">{t('Callback due')}</Badge>
                                    <div className="cc2-sm cc2-mut" style={{ marginTop: 3 }}>
                                        {m.phone} · {d(m.tries)} {t('tries')} · {ago(m.ago_minutes ?? 0)}
                                        {m.invoice ? (
                                            <>
                                                {' · '}
                                                {m.order_id ? (
                                                    <Link href={`/orders/${m.order_id}`} style={{ textDecoration: 'none' }}>
                                                        <Badge tone="mu">{m.invoice}</Badge>
                                                    </Link>
                                                ) : (
                                                    <Badge tone="mu">{m.invoice}</Badge>
                                                )}
                                            </>
                                        ) : null}
                                    </div>
                                </div>
                                <div className="cc2-row">
                                    <button
                                        type="button"
                                        className="cc2-btn"
                                        disabled={!!shell.block_reason}
                                        onClick={() => startCall({
                                            phone: m.phone,
                                            name: m.name,
                                            orderId: m.order_id,
                                            invoice: m.invoice || '',
                                            missedCallbackId: m.id || null,
                                        })}
                                    >
                                        <Icon name="phone" size={15} /> {t('Call')}
                                    </button>
                                    {waNum ? (
                                        <a
                                            className="cc2-wa-btn"
                                            href={`https://wa.me/88${waNum}`}
                                            target="_blank"
                                            rel="noreferrer"
                                            aria-label={`${t('WhatsApp')} ${m.name}`}
                                        >
                                            {V5Icons.wa} {t('WhatsApp')}
                                        </a>
                                    ) : null}
                                    {m.id ? (
                                        <button
                                            type="button"
                                            className="cc2-btn out"
                                            onClick={() => setActiveModalId(m.id)}
                                        >
                                            {t('Note result')}
                                        </button>
                                    ) : null}
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}

            {activeModalId ? (
                <NoteResultModal
                    callbackId={activeModalId}
                    onSaved={handlePreviewSaved}
                    onClose={() => setActiveModalId(null)}
                />
            ) : null}
        </>
    );
}

export default function Missed({ shell = {}, rows = [] }) {
    return (
        <CallCenterShell title={t('Missed Calls')} shell={shell}>
            <MissedBody rows={rows} />
        </CallCenterShell>
    );
}
