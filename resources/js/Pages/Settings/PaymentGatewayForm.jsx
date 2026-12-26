import { useForm } from '@inertiajs/react';
import {
    CheckCircle2,
    CreditCard,
    Eye,
    Lock,
    ShieldCheck,
    Smartphone,
} from 'lucide-react';
import { t } from '@/lib/i18n';

/**
 * Payment Gateway settings workspace (shadcn/ui, #411550 brand purple).
 * ONE clean component, two scopes:
 * - Seller scope (/settings/payment-gateway): shop's own accounts for customers
 * - Platform scope (/settings/payment-gateway/platform): platform accounts shown on seller Billing
 */
const MFS_PROVIDERS = [
    {
        key: 'bkash',
        name: 'bKash',
        subtitle: 'Personal / Merchant MFS',
        numKey: 'bkash_number',
        enKey: 'bkash_enabled',
        accent: '#E2136E',
        soft: 'rgba(226, 19, 110, 0.10)',
    },
    {
        key: 'nagad',
        name: 'Nagad',
        subtitle: 'Personal / Merchant MFS',
        numKey: 'nagad_number',
        enKey: 'nagad_enabled',
        accent: '#EC691F',
        soft: 'rgba(236, 105, 31, 0.10)',
    },
    {
        key: 'rocket',
        name: 'Rocket',
        subtitle: 'DBBL Mobile Banking',
        numKey: 'rocket_number',
        enKey: 'rocket_enabled',
        accent: '#8C3494',
        soft: 'rgba(140, 52, 148, 0.12)',
    },
];

export default function PaymentGatewayForm({ title, subtitle, data, action, saveLabel }) {
    const form = useForm({
        bkash_number: data?.bkash_number || '',
        bkash_enabled: !!data?.bkash_enabled,
        nagad_number: data?.nagad_number || '',
        nagad_enabled: !!data?.nagad_enabled,
        rocket_number: data?.rocket_number || '',
        rocket_enabled: !!data?.rocket_enabled,
        ssl_store_id: data?.ssl_store_id || '',
        ssl_enabled: !!data?.ssl_enabled,
        ssl_password: '',
        shurjo_username: data?.shurjo_username || '',
        shurjo_enabled: !!data?.shurjo_enabled,
        shurjo_password: '',
        instructions: data?.instructions || '',
    });

    const submit = (e) => {
        e.preventDefault();
        form.post(action, {
            preserveScroll: true,
            onSuccess: () => form.reset('ssl_password', 'shurjo_password'),
        });
    };

    const activeMfs = MFS_PROVIDERS.filter((p) => form.data[p.enKey] && String(form.data[p.numKey] || '').trim() !== '');
    const totalActive = activeMfs.length;

    return (
        <form onSubmit={submit} className="sx-stack">
            {/* Header Summary Card */}
            <div className="card setx-card">
                <div className="sx-card-head">
                    <div className="sx-card-head-left">
                        <span className="sx-icon-box">
                            <CreditCard size={18} aria-hidden="true" />
                        </span>
                        <div>
                            <h3>{title}</h3>
                            <div className="card-sub">{subtitle}</div>
                        </div>
                    </div>
                    <span className={`sx-pill ${totalActive > 0 ? 'is-ok' : 'is-muted'}`}>
                        <CheckCircle2 size={13} aria-hidden="true" />
                        <span>
                            {totalActive > 0
                                ? `${totalActive} ${t('method(s) active')}`
                                : t('No active methods yet')}
                        </span>
                    </span>
                </div>

                {/* Section 1: Mobile Banking (bKash, Nagad, Rocket) */}
                <div className="sx-section-label">
                    <Smartphone size={14} aria-hidden="true" />
                    <span>{t('Mobile Financial Services (MFS)')}</span>
                </div>

                <div className="sx-grid-3">
                    {MFS_PROVIDERS.map((p) => {
                        const enabled = !!form.data[p.enKey];
                        return (
                            <div key={p.key} className={`sx-subcard ${enabled ? 'is-active' : ''}`}>
                                <div className="sx-subcard-top">
                                    <div style={{ display: 'flex', alignItems: 'center', gap: 9 }}>
                                        <span
                                            className="sx-brand-tag"
                                            style={{ background: p.soft, color: p.accent, borderColor: `${p.accent}33` }}
                                        >
                                            {p.name}
                                        </span>
                                        <div>
                                            <div className="sx-subcard-title">{p.name}</div>
                                            <div className="sx-subcard-meta">{t(p.subtitle)}</div>
                                        </div>
                                    </div>
                                    <button
                                        type="button"
                                        role="switch"
                                        aria-checked={enabled}
                                        aria-label={`${p.name} ${t('Enabled')}`}
                                        className={`switch ${enabled ? 'on' : ''}`}
                                        onClick={() => form.setData(p.enKey, !enabled)}
                                    />
                                </div>
                                <div className="frow" style={{ marginTop: 12, marginBottom: 0 }}>
                                    <label className="fl">{t('Account Number')}</label>
                                    <input
                                        className="inp"
                                        placeholder="01XXXXXXXXX"
                                        value={form.data[p.numKey]}
                                        onChange={(e) => form.setData(p.numKey, e.target.value)}
                                    />
                                </div>
                            </div>
                        );
                    })}
                </div>

                {/* Section 2: Instructions + Live Manual Payment Preview */}
                <div className="sx-grid-2" style={{ marginTop: 20 }}>
                    <div className="frow" style={{ marginBottom: 0 }}>
                        <label className="fl">{t('Payment instructions (shown to sellers on manual top-up)')}</label>
                        <textarea
                            className="inp"
                            rows={3}
                            placeholder={t('e.g. Send money, then share the TrxID to confirm your payment')}
                            value={form.data.instructions}
                            onChange={(e) => form.setData('instructions', e.target.value)}
                        />
                    </div>

                    <div className="sx-preview-box">
                        <div className="sx-preview-head">
                            <Eye size={13} aria-hidden="true" />
                            <span>{t('Live Manual Payment Preview')}</span>
                        </div>
                        {activeMfs.length === 0 ? (
                            <div className="sm mut">{t('Enable at least one method above to preview how sellers see your numbers.')}</div>
                        ) : (
                            <div className="sx-preview-list">
                                {activeMfs.map((p) => (
                                    <div key={p.key} className="sx-preview-row">
                                        <span style={{ fontWeight: 600, color: p.accent }}>{p.name}</span>
                                        <span className="sn-num" style={{ fontWeight: 600 }}>{form.data[p.numKey]}</span>
                                    </div>
                                ))}
                                {form.data.instructions?.trim() && (
                                    <div className="sx-preview-note">{form.data.instructions.trim()}</div>
                                )}
                            </div>
                        )}
                    </div>
                </div>

                <div className="setx-save">
                    <span className="sm mut">
                        {t('Changes apply immediately on seller manual top-up and points request screens.')}
                    </span>
                    <span className="spacer" />
                    <button type="submit" className="btn pri" disabled={form.processing}>
                        {form.processing ? t('Saving...') : (saveLabel || t('Save payment numbers'))}
                    </button>
                </div>
            </div>
        </form>
    );
}
