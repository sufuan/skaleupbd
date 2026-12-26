import { useEffect, useState } from 'react';
import { Link, useForm, usePage } from '@inertiajs/react';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { ArrowUpRight, CheckCircle2, MessageSquareText, PlugZap, Send, Wallet } from 'lucide-react';
import SmartSecretInput from '@/Components/SmartSecretInput';

export default function SmsOtpPanel({ ms }) {
    const isPlatform = Boolean(usePage().props?.isPlatform);
    const rateConfigured = Boolean(ms?.platform_rate_configured);
    const platformRateBdt = Number(ms?.platform_rate_paisa ?? 0) / 100;
    const initialMode = ms?.channel_mode === 'platform' ? 'platform' : 'own';

    const blank = {
        channel_mode: initialMode,
        cap_day: ms?.cap_day ?? 1,
        cap_week: ms?.cap_week ?? 3,
        add_balance: '',
        provider: ms?.provider || 'nishchit',
        mode: ms?.mode === 'live' ? 'live' : 'demo',
        sender_id: ms?.sender_id ?? '',
        api_key: '',
        webhook_secret: '',
    };
    const form = useForm(blank);
    useEffect(() => {
        form.setData(blank);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [ms?.channel_mode, ms?.cap_day, ms?.cap_week, ms?.provider, ms?.mode, ms?.sender_id, ms?.balance, ms?.platform_rate_paisa]);

    const isScalenowMode = form.data.channel_mode === 'platform';
    const [check, setCheck] = useState(null);
    const runCheck = async () => {
        setCheck({ busy: true });
        const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
        try {
            const res = await fetch('/settings/sms-check', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': token,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ key: form.data.api_key || '' }),
            });
            setCheck(await res.json());
        } catch {
            setCheck({ ok: false, error: t('Check failed - try again') });
        }
    };

    const test = useForm({ phone: '', message: 'Scalenow Bd test SMS' });
    const isConnected = !isScalenowMode && (check && !check.busy ? Boolean(check.ok) : Boolean(ms?.has_key));
    const walletSummary = ms?.wallet_summary || null;

    return (
        <div>
            <div className="setx-quick-strip" style={{ marginBottom: 18 }}>
                <div className="setx-quick-tile q-teal is-static">
                    <span className="setx-quick-tile-top">
                        <b>{t('Scalenow SMS Wallet')}</b>
                        <span className="setx-quick-badge"><Wallet size={14} aria-hidden="true" /></span>
                    </span>
                    <span className="setx-quick-val">
                        ৳{toLocaleDigits(Number(ms?.balance ?? 0).toLocaleString('en-IN'))}
                    </span>
                </div>
                <div className="setx-quick-tile q-wa is-static">
                    <span className="setx-quick-tile-top">
                        <b>{t('Active SMS Mode')}</b>
                        <span className="setx-quick-badge">
                            {isScalenowMode || isConnected ? <CheckCircle2 size={14} aria-hidden="true" /> : <MessageSquareText size={14} aria-hidden="true" />}
                        </span>
                    </span>
                    <span className={`setx-quick-state ${isScalenowMode || isConnected ? 'is-ok' : ''}`}>
                        {isScalenowMode
                            ? t('Scalenow SMS')
                            : `${form.data.provider === 'amarsms' ? 'Amar SMS' : 'Nishchit'} · ${form.data.mode === 'live' ? t('Live') : t('Demo')}`}
                    </span>
                </div>
                <div className="setx-quick-tile q-amber is-static">
                    <span className="setx-quick-tile-top">
                        <b>{t('Rate per SMS part')}</b>
                        <span className="setx-quick-badge">৳</span>
                    </span>
                    <span className="setx-quick-val">
                        {isScalenowMode
                            ? (rateConfigured ? `৳${toLocaleDigits(platformRateBdt.toFixed(2))}` : t('Not set'))
                            : t('Own bill')}
                    </span>
                </div>
                <Link href="/marketing/sms" className="setx-quick-tile q-px" style={{ textDecoration: 'none' }}>
                    <span className="setx-quick-tile-top">
                        <b>{t('SMS Campaigns')}</b>
                        <span className="setx-quick-badge"><ArrowUpRight size={14} aria-hidden="true" /></span>
                    </span>
                    <span className="setx-quick-state">{t('Open Marketing SMS')}</span>
                </Link>
            </div>

            <form
                id="settings-sms-gateway-card"
                className="card setx-card"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post('/settings/marketing-sms', {
                        preserveScroll: true,
                        onSuccess: () => form.reset('api_key', 'webhook_secret', 'add_balance'),
                    });
                }}
            >
                <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 10, flexWrap: 'wrap' }}>
                    <div>
                        <h3 style={{ margin: 0 }}>{t('SMS & OTP Gateway')}</h3>
                        <div className="card-sub" style={{ marginBottom: 0 }}>
                            {t('Choose between your own SMS provider account or Scalenow SMS prepaid balance. Messaging channels (Messenger, WhatsApp) stay separate.')}
                        </div>
                    </div>
                    {!isScalenowMode && (
                        <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                            {check && !check.busy ? (
                                check.ok ? <span className="pill green">{t('Connected')}</span> : <span className="pill red">{t('Not connected')}</span>
                            ) : ms?.has_key ? (
                                <span className="pill green">{t('Connected')}</span>
                            ) : null}
                            <button type="button" className="btn" disabled={check?.busy} onClick={runCheck}>
                                <PlugZap size={14} aria-hidden="true" />
                                <span>{check?.busy ? t('Checking...') : t('Check connection')}</span>
                            </button>
                        </div>
                    )}
                </div>

                {!isScalenowMode && check && !check.busy && (
                    <div
                        className="sm"
                        style={{
                            marginTop: 12,
                            padding: '9px 12px',
                            borderRadius: 9,
                            background: check.ok ? 'rgba(22, 163, 74, 0.08)' : 'rgba(220, 38, 38, 0.08)',
                            color: check.ok ? '#15803D' : '#B91C1C',
                            fontWeight: 600,
                        }}
                    >
                        {check.ok
                            ? `${t('Provider balance')}: ৳${toLocaleDigits(Number(check.balance ?? 0).toLocaleString('en-IN'))}`
                            : check.error}
                    </div>
                )}

                <div className="setx-form2" style={{ marginTop: 16 }}>
                    <div className="frow" style={{ gridColumn: '1 / -1' }}>
                        <label className="fl">{t('Sending mode')}</label>
                        <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap' }}>
                            <button
                                type="button"
                                className={`btn ${!isScalenowMode ? 'pri' : ''}`}
                                onClick={() => form.setData('channel_mode', 'own')}
                            >
                                {t('Own Provider')}
                            </button>
                            <button
                                type="button"
                                className={`btn ${isScalenowMode ? 'pri' : ''}`}
                                disabled={!rateConfigured && initialMode !== 'platform'}
                                onClick={() => form.setData('channel_mode', 'platform')}
                            >
                                {t('Scalenow SMS')}
                            </button>
                        </div>
                        {!rateConfigured && (
                            <div className="sm" style={{ color: '#B45309', marginTop: 6 }}>
                                {t('Admin price not set. Scalenow SMS is currently disabled - use Own Provider for now.')}
                            </div>
                        )}
                        {isScalenowMode && rateConfigured && (
                            <div className="sm mut" style={{ marginTop: 6 }}>
                                {t('Price per SMS part (set by Admin):')} <b>৳{toLocaleDigits(platformRateBdt.toFixed(2))}</b>. {t('Failed SMS and cancelled queues refund automatically.')}
                            </div>
                        )}
                    </div>

                    {isScalenowMode ? (
                        <div className="frow" style={{ gridColumn: '1 / -1' }}>
                            <div
                                className="sm"
                                style={{
                                    padding: '12px 14px',
                                    borderRadius: 10,
                                    border: '1px solid var(--sx-border, var(--line))',
                                    background: 'var(--sx-muted, var(--bg2))',
                                    color: 'var(--sx-fg, var(--ink))',
                                }}
                            >
                                <b>{t('Managed by Scalenow Bd')}</b>: {t('Messages are sent through Scalenow SMS and charged only from your prepaid SMS wallet balance.')}
                                {walletSummary && Number(walletSummary.active_reserve_paisa || 0) > 0 && (
                                    <div style={{ marginTop: 6 }}>
                                        {t('Currently reserved for queued sends')}: <b>৳{toLocaleDigits((Number(walletSummary.active_reserve_paisa) / 100).toFixed(2))}</b>
                                    </div>
                                )}
                            </div>
                        </div>
                    ) : (
                        <>
                            <div className="frow">
                                <label className="fl">{t('SMS provider')}</label>
                                <select className="inp" value={form.data.provider} onChange={(e) => form.setData('provider', e.target.value)}>
                                    <option value="nishchit">Nishchit</option>
                                    <option value="amarsms">Amar SMS</option>
                                </select>
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Mode')}</label>
                                <select className="inp" value={form.data.mode} onChange={(e) => form.setData('mode', e.target.value)}>
                                    <option value="demo">{t('Demo - logged only, no real SMS sent')}</option>
                                    <option value="live">{t('Live - real SMS via your provider')}</option>
                                </select>
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Sender ID (masking name)')}</label>
                                <input className="inp" value={form.data.sender_id} onChange={(e) => form.setData('sender_id', e.target.value)} placeholder="SCALENOW" />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('API key')}</label>
                                <SmartSecretInput
                                    value={form.data.api_key}
                                    onChange={(v) => form.setData('api_key', v)}
                                    saved={Boolean(ms?.has_key)}
                                    last4={ms?.api_key_last4 || null}
                                    placeholder={t('Paste provider API key')}
                                />
                            </div>
                            <div className="frow">
                                <label className="fl">{t('Webhook secret')}</label>
                                <SmartSecretInput
                                    value={form.data.webhook_secret}
                                    onChange={(v) => form.setData('webhook_secret', v)}
                                    saved={Boolean(ms?.has_webhook_secret)}
                                    last4={ms?.webhook_secret_last4 || null}
                                    placeholder={t('Optional delivery webhook secret')}
                                />
                            </div>
                        </>
                    )}

                    {isPlatform && (
                        <div className="frow">
                            <label className="fl">{t('Add Scalenow SMS Balance (৳)')}</label>
                            <input className="inp" type="number" min="0" step="any" value={form.data.add_balance} onChange={(e) => form.setData('add_balance', e.target.value)} placeholder="0" />
                            <div className="sm mut mt8">{t('Platform Admin only. Recorded in immutable ledger and audit log.')}</div>
                        </div>
                    )}

                    <div className="frow">
                        <label className="fl">{t('Marketing SMS frequency cap')}</label>
                        <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                            <input className="inp" type="number" min="0" style={{ maxWidth: 86 }} value={form.data.cap_day} onChange={(e) => form.setData('cap_day', e.target.value)} />
                            <span className="sm mut">{t('per day')}</span>
                            <input className="inp" type="number" min="0" style={{ maxWidth: 86 }} value={form.data.cap_week} onChange={(e) => form.setData('cap_week', e.target.value)} />
                            <span className="sm mut">{t('per week')}</span>
                        </div>
                        <div className="sm mut mt8">{t('Order updates (thank-you, courier, delivered) are never capped.')}</div>
                    </div>
                </div>

                <div className="flex mt16">
                    <span className="spacer" />
                    <button className="btn pri" disabled={form.processing}>{t('Save Changes')}</button>
                </div>
            </form>

            <form
                className="card setx-card"
                style={{ marginTop: 16 }}
                onSubmit={(e) => { e.preventDefault(); test.post('/settings/sms-test', { preserveScroll: true }); }}
            >
                <h3>{t('Send test SMS')}</h3>
                <div className="card-sub">
                    {isScalenowMode
                        ? t('Verify delivery through Scalenow SMS.')
                        : t('Verify your SMS setup right away. Demo mode logs only; Live mode sends a real SMS via your connected provider.')}
                </div>
                <div className="setx-form2">
                    <div className="frow">
                        <label className="fl">{t('Phone number')}</label>
                        <input className="inp" value={test.data.phone} onChange={(e) => test.setData('phone', e.target.value)} placeholder="01XXXXXXXXX" />
                        {test.errors.phone && <div className="sm" style={{ color: 'var(--bad)', marginTop: 6 }}>{test.errors.phone}</div>}
                    </div>
                    <div className="frow">
                        <label className="fl">{t('Message')}</label>
                        <input className="inp" value={test.data.message} onChange={(e) => test.setData('message', e.target.value)} />
                    </div>
                </div>
                <div className="flex mt16">
                    <span className="spacer" />
                    <button className="btn pri" disabled={test.processing}>
                        <Send size={14} aria-hidden="true" />
                        <span>{t('Send test SMS')}</span>
                    </button>
                </div>
            </form>
        </div>
    );
}
