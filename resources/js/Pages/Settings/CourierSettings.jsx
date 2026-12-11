import { useState } from 'react';
import { router } from '@inertiajs/react';
import { confirmDialog } from '@/lib/confirm';
import { t } from '@/lib/i18n';

/** Credential fields per courier - only what the driver actually uses
 * (audited against each driver 2026-12-11). secret fields are never
 * shown back; a saved secret shows as dots. [key, label, kind, placeholder] */
export const FIELD_DEFS = {
    PATHAO: [
        ['client_id', 'Client ID', null, 'From Pathao panel: Developer API'],
        ['client_secret', 'Client Secret', 'secret', 'From Pathao panel: Developer API'],
        ['client_email', 'Pathao Login Email', null, 'Email you sign in to Pathao with'],
        ['password', 'Pathao Login Password', 'secret', 'Password you sign in to Pathao with'],
        ['store_id', 'Store ID (optional)', null, 'Leave blank - Sync Stores fills this'],
    ],
    STEADFAST: [
        ['api_key', 'API Key', 'secret', 'From Steadfast panel: API keys'],
        ['api_secret', 'Secret Key', 'secret', 'From Steadfast panel: API keys'],
    ],
    REDX: [
        ['access_token', 'Access Token', 'secret', 'From redx.com.bd/developer-api'],
        ['pickup_store', 'Pickup Store ID', null, 'Your RedX pickup store ID'],
    ],
    CARRYBEE: [
        ['client_id', 'Client ID', null, 'From Carrybee panel: API section'],
        ['client_secret', 'Client Secret', 'secret', 'From Carrybee panel: API section'],
        ['client_context', 'Client Context', 'secret', 'From Carrybee panel: API section'],
        ['store_id', 'Store ID (optional)', null, 'Leave blank - Sync Stores fills this'],
        ['default_weight', 'Default Parcel Weight (kg)', null, 'e.g. 0.5'],
    ],
    ECOURIER: [
        ['api_key', 'API Key', 'secret', 'From eCourier panel: API credentials'],
        ['api_secret', 'API Secret', 'secret', 'From eCourier panel: API credentials'],
        ['user_id', 'User ID', null, 'From eCourier panel: API credentials'],
    ],
    PAPERFLY: [
        ['username', 'Paperfly Username', null, 'Username you sign in to Paperfly with'],
        ['password', 'Paperfly Password', 'secret', 'Password you sign in to Paperfly with'],
        ['api_key', 'API Key (optional)', 'secret', 'Provide your API key (optional)'],
    ],
    OTHERS: [],
};

/** Plain "how to get the API" guidance per courier (acquisition research 2026-11-17). */
const GUIDE = {
    STEADFAST: 'How to get these: register free at steadfast.com.bd/register, then in the merchant panel open API → Your API keys and copy the Api-Key and Secret-Key. There is no fee for API access.',
    PATHAO: 'How to get these: register free at merchant.pathao.com/register, add your store and payment info, then open the Developer API section in the panel for the Client ID and Secret. The username is your merchant login email. A new store takes about an hour to be approved.',
    REDX: 'How to get this: open redx.com.bd/developer-api - your access token is shown on that page (sign in to your merchant account if it is blank). There is no fee for API access.',
    CARRYBEE: 'How to get these: register free at merchant.carrybee.com/register, then open the API section in your merchant panel - the Client ID, Secret and Context are already generated there for your business, ready to copy. There is no fee for API access.',
    ECOURIER: 'How to get these: register at ecourier.com.bd and wait for eCourier to activate your account, then copy the API-KEY, API-SECRET and USER-ID from the panel\'s API credentials section - or ask eCourier support. The fraud check needs eCourier support to switch it on.',
    PAPERFLY: 'How to connect: enter the username and password you sign in to the Paperfly merchant panel (go.paperfly.com.bd) with - that is all booking, tracking and Smart Check need. The API Key is built in; leave it blank. There is no sandbox: every booking is a real parcel.',
    OTHERS: 'A manual courier needs no credentials - staff book in the courier\'s own app or branch and write the CN number when sending.',
};

const TYPE_LABELS = { PATHAO: 'Pathao', STEADFAST: 'Steadfast', CARRYBEE: 'Carrybee', PAPERFLY: 'Paperfly', OTHERS: 'Manual (Other)' };

/** Couriers with a test server their driver can be pointed at from Settings. */
const SANDBOX_TYPES = ['PATHAO', 'CARRYBEE', 'REDX'];

function MethodModal({ method, onClose }) {
    const isNew = !method?.id;
    const [type, setType] = useState(method?.courier_type || 'STEADFAST');
    const [name, setName] = useState(method?.name || '');
    const [inside, setInside] = useState(method?.charge_inside_dhaka ?? 60);
    const [outside, setOutside] = useState(method?.charge_outside_dhaka ?? 120);
    const [note, setNote] = useState(method?.default_shipping_note || '');
    const [sandbox, setSandbox] = useState(!!method?.sandbox);
    const [creds, setCreds] = useState(() => {
        const out = {};
        (FIELD_DEFS[method?.courier_type || 'STEADFAST'] || []).forEach(([key, , kind]) => {
            const saved = method?.credentials?.[key];
            out[key] = kind === 'check' ? (saved?.value === 'yes') : (saved?.value ?? '');
        });
        return out;
    });

    const switchType = (tp) => {
        setType(tp);
        const out = {};
        (FIELD_DEFS[tp] || []).forEach(([key, , kind]) => { out[key] = kind === 'check' ? false : ''; });
        setCreds(out);
        if (!name) setName(TYPE_LABELS[tp]);
    };

    const save = () => {
        const payload = {
            name: name || TYPE_LABELS[type],
            courier_type: type,
            charge_inside_dhaka: Number(inside) || 0,
            charge_outside_dhaka: Number(outside) || 0,
            default_shipping_note: note || null,
            sandbox: SANDBOX_TYPES.includes(type) ? sandbox : false,
            credentials: Object.fromEntries((FIELD_DEFS[type] || []).map(([key, , kind]) => [
                key, kind === 'check' ? (creds[key] ? 'yes' : 'no') : (creds[key] ?? ''),
            ])),
        };
        if (isNew) router.post('/settings/couriers', payload, { onSuccess: onClose });
        else router.patch(`/settings/couriers/${method.id}`, payload, { onSuccess: onClose });
    };

    return (
        <div className="overlay" style={{ padding: 16, alignItems: 'center' }} onClick={onClose}>
            <div className="modal" style={{ maxWidth: 560, maxHeight: 'calc(100dvh - 32px)', display: 'flex', flexDirection: 'column', padding: 0, overflow: 'hidden' }} onClick={(e) => e.stopPropagation()}>
                <div style={{ overflowY: 'auto', padding: '22px 22px 6px' }}>
                <h3 style={{ marginTop: 0 }}>{isNew ? t('Add Courier') : `${t('Configure')} - ${method.label}`}</h3>
                {isNew && (
                    <div className="frow"><label className="fl">{t('Courier')}</label>
                        <select className="inp" value={type} onChange={(e) => switchType(e.target.value)}>
                            {Object.entries(TYPE_LABELS).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                        </select></div>
                )}
                <div className="frow mt16"><label className="fl">{t('Name')}</label>
                    <input className="inp" value={name} onChange={(e) => setName(e.target.value)} placeholder={TYPE_LABELS[type]} /></div>
                {(FIELD_DEFS[type] || []).map(([key, label, kind, placeholder]) => (
                    <div className="frow mt16" key={key}>
                        <label className="fl">{t(label)}</label>
                        {kind === 'check' ? (
                            <input type="checkbox" checked={!!creds[key]} onChange={(e) => setCreds({ ...creds, [key]: e.target.checked })} />
                        ) : (
                            <input className="inp" type={kind === 'secret' ? 'password' : 'text'} autoComplete="new-password"
                                value={creds[key] ?? ''}
                                placeholder={method?.credentials?.[key]?.set
                                    ? (kind === 'secret' ? `•••••••• ${t('Saved')} - ${t('leave blank to keep')}` : t(placeholder || ''))
                                    : t(placeholder || '')}
                                onChange={(e) => setCreds({ ...creds, [key]: e.target.value })} />
                        )}
                    </div>
                ))}
                {SANDBOX_TYPES.includes(type) && (
                    <div className="frow mt16"><label className="fl">{t('Sandbox / Test mode')}</label>
                        <div className="flex">
                            <button type="button" className={`switch ${sandbox ? 'on' : ''}`} aria-label="toggle sandbox" onClick={() => setSandbox(!sandbox)} />
                            <span className="sm mut">{t("Uses the courier's test server. Bookings in test mode are not real parcels.")}</span>
                        </div></div>
                )}
                {GUIDE[type] && <p className="sm mut" style={{ marginTop: 10 }}>{t(GUIDE[type])}</p>}
                <div className="frow mt16"><label className="fl">{t('Inside Dhaka Charge')}</label>
                    <input className="inp" type="number" value={inside} onChange={(e) => setInside(e.target.value)} /></div>
                <div className="frow mt16"><label className="fl">{t('Outside Dhaka Charge')}</label>
                    <input className="inp" type="number" value={outside} onChange={(e) => setOutside(e.target.value)} /></div>
                <div className="frow mt16"><label className="fl">{t('Default Shipping Note')}</label>
                    <input className="inp" value={note} onChange={(e) => setNote(e.target.value)} /></div>
                </div>
                <div className="frow" style={{ display: 'flex', gap: 8, padding: '14px 22px 18px', justifyContent: 'flex-end', borderTop: '1px solid var(--line, #eee)', flexShrink: 0 }}>
                    <button className="btn" onClick={onClose}>{t('Cancel')}</button>
                    <button className="btn pri" onClick={save}>{t('Save')}</button>
                </div>
            </div>
        </div>
    );
}

export default function CourierSettings({ couriers }) {
    const { methods = [], rules = [], products = [] } = couriers || {};
    const [editing, setEditing] = useState(null); // null | {} (new) | method
    const [rule, setRule] = useState({ scope: 'district', product_id: '', category: '', district: '', area: '', courier_method_id: '', priority: 10 });

    const saveRule = () => {
        router.post('/settings/courier-rules', {
            scope: rule.scope,
            product_id: rule.scope === 'product' ? Number(rule.product_id) || null : null,
            category: rule.scope === 'category' ? rule.category : null,
            district: rule.scope === 'district' ? rule.district : null,
            area: rule.scope === 'area' ? rule.area : null,
            courier_method_id: Number(rule.courier_method_id),
            priority: Number(rule.priority) || 10,
        }, { onSuccess: () => setRule({ scope: 'district', product_id: '', category: '', district: '', area: '', courier_method_id: '', priority: 10 }) });
    };

    return (
        <div>
            <div className="card">
                <h3>{t('Courier Integration')}</h3>
                <div className="card-sub">{t('Your own account with each courier - delivery charges live here, per courier. Only couriers switched on here appear in Send to Courier.')}</div>
                {methods.map((m) => (
                    <div className="conn-row" key={m.id}>
                        <div style={{ flex: 1 }}>
                            <div className="b">{m.name}
                                {m.is_active
                                    ? <span className="pill green" style={{ marginLeft: 8 }}>{t('Connected')}</span>
                                    : <span className="pill" style={{ marginLeft: 8 }}>{t('Off')}</span>}
                                {m.is_default && <span className="pill green" style={{ marginLeft: 8 }}>{t('Default')}</span>}
                                {m.is_preferred && <span className="pill blue" style={{ marginLeft: 8 }}>{t('Fallback')}</span>}
                            </div>
                            <div className="sm mut">{m.label} · {t('Inside Dhaka')} ৳{m.charge_inside_dhaka} · {t('Outside Dhaka')} ৳{m.charge_outside_dhaka}
                                {m.stores.length > 0 && <> · {m.stores.length} {t('pickup stores')}</>}</div>
                            {m.webhook_unverified && (
                                <div className="sm" style={{ color: 'var(--warn)', marginTop: 4 }}>{t('No webhook secret saved - automatic delivery status updates for this courier are off. Save the webhook secret to turn them on.')}</div>
                            )}
                        </div>
                        <button className="btn" onClick={() => setEditing(m)}>{t('Configure')}</button>
                        {(m.courier_type === 'PATHAO' || m.courier_type === 'CARRYBEE') && <button className="btn" onClick={() => router.post(`/settings/couriers/${m.id}/sync-stores`)}>{t('Sync Stores')}</button>}
                        {!m.is_default && <button className="btn" onClick={() => router.post(`/settings/couriers/${m.id}/default`)}>{t('Set Default')}</button>}
                        {!m.is_preferred && <button className="btn" onClick={() => router.post(`/settings/couriers/${m.id}/preferred`)}>{t('Set Fallback')}</button>}
                        <button className="btn" onClick={() => router.post(`/settings/couriers/${m.id}/toggle`)}>{m.is_active ? t('Turn Off') : t('Turn On')}</button>
                        <button className="btn" onClick={async () => { if (await confirmDialog(t('Remove this courier connection?'))) router.delete(`/settings/couriers/${m.id}`); }}>{t('Remove')}</button>
                    </div>
                ))}
                {methods.length === 0 && <p className="mut sm">{t('No courier connected yet - add your first courier below.')}</p>}
                <button className="btn pri" style={{ marginTop: 14 }} onClick={() => setEditing({})}>{t('Add Courier')}</button>
            </div>

            <div className="card" style={{ marginTop: 16 }}>
                <h3>{t('Which courier is suggested')}</h3>
                <div className="card-sub">{t('Rules are checked in this order: a courier picked on the order itself, then these rules, then the Default courier, then the best success rate.')}</div>
                {rules.map((r) => (
                    <div className="conn-row" key={r.id}>
                        <div style={{ flex: 1 }}>
                            <span className="b">{t(r.scope === 'product' ? 'Product rule' : r.scope === 'category' ? 'Category rule' : r.scope === 'district' ? 'District rule' : 'Area rule')}</span>
                            <span className="sm mut"> - {r.scope === 'product' ? (products.find((p) => p.id === r.product_id)?.name || r.product_id) : r.scope === 'category' ? r.category : r.scope === 'district' ? r.district : r.area} → {r.method_label} · {t('Priority')} {r.priority}</span>
                        </div>
                        <button className="btn" onClick={async () => { if (await confirmDialog(t('Remove this rule?'))) router.delete(`/settings/courier-rules/${r.id}`); }}>{t('Remove')}</button>
                    </div>
                ))}
                <div className="flex" style={{ gap: 8, flexWrap: 'wrap', marginTop: 12 }}>
                    <select className="inp" style={{ maxWidth: 170 }} value={rule.scope} onChange={(e) => setRule({ ...rule, scope: e.target.value })}>
                        <option value="product">{t('Product rule')}</option>
                        <option value="category">{t('Category rule')}</option>
                        <option value="district">{t('District rule')}</option>
                        <option value="area">{t('Area rule')}</option>
                    </select>
                    {rule.scope === 'product' && (
                        <select className="inp" style={{ maxWidth: 220 }} value={rule.product_id} onChange={(e) => setRule({ ...rule, product_id: e.target.value })}>
                            <option value="">{t('Pick the product')}</option>
                            {products.map((p) => <option key={p.id} value={p.id}>{p.name} ({p.sku})</option>)}
                        </select>
                    )}
                    {rule.scope === 'category' && <input className="inp" style={{ maxWidth: 200 }} placeholder={t('Category word in the product name')} value={rule.category} onChange={(e) => setRule({ ...rule, category: e.target.value })} />}
                    {rule.scope === 'district' && <input className="inp" style={{ maxWidth: 180 }} placeholder={t('District')} value={rule.district} onChange={(e) => setRule({ ...rule, district: e.target.value })} />}
                    {rule.scope === 'area' && <input className="inp" style={{ maxWidth: 180 }} placeholder={t('Area')} value={rule.area} onChange={(e) => setRule({ ...rule, area: e.target.value })} />}
                    <select className="inp" style={{ maxWidth: 200 }} value={rule.courier_method_id} onChange={(e) => setRule({ ...rule, courier_method_id: e.target.value })}>
                        <option value="">{t('Send with courier')}</option>
                        {methods.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}
                    </select>
                    <input className="inp" style={{ maxWidth: 90 }} type="number" title={t('Priority')} value={rule.priority} onChange={(e) => setRule({ ...rule, priority: e.target.value })} />
                    <button className="btn pri" disabled={!rule.courier_method_id} onClick={saveRule}>{t('Add Rule')}</button>
                </div>
            </div>

            {editing !== null && (
                <MethodModal method={editing.id ? editing : null} onClose={() => setEditing(null)} />
            )}
        </div>
    );
}
