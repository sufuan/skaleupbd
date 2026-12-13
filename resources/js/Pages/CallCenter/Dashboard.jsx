import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import CallPanel from '@/Components/CallPanel';
import { fmt } from '../Orders/ui';

export default function Dashboard({ pbx, stats, hours, attention, oldest_waiting, call_balance }) {
    const [callTarget, setCallTarget] = useState(null);
    const [dialNumber, setDialNumber] = useState('');
    const maxBar = Math.max(1, ...hours.map((h) => h.count));
    const talkHours = Math.floor((Number(stats.balance) || 0) * 2.5 / 60);

    return (
        <AppLayout>
            <Head title={t('Call Dashboard')} />
            <div>
                <div className="ccx-head">
                    <div>
                        <h1>{t('Call Dashboard')}</h1>
                        <p>{t('Everything about calls in one place. Today and this week.')}</p>
                    </div>
                    <span className="sp">
                        <Link className="btn pri" href="/call-center/missed" style={{ opacity: stats.pending_callbacks ? 1 : 0.55 }}>
                            {t('Call back')} {stats.pending_callbacks} {t(stats.pending_callbacks === 1 ? 'customer' : 'customers')}
                        </Link>
                    </span>
                </div>

                {!pbx.configured && (
                    <div className="ccx-alert">
                        <span>{t('PBX Call is not configured yet.')}</span>
                        <Link href="/call-center/setup">{t('Configure from Settings')} →</Link>
                    </div>
                )}

                <div className="ccx-stats">
                    <div className="ccx-stat"><span>{t('Calls this week')}</span><b>{stats.calls_week}</b></div>
                    <div className="ccx-stat"><span>{t('Answer rate')}</span><b>{stats.answer_rate}%</b></div>
                    <div className="ccx-stat"><span>{t('Missed')}</span><b>{stats.missed}</b></div>
                    <div className="ccx-stat"><span>{t('Avg AI score')}</span><b>—</b></div>
                    <div className="ccx-stat"><span>{t('Call balance')}</span><b>{fmt(stats.balance)}</b>{call_balance && <span style={{ display: 'block', fontSize: 11.5, color: '#64748B', marginTop: 2 }}>{t('Hold')} {fmt(call_balance.hold)} · {t('Available')} {fmt(call_balance.available)}</span>}</div>
                    <div className="ccx-stat"><span>{t('Minutes remaining')}</span><b>{call_balance?.minutes_remaining ?? 0} {t('min')}</b><span style={{ display: 'block', fontSize: 11.5, color: '#64748B', marginTop: 2 }}>{fmt(call_balance?.rate_per_minute ?? 0)}/{t('min')}</span></div>
                    <div className="ccx-stat"><span>{t('Talked today')}</span><b>{call_balance?.minutes_talked_today ?? 0} {t('min')}</b><span style={{ display: 'block', fontSize: 11.5, color: '#64748B', marginTop: 2 }}>{t('This week')} {call_balance?.minutes_talked_week ?? 0} {t('min')} · {t('This month')} {call_balance?.minutes_talked_month ?? 0} {t('min')}</span></div>
                </div>

                <div className="ccx-card" style={{ maxWidth: 360, marginBottom: 16 }}>
                    <h3>{t('Dial pad')}</h3>
                    <div style={{ position: 'relative', marginBottom: 10 }}>
                        <input className="odx-inp" value={dialNumber} onChange={(e) => setDialNumber(e.target.value.replace(/[^\d+]/g, ''))} placeholder="01XXXXXXXXX" style={{ width: '100%', fontSize: 20, textAlign: 'center' }} />
                        {dialNumber && <button aria-label="Clear number" onClick={() => setDialNumber('')} style={{ position: 'absolute', right: 6, top: '50%', transform: 'translateY(-50%)', background: 'none', border: 'none', fontSize: 18, cursor: 'pointer' }}>×</button>}
                    </div>
                    <div style={{ display: 'grid', gridTemplateColumns: 'repeat(3,1fr)', gap: 8 }}>
                        {['1','2','3','4','5','6','7','8','9','+','0','⌫'].map((k) => (
                            <button key={k} className="btn" style={{ fontSize: 18, padding: '12px 0' }} onClick={() => setDialNumber((v) => k === '⌫' ? v.slice(0, -1) : v + k)}>{k}</button>
                        ))}
                    </div>
                    <button className="btn pri" style={{ width: '100%', marginTop: 10 }} disabled={dialNumber.replace(/\D/g, '').length < 11} onClick={() => setCallTarget({ id: null, invoice: null, name: '', phone: dialNumber })}>{t('Call')}</button>
                    <p className="sm mut" style={{ marginTop: 8 }}>{t('Minutes remaining')}: <b>{call_balance?.minutes_remaining ?? 0} {t('min')}</b> · {t('Talked today')}: {call_balance?.minutes_talked_today ?? 0} {t('min')}</p>
                </div>

                <div className="ccx-grid2">
                    <div className="ccx-card">
                        <h3>{t('Calls by hour')}</h3>
                        <div className="ccx-bars">
                            {hours.map((h) => (
                                <div key={h.label} className={`ccx-bar ${h.peak ? 'peak' : ''}`} title={`${h.count}`}>
                                    <i style={{ height: `${Math.max(4, (h.count / maxBar) * 100)}%` }} />
                                    <span>{h.label}</span>
                                </div>
                            ))}
                        </div>
                        {stats.calls_week === 0 && <p className="sm mut" style={{ marginTop: 8 }}>{t('No calls yet - the chart fills up as calls are logged.')}</p>}
                    </div>

                    <div className="ccx-card">
                        <h3>{t('Needs attention today')}</h3>
                        {stats.pending_callbacks > 0 ? (
                            <div className="ccx-attn">
                                <span style={{ minWidth: 0 }}>
                                    <b>{stats.pending_callbacks} {t('customers waiting for call back')}</b>
                                    <span>{t('Oldest')}: {oldest_waiting}</span>
                                </span>
                                <Link className="btn" href="/call-center/missed">{t('Open')}</Link>
                            </div>
                        ) : (
                            <div className="ccx-attn">
                                <span><b>{t('No one is waiting for a call back')}</b><span>{t('Missed calls will appear here.')}</span></span>
                            </div>
                        )}
                        {attention.map((a) => (
                            <div className="ccx-attn" key={a.phone}>
                                <span style={{ minWidth: 0 }}>
                                    <b>{a.name || a.phone}</b>
                                    <span>{a.phone} · {t('waiting')} {a.waiting}</span>
                                </span>
                                <button className="btn" onClick={() => setCallTarget({ id: a.order_id, invoice: a.invoice, name: a.name, phone: a.phone })}>{t('Call back')}</button>
                            </div>
                        ))}
                        <div className="ccx-attn">
                            <span>
                                <b>{t('Call balance')} {fmt(stats.balance)}</b>
                                <span>{t('About')} {talkHours} {t('hours of outgoing talk time')}</span>
                                {call_balance && <span style={{ display: 'block' }}>{t('Hold')} {fmt(call_balance.hold)} · {t('Available')} {fmt(call_balance.available)}</span>}
                            </span>
                            <Link className="btn" href="/call-center/setup">{t('Top up')}</Link>
                        </div>
                    </div>
                </div>
            </div>
            {callTarget && <CallPanel target={callTarget} onClose={() => setCallTarget(null)} />}
        </AppLayout>
    );
}
