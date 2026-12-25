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
    const activeOnlineCount = (form.data.ssl_enabled ? 1 : 0) + (form.data.shurjo_enabled ? 1 : 0);
    const totalActive = activeMfs.length + activeOnlineCount;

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

                {/* Section 2: Automated Online Gateways */}
                <div className="sx-section-label" style={{ marginTop: 22 }}>
                    <ShieldCheck size={14} aria-hidden="true" />
                    <span>{t('Automated Online Payment Gateways')}</span>
                </div>

                <div className="sx-grid-2">
                    {/* SSLCommerz */}
                    <div className={`sx-subcard ${form.data.ssl_enabled ? 'is-active' : ''}`}>
                        <div className="sx-subcard-top">
                            <div>
                                <div className="sx-subcard-title">SSLCommerz</div>
                                <div className="sx-subcard-meta">{t('Cards, MFS & Net Banking checkout')}</div>
                            </div>
                            <button
                                type="button"
                                role="switch"
                                aria-checked={form.data.ssl_enabled}
                                aria-label="SSLCommerz Enabled"
                                className={`switch ${form.data.ssl_enabled ? 'on' : ''}`}
                                onClick={() => form.setData('ssl_enabled', !form.data.ssl_enabled)}
                            />
                        </div>
                        <div className="sx-grid-2" style={{ marginTop: 12 }}>
                            <div className="frow" style={{ marginBottom: 0 }}>
                                <label className="fl">{t('Store ID')}</label>
                                <input
                                    className="inp"
                                    placeholder="e.g. myshop_live"
                                    value={form.data.ssl_store_id}
                                    onChange={(e) => form.setData('ssl_store_id', e.target.value)}
                                />
                            </div>
                            <div className="frow" style={{ marginBottom: 0 }}>
                                <label className="fl">{t('Store Password')}</label>
                                <input
                                    className="inp"
                                    type="password"
                                    autoComplete="new-password"
                                    placeholder={data?.ssl_password_set ? t('Saved - leave blank to keep') : t('Enter store password')}
                                    value={form.data.ssl_password}
                                    onChange={(e) => form.setData('ssl_password', e.target.value)}
                                />
                            </div>
                        </div>
                    </div>

                    {/* ShurjoPay */}
                    <div className={`sx-subcard ${form.data.shurjo_enabled ? 'is-active' : ''}`}>
                        <div className="sx-subcard-top">
                            <div>
                                <div className="sx-subcard-title">ShurjoPay</div>
                                <div className="sx-subcard-meta">{t('Local payment gateway integration')}</div>
                            </div>
                            <button
                                type="button"
                                role="switch"
                                aria-checked={form.data.shurjo_enabled}
                                aria-label="ShurjoPay Enabled"
                                className={`switch ${form.data.shurjo_enabled ? 'on' : ''}`}
                                onClick={() => form.setData('shurjo_enabled', !form.data.shurjo_enabled)}
                            />
                        </div>
                        <div className="sx-grid-2" style={{ marginTop: 12 }}>
                            <div className="frow" style={{ marginBottom: 0 }}>
                                <label className="fl">{t('Merchant Username')}</label>
                                <input
                                    className="inp"
                                    placeholder="e.g. sp_merchant"
                                    value={form.data.shurjo_username}
                                    onChange={(e) => form.setData('shurjo_username', e.target.value)}
                                />
                            </div>
                            <div className="frow" style={{ marginBottom: 0 }}>
                                <label className="fl">{t('Merchant Password')}</label>
                                <input
                                    className="inp"
                                    type="password"
                                    autoComplete="new-password"
                                    placeholder={data?.shurjo_password_set ? t('Saved - leave blank to keep') : t('Enter password')}
                                    value={form.data.shurjo_password}
                                    onChange={(e) => form.setData('shurjo_password', e.target.value)}
                                />
                            </div>
                        </div>
                    </div>
                </div>

                {/* Section 3: Instructions + Live Payer Preview */}
                <div className="sx-grid-2" style={{ marginTop: 20 }}>
                    <div className="frow" style={{ marginBottom: 0 }}>
                        <label className="fl">{t('Payment instructions (shown to the payer)')}</label>
                        <textarea
                            className="inp"
                            rows={3}
                            placeholder={t('e.g. Send money, then share the TrxID to confirm your payment')}
                            value={form.data.instructions}
                            onChange={(e) => form.setData('instructions', e.target.value)}
                        />
                        <div className="sm mut" style={{ marginTop: 6 }}>
                            <Lock size={11} style={{ display: 'inline', verticalAlign: '-1px', marginRight: 4 }} aria-hidden="true" />
                            {t('Gateway passwords are stored encrypted and never displayed in plain text.')}
                        </div>
                    </div>

                    <div className="sx-preview-box">
                        <div className="sx-preview-head">
                            <Eye size={13} aria-hidden="true" />
                            <span>{t('Live Checkout Preview')}</span>
                        </div>
                        {activeMfs.length === 0 && activeOnlineCount === 0 ? (
                            <div className="sm mut">{t('Enable at least one method above to preview how payers see your numbers.')}</div>
                        ) : (
                            <div className="sx-preview-list">
                                {activeMfs.map((p) => (
                                    <div key={p.key} className="sx-preview-row">
                                        <span style={{ fontWeight: 600, color: p.accent }}>{p.name}</span>
                                        <span className="sn-num" style={{ fontWeight: 600 }}>{form.data[p.numKey]}</span>
                                    </div>
                                ))}
                                {form.data.ssl_enabled && (
                                    <div className="sx-preview-row">
                                        <span style={{ fontWeight: 600 }}>SSLCommerz</span>
                                        <span className="sx-pill is-ok">{t('Online Pay')}</span>
                                    </div>
                                )}
                                {form.data.shurjo_enabled && (
                                    <div className="sx-preview-row">
                                        <span style={{ fontWeight: 600 }}>ShurjoPay</span>
                                        <span className="sx-pill is-ok">{t('Online Pay')}</span>
                                    </div>
                                )}
                                {form.data.instructions?.trim() && (
                                    <div className="sx-preview-note">{form.data.instructions.trim()}</div>
                                )}
                            </div>
                        )}
                    </div>
                </div>

                <div className="setx-save">
                    <span className="sm mut">
                        {t('Changes apply immediately on checkout and billing screens.')}
                    </span>
                    <span className="spacer" />
                    <button type="submit" className="btn pri" disabled={form.processing}>
                        {form.processing ? t('Saving...') : (saveLabel || t('Save payment gateway'))}
                    </button>
                </div>
            </div>
        </form>
    );
}
