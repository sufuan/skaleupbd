import { useForm } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { t } from '@/lib/i18n';

/**
 * Zernio transport (platform admin only, inside AI Integration).
 * Zernio only carries messages in and out; the Rule Brain / Gemini
 * pipeline writes every reply. The API key and webhook secret are
 * stored encrypted and never shown back (last 4 only). A mapping
 * links one Zernio account to one shop.
 */
export default function ZernioSettingsCard({ zernio = null }) {
    const keys = useForm({ api_key: '', webhook_secret: '' });
    const mapping = useForm({ business_id: '', account_id: '', profile_id: '', page_id: '', display_name: '' });
    if (!zernio) return null;

    const saveKeys = (e) => {
        e.preventDefault();
        keys.post('/admin/settings/zernio', { preserveScroll: true, onSuccess: () => keys.reset() });
    };
    const saveMapping = (e) => {
        e.preventDefault();
        mapping.post('/admin/settings/zernio/mapping', { preserveScroll: true });
    };
    const badge = (set, last4) => (set
        ? <span className="pill green" style={{ marginLeft: 6 }}>....{last4}</span>
        : <span className="pill amber" style={{ marginLeft: 6 }}>{t('Not set')}</span>);

    return (
        <div className="card setx-card">
            <div style={{ display: 'flex', alignItems: 'center', gap: 8, marginBottom: 8 }}>
                <KeyRound size={18} style={{ color: 'var(--acc)' }} aria-hidden="true" />
                <h3 style={{ margin: 0 }}>{t('Zernio Messenger Transport')}</h3>
            </div>
            <p className="sm mut" style={{ marginTop: 0, marginBottom: 12 }}>
                {t('Webhook URL for the Zernio dashboard (events: message.received, comment.received)')}: <strong>{zernio.webhook_url}</strong>
            </p>

            <form onSubmit={saveKeys}>
                <div className="grid" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(240px, 1fr))', gap: 12 }}>
                    <div className="frow">
                        <label className="fl">{t('Zernio API Key')} {badge(zernio.api_key_set, zernio.api_key_last4)}</label>
                        <input className="inp" type="password" autoComplete="new-password" value={keys.data.api_key}
                            onChange={(e) => keys.setData('api_key', e.target.value)}
                            placeholder={zernio.api_key_set ? t('Leave blank to keep saved key') : t('Paste Zernio API key')} />
                    </div>
                    <div className="frow">
                        <label className="fl">{t('Zernio Webhook Secret')} {badge(zernio.webhook_secret_set, zernio.webhook_secret_last4)}</label>
                        <input className="inp" type="password" autoComplete="new-password" value={keys.data.webhook_secret}
                            onChange={(e) => keys.setData('webhook_secret', e.target.value)}
                            placeholder={zernio.webhook_secret_set ? t('Leave blank to keep saved key') : t('Same secret you set in Zernio')} />
                    </div>
                </div>
                <div style={{ display: 'flex', justifyContent: 'flex-end', marginTop: 10 }}>
                    <button type="submit" className="btn pri" disabled={keys.processing}>{t('Save Zernio Keys')}</button>
                </div>
            </form>

            <form onSubmit={saveMapping} style={{ marginTop: 16 }}>
                <strong style={{ fontSize: 14 }}>{t('Link a Zernio account to a shop')}</strong>
                <div className="grid" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(200px, 1fr))', gap: 12, marginTop: 8 }}>
                    <div className="frow">
                        <label className="fl">{t('Shop')}</label>
                        <select className="inp" required value={mapping.data.business_id} onChange={(e) => mapping.setData('business_id', e.target.value)}>
                            <option value="">{t('Choose shop')}</option>
                            {(zernio.shops || []).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                        </select>
                    </div>
                    <div className="frow">
                        <label className="fl">Zernio accountId</label>
                        <input className="inp" required value={mapping.data.account_id} onChange={(e) => mapping.setData('account_id', e.target.value)} />
                    </div>
                    <div className="frow">
                        <label className="fl">Zernio profileId</label>
                        <input className="inp" value={mapping.data.profile_id} onChange={(e) => mapping.setData('profile_id', e.target.value)} />
                    </div>
                    <div className="frow">
                        <label className="fl">{t('Facebook Page ID')}</label>
                        <input className="inp" value={mapping.data.page_id} onChange={(e) => mapping.setData('page_id', e.target.value)} />
                    </div>
                    <div className="frow">
                        <label className="fl">{t('Page name')}</label>
                        <input className="inp" value={mapping.data.display_name} onChange={(e) => mapping.setData('display_name', e.target.value)} />
                    </div>
                </div>
                <div style={{ display: 'flex', justifyContent: 'flex-end', marginTop: 10 }}>
                    <button type="submit" className="btn pri" disabled={mapping.processing}>{t('Link Shop')}</button>
                </div>
            </form>

            {(zernio.mappings || []).length > 0 && (
                <div className="sm" style={{ marginTop: 12 }}>
                    {zernio.mappings.map((m) => (
                        <div key={m.id} style={{ padding: '8px 0', borderTop: '1px solid var(--line)' }}>
                            <strong>{m.shop}</strong>{m.display_name ? ` — ${m.display_name}` : ''} · accountId {m.account_id}
                            {m.profile_id ? ` · profileId ${m.profile_id}` : ''}{m.page_id ? ` · Page ${m.page_id}` : ''} · {m.status}
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}
