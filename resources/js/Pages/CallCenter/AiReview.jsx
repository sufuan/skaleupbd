import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { Head, router } from '@inertiajs/react';
import { useState } from 'react';

const CHIPS = ['Correct package handling', 'Tone of voice', 'Needs improvement', 'Courier to blame'];

const RULE_ROWS = [
    { k: 'greeting', label: 'Greeted the customer', sub: 'Salam and shop name at the start of the call' },
    { k: 'confirmed_order', label: 'Confirmed the order', sub: 'Product, quantity and address read back' },
    { k: 'stated_total', label: 'Stated the final total', sub: 'Product price plus delivery charge, clearly' },
    { k: 'delivery_time', label: 'Gave the delivery time', sub: 'Expected delivery day told to the customer' },
    { k: 'polite_close', label: 'Polite closing', sub: 'Thanked the customer at the end' },
];

export default function AiReview({ calls, rules }) {
    const [tab, setTab] = useState('reviews');
    const [sel, setSel] = useState(0);
    const [chips, setChips] = useState([]);
    const [note, setNote] = useState('');
    const [r, setR] = useState(rules);
    const [saving, setSaving] = useState(false);
    const call = calls[sel] || null;

    const toggleChip = (c) => setChips((s) => (s.includes(c) ? s.filter((x) => x !== c) : [...s, c]));
    const saveReview = () => {
        if (!call?.order_id) return;
        const text = [t('Manager review'), ...chips.map((c) => t(c)), note.trim()].filter(Boolean).join(': ');
        router.patch(`/orders/${call.order_id}`, { note: text }, { preserveScroll: true, onSuccess: () => { setNote(''); setChips([]); } });
    };
    const saveRules = () => {
        setSaving(true);
        router.post('/call-center/rules', { rules: r }, { preserveScroll: true, onFinish: () => setSaving(false) });
    };

    return (
        <AppLayout>
            <Head title={t('AI Call Review')} />
            <div>
                <div className="ccx-head">
                    <div>
                        <h1>{t('AI Call Review')}</h1>
                        <p>{t('Score, transcript and coaching for every call.')}</p>
                    </div>
                </div>

                <div className="ccx-tabs">
                    {[['reviews', 'Reviews'], ['scoring', 'Scoring Rules']].map(([k, label]) => (
                        <button key={k} className={tab === k ? 'on' : ''} onClick={() => setTab(k)}>{t(label)}</button>
                    ))}
                </div>

                {tab === 'reviews' && (
                    <div className="ccx-grid2">
                        <div>
                            <div className="ccx-card">
                                <h3>{t('Talked calls')}</h3>
                                {calls.map((c, i) => (
                                    <button key={i} className="ccx-attn" style={{ width: '100%', background: i === sel ? '#F8F7FB' : 'transparent', border: 'none', borderBottom: '1px solid #F3F4F6', cursor: 'pointer', fontFamily: 'inherit', textAlign: 'left', padding: '11px 6px' }}
                                        onClick={() => setSel(i)}>
                                        <span>
                                            <b>{c.phone}</b>
                                            <span>{c.staff || ''} · {c.time} · {c.minutes} {t('min')}</span>
                                        </span>
                                    </button>
                                ))}
                                {calls.length === 0 && <p className="sm mut">{t('No talked calls yet - reviewed calls will appear here.')}</p>}
                            </div>
                            {call && (
                                <div className="ccx-card">
                                    <h3 style={{ marginBottom: 6 }}>{call.phone}</h3>
                                    <p className="sm mut" style={{ marginBottom: 10 }}>{call.staff || ''} · {call.time} · {call.minutes} {t('min')}</p>
                                    <p className="sm" style={{ color: '#92400E', background: '#FFFBEB', border: '1px solid #FDE68A', borderRadius: 9, padding: '10px 12px' }}>
                                        {t('No AI score yet. Scoring starts when call recording and Bangla transcription are connected - the score, checklist and summary will appear here for every call.')}
                                    </p>
                                </div>
                            )}
                        </div>

                        <div className="ccx-card">
                            <h3>{t('Manager review')}</h3>
                            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', marginBottom: 12 }}>
                                {CHIPS.map((c) => (
                                    <button key={c} className={`ccx-chipbtn ${chips.includes(c) ? 'on' : ''}`} onClick={() => toggleChip(c)}>{t(c)}</button>
                                ))}
                            </div>
                            <textarea className="ccx-fld" rows="4" value={note} onChange={(e) => setNote(e.target.value)} placeholder={t('Optional note for the agent')} />
                            <button className="btn pri" style={{ marginTop: 12 }} disabled={!call?.order_id} onClick={saveReview}>{t('Save review')}</button>
                            {!call?.order_id && <p className="sm mut" style={{ marginTop: 8 }}>{t('Pick a call that belongs to an order to save the review on it.')}</p>}
                        </div>
                    </div>
                )}

                {tab === 'scoring' && (
                    <div className="ccx-card">
                        <h3>{t('AI Scoring Rules')}</h3>
                        <p className="sm mut" style={{ marginBottom: 8 }}>{t('Choose what the AI checks on every call. Only the agent\'s handling is scored - a customer\'s concern never lowers the score.')}</p>
                        {RULE_ROWS.map((row) => (
                            <div className="ccx-rule-row" key={row.k}>
                                <span style={{ flex: 1, minWidth: 0 }}>
                                    <b style={{ display: 'block', fontSize: 13.5 }}>{t(row.label)}</b>
                                    <span className="sm mut">{t(row.sub)}</span>
                                </span>
                                <button className={`ccx-toggle ${r[row.k] ? 'on' : ''}`} aria-label={t(row.label)}
                                    onClick={() => setR({ ...r, [row.k]: !r[row.k] })} />
                            </div>
                        ))}
                        <div className="ccx-rule-row">
                            <span style={{ flex: 1, minWidth: 0 }}>
                                <b style={{ display: 'block', fontSize: 13.5 }}>{t('Score the customer\'s concern too')}</b>
                                <span className="sm mut">{t('Off by default: a worried or angry customer is not the agent\'s fault.')}</span>
                            </span>
                            <button className={`ccx-toggle ${r.customer_concern_scored ? 'on' : ''}`} aria-label={t('Score the customer\'s concern too')}
                                onClick={() => setR({ ...r, customer_concern_scored: !r.customer_concern_scored })} />
                        </div>
                        <button className="btn pri" style={{ marginTop: 14 }} disabled={saving} onClick={saveRules}>{saving ? t('Saving...') : t('Save Rules')}</button>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
