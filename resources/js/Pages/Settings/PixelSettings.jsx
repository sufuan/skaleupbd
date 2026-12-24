import { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { maskTokenDisplay, normalizePixelState } from '@/lib/step13Modules';
import { AlertCircle, CheckCircle2, CircleDashed, Clock, Send } from 'lucide-react';
import { MetaPixelHelp } from '../Ads/ConnectHelp';
import SmartSecretInput from '@/Components/SmartSecretInput';
import '../Ads/ads.css';

const PROVIDERS = [
    [
        'meta',
        'Meta Pixel / Conversions API',
        'Pixel / Dataset ID',
        '1234567890123456',
        'Server-side Purchase events go to this dataset when an order is approved. Find the ID and generate an access token in Events Manager, Settings.',
    ],
    [
        'tiktok',
        'TikTok Pixel / Events API',
        'Pixel ID',
        'C1234567890ABCDEF',
        'Server-side CompletePayment events go to this pixel when an order is approved. Find the ID and access token in TikTok Events Manager.',
    ],
    [
        'ga4',
        'Google Analytics 4',
        'Measurement ID',
        'G-XXXXXXXXXX',
        'Server-side purchase events go to this GA4 property when an order is approved. The access token is the Measurement Protocol API secret from GA4 Admin, Data Streams.',
    ],
];

function ProviderCard({ provider, title, idLabel, idPh, help, data }) {
    const d = data || {
        id: '',
        has_token: false,
        test_event_code: '',
        health: { sent: 0, pending: 0, failed: 0 },
        last: null,
    };
    const norm = normalizePixelState(d);
    const form = useForm({
        id: d.id || '',
        token: '',
        test_event_code: d.test_event_code || '',
    });
    const [testFeedback, setTestFeedback] = useState(null);
    const [testing, setTesting] = useState(false);

    const handleSave = (e) => {
        e.preventDefault();
        setTestFeedback(null);
        form.post(`/settings/pixel/${provider}`, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset('token');
                setTestFeedback({ ok: true, msg: t('Pixel settings saved.') });
            },
        });
    };

    const handleTest = () => {
        if (!form.data.id && !norm.id) {
            setTestFeedback({ ok: false, msg: t('Enter a Pixel / Dataset ID and save before sending a test event.') });
            return;
        }
        setTesting(true);
        setTestFeedback(null);
        router.post(`/settings/pixel/${provider}/test`, {}, {
            preserveScroll: true,
            onSuccess: () => {
                setTestFeedback({
                    ok: true,
                    msg: provider === 'ga4'
                        ? t('Test purchase sent to GA4 debug endpoint — check DebugView.')
                        : `${t('Test event sent cleanly')} (${form.data.test_event_code || t('production endpoint')}).`,
                });
            },
            onError: () => {
                setTestFeedback({
                    ok: false,
                    msg: t('Test event failed — verify your Pixel ID and access token.'),
                });
            },
            onFinish: () => setTesting(false),
        });
    };

    return (
        <form className="adsx-card" style={{ marginTop: 16 }} onSubmit={handleSave}>
            <h3>
                <span>{t(title)}</span>
                <span className={`adsx-state ${norm.configured ? 'green' : 'amber'}`}>
                    {norm.configured ? (
                        <CheckCircle2 size={14} strokeWidth={2.2} aria-hidden="true" />
                    ) : (
                        <CircleDashed size={14} strokeWidth={2.2} aria-hidden="true" />
                    )}
                    <span>{norm.configured ? t('Configured') : t('Not configured')}</span>
                </span>
            </h3>
            <div className="adsx-sub">{t(help)}</div>

            <label className="adsx-fld">
                {t(idLabel)}
                <input
                    value={form.data.id}
                    onChange={(e) => form.setData('id', e.target.value)}
                    placeholder={idPh}
                />
            </label>
            <label className="adsx-fld">
                {t('Access token')}
                <SmartSecretInput
                    value={form.data.token}
                    onChange={(v) => form.setData('token', v)}
                    saved={Boolean(norm.hasToken)}
                    placeholder={t('Paste access token')}
                />
            </label>
            <label className="adsx-fld">
                {t('Test Event Code')}
                <input
                    value={form.data.test_event_code}
                    onChange={(e) => form.setData('test_event_code', e.target.value)}
                    placeholder={provider === 'ga4' ? t('Not needed for GA4 (uses debug endpoint)') : 'TEST12345'}
                />
            </label>

            {testFeedback && (
                <div className={`adsx-feedback ${testFeedback.ok ? 'ok' : 'err'}`}>
                    {testFeedback.ok ? (
                        <CheckCircle2 size={16} strokeWidth={2.2} style={{ flexShrink: 0, marginTop: 1 }} aria-hidden="true" />
                    ) : (
                        <AlertCircle size={16} strokeWidth={2.2} style={{ flexShrink: 0, marginTop: 1 }} aria-hidden="true" />
                    )}
                    <span>{testFeedback.msg}</span>
                </div>
            )}

            <div className="adsx-actions">
                <button type="submit" className="btn pri" disabled={form.processing}>
                    {t('Save')}
                </button>
                <button type="button" className="btn" disabled={testing} onClick={handleTest}>
                    <Send size={14} strokeWidth={2} aria-hidden="true" />
                    <span>{testing ? t('Sending...') : t('Send Test Event')}</span>
                </button>
            </div>

            <div className="adsx-health">
                <span className="adsx-health-title">{t('Delivery Health')}</span>
                <span className="adsx-health-item" style={{ color: '#15803D' }}>
                    <CheckCircle2 size={14} strokeWidth={2.2} aria-hidden="true" />
                    <span>{toLocaleDigits(norm.health.sent)} {t('sent')}</span>
                </span>
                <span className="adsx-health-item" style={{ color: '#B45309' }}>
                    <Clock size={14} strokeWidth={2.2} aria-hidden="true" />
                    <span>{toLocaleDigits(norm.health.pending)} {t('pending')}</span>
                </span>
                <span className="adsx-health-item" style={{ color: norm.health.failed > 0 ? '#B42318' : 'var(--mut)' }}>
                    <AlertCircle size={14} strokeWidth={2.2} aria-hidden="true" />
                    <span>{toLocaleDigits(norm.health.failed)} {t('failed')}</span>
                </span>
            </div>

            {norm.last && (
                <div className="adsx-sub" style={{ margin: '8px 0 0' }}>
                    {t('Last')}: {norm.last.event} — {norm.last.status} · {toLocaleDigits(norm.last.at)}
                    {norm.last.response ? ` · ${norm.last.response}` : ''}
                </div>
            )}

            {provider === 'meta' && <MetaPixelHelp defaultOpen={!d.id} />}
        </form>
    );
}

export default function PixelSettings({ pixel }) {
    if (!pixel || Array.isArray(pixel)) return null;
    return (
        <>
            {PROVIDERS.map(([p, title, idLabel, idPh, help]) => (
                <ProviderCard
                    key={p}
                    provider={p}
                    title={title}
                    idLabel={idLabel}
                    idPh={idPh}
                    help={help}
                    data={pixel[p]}
                />
            ))}
        </>
    );
}
