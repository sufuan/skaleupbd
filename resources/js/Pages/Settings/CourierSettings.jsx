import { useEffect, useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { Button, Card, EmptyState } from '@/Components/UI/DesignSystem';
import PasswordInput from '@/Components/PasswordInput';
import { CourierChip } from '@/Components/Delivery/CourierBadge';
import { fmt } from '@/Pages/Orders/ui';
import {
    dedupeConnectedCouriers,
    normalizeCourierKey,
    validateCourierCredentials,
} from '@/Pages/Delivery/deliveryHelpers';
import { confirmDialog } from '@/lib/confirm';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { AlertTriangle, CheckCircle2, Plus, RefreshCw, Settings, Star, Trash2, Truck } from 'lucide-react';

/** Credential fields per courier. */
export const FIELD_DEFS = {
    PATHAO: [
        ['api_token', 'API Token (Pathao API V2.0)', 'secret', 'From Pathao Merchant Panel > Developer API > API V2.0 (New)'],
        ['refresh_token', 'Refresh Token (V2.0, optional)', 'secret', 'Enables automatic Bearer token refresh before expiry'],
        ['client_email', 'Pathao Panel Email (optional — for Fraud Check)', null, 'Optional: enables Pathao customer success-rate check'],
        ['password', 'Pathao Panel Password (optional — for Fraud Check)', 'secret', 'Optional: enables Pathao customer success-rate check'],
    ],
    STEADFAST: [
        ['api_key', 'API Key', 'secret', 'From Steadfast panel: API keys'],
        ['api_secret', 'Secret Key', 'secret', 'From Steadfast panel: API keys'],
    ],
    CARRYBEE: [
        ['client_id', 'Client ID', null, 'From Carrybee panel: API section'],
        ['client_secret', 'Client Secret', 'secret', 'From Carrybee panel: API section'],
        ['client_context', 'Client Context', 'secret', 'From Carrybee panel: API section'],
        ['store_id', 'Store ID (optional)', null, 'Leave blank - Sync Stores fills this'],
        ['default_weight', 'Default Parcel Weight (kg)', null, 'e.g. 0.5'],
    ],
    PAPERFLY: [
        ['username', 'Paperfly Username', null, 'Username you sign in to Paperfly with'],
        ['password', 'Paperfly Password', 'secret', 'Password you sign in to Paperfly with'],
        ['api_key', 'API Key (optional)', 'secret', 'Provide your API key (optional)'],
    ],
    REDX: [
        ['access_token', 'Access Token', 'secret', 'From redx.com.bd/developer-api'],
        ['pickup_store', 'Pickup Store ID', null, 'Your RedX pickup store ID'],
    ],
    ECOURIER: [
        ['api_key', 'API Key', 'secret', 'From eCourier panel: API credentials'],
        ['api_secret', 'API Secret', 'secret', 'From eCourier panel: API credentials'],
        ['user_id', 'User ID', null, 'From eCourier panel: API credentials'],
    ],
    OTHERS: [],
};

const GUIDE = {
    STEADFAST: 'How to get these: register free at steadfast.com.bd/register, then in the merchant panel open API → Your API keys and copy the Api-Key and Secret-Key.',
    PATHAO: 'Pathao Merchant API V2.0 (New): open merchant.pathao.com/courier/developer-api → API Keys, copy your V2 API Token (and Refresh Token for auto-renewal). Panel Email + Password are optional and used only for customer success-rate checks until Pathao launches V2 Fraud Check.',
    REDX: 'How to get this: open redx.com.bd/developer-api — your access token and pickup store ID are shown on that page.',
    CARRYBEE: 'How to get these: register at merchant.carrybee.com/register and copy Client ID, Client Secret, and Client Context from the API section.',
    ECOURIER: 'How to get these: copy API-KEY, API-SECRET and USER-ID from your eCourier merchant panel API credentials section.',
    PAPERFLY: 'How to connect: enter your Paperfly merchant panel (go.paperfly.com.bd) username and password.',
    OTHERS: 'A manual courier needs no credentials — staff book in the courier branch or app and record the CN number when sending.',
};

const TYPE_LABELS = {
    PATHAO: 'Pathao',
    STEADFAST: 'Steadfast',
    PAPERFLY: 'Paperfly',
    ECOURIER: 'eCourier',
    CARRYBEE: 'Carrybee',
    REDX: 'RedX',
    OTHERS: 'Manual (Other)',
};

const SANDBOX_TYPES = ['PATHAO', 'CARRYBEE', 'REDX'];
const SHARED_FRAUD_TYPES = ['STEADFAST', 'PATHAO', 'PAPERFLY', 'ECOURIER'];

function MethodModal({ method, connectedKeys = new Set(), initialType = 'STEADFAST', onSaved, onClose }) {
    const isNew = !method?.id;
    const [type, setType] = useState(method?.courier_type || initialType || 'STEADFAST');
    const [name, setName] = useState(method?.name || '');
    const [inside, setInside] = useState(method?.charge_inside_dhaka ?? 60);
    const [outside, setOutside] = useState(method?.charge_outside_dhaka ?? 120);
    const [note, setNote] = useState(method?.default_shipping_note || '');
    const [sharedFraudEnabled, setSharedFraudEnabled] = useState(
        SHARED_FRAUD_TYPES.includes(method?.courier_type || initialType) && Boolean(method?.shared_fraud_checker_enabled),
    );
    const [sandbox, setSandbox] = useState(!!method?.sandbox);
    const [formError, setFormError] = useState('');

    const [creds, setCreds] = useState(() => {
        const out = {};
        (FIELD_DEFS[method?.courier_type || initialType || 'STEADFAST'] || []).forEach(([key, , kind]) => {
            const saved = method?.credentials?.[key];
            out[key] = kind === 'check' ? (saved?.value === 'yes') : (saved?.value ?? '');
        });
        return out;
    });

    const isDuplicateChoice = isNew && type !== 'OTHERS' && connectedKeys.has(normalizeCourierKey(type));

    const switchType = (tp) => {
        setType(tp);
        setFormError('');
        setSharedFraudEnabled(false);
        const out = {};
        (FIELD_DEFS[tp] || []).forEach(([key, , kind]) => {
            out[key] = kind === 'check' ? false : '';
        });
        setCreds(out);
        if (!name || Object.values(TYPE_LABELS).includes(name)) {
            setName(TYPE_LABELS[tp]);
        }
    };

    const save = () => {
        setFormError('');
        if (isDuplicateChoice) {
            setFormError(`${TYPE_LABELS[type]} is already connected — configure the existing row instead of creating a duplicate.`);
            return;
        }
        const check = validateCourierCredentials(type, creds, method);
        if (!check.valid) {
            setFormError(check.message);
            return;
        }

        const credentialPayload = Object.fromEntries(
            (FIELD_DEFS[type] || []).map(([key, , kind]) => [
                key,
                kind === 'check' ? (creds[key] ? 'yes' : 'no') : (creds[key] ?? ''),
            ]),
        );

        const payload = {
            name: name || TYPE_LABELS[type],
            courier_type: type,
            charge_inside_dhaka: Number(inside) || 0,
            charge_outside_dhaka: Number(outside) || 0,
            default_shipping_note: note || null,
            sandbox: SANDBOX_TYPES.includes(type) ? sandbox : false,
            shared_fraud_checker_enabled: SHARED_FRAUD_TYPES.includes(type) ? Boolean(sharedFraudEnabled) : false,
            credentials: credentialPayload,
        };

        const done = (page) => {
            if (page?.props?.flash?.error) {
                setFormError(page.props.flash.error);
                return;
            }
            onSaved?.({
                ...(method || {}),
                id: method?.id || Date.now(),
                name: payload.name,
                label: TYPE_LABELS[type] || payload.name,
                courier_type: type,
                is_active: true,
                charge_inside_dhaka: payload.charge_inside_dhaka,
                charge_outside_dhaka: payload.charge_outside_dhaka,
                default_shipping_note: payload.default_shipping_note,
                shared_fraud_checker_enabled: payload.shared_fraud_checker_enabled,
                stores: method?.stores || [],
                credentials: Object.fromEntries(
                    Object.entries(credentialPayload).map(([k, v]) => [
                        k,
                        { set: Boolean(String(v).trim()) || Boolean(method?.credentials?.[k]?.set) },
                    ]),
                ),
            });
            onClose();
        };

        const onError = (errs) => {
            const first = Object.values(errs || {})[0];
            setFormError(first ? String(first) : t('Could not save courier. Please check all required fields.'));
        };

        if (isNew) {
            router.post('/settings/couriers', payload, { onSuccess: done, onError, preserveScroll: true });
        } else {
            router.patch(`/settings/couriers/${method.id}`, payload, { onSuccess: done, onError, preserveScroll: true });
        }
    };

    return (
        <div className="overlay" style={{ padding: 16, alignItems: 'center' }} onClick={onClose}>
            <div
                className="modal"
                style={{ maxWidth: 560, maxHeight: 'calc(100dvh - 32px)', display: 'flex', flexDirection: 'column', padding: 0, overflow: 'hidden' }}
                onClick={(e) => e.stopPropagation()}
            >
                <div style={{ overflowY: 'auto', padding: '22px 22px 12px' }}>
                    <h3 style={{ marginTop: 0 }}>{isNew ? t('Add Courier') : `${t('Configure')} — ${method.label}`}</h3>

                    {formError && (
                        <div className="dlv-alert is-bad mb-3 text-[12.5px]" role="alert">
                            <span>{t(formError)}</span>
                        </div>
                    )}

                    {isNew && (
                        <div className="frow">
                            <label className="fl">{t('Courier')}</label>
                            <select className="sn-select" value={type} onChange={(e) => switchType(e.target.value)}>
                                {Object.entries(TYPE_LABELS).map(([k, v]) => {
                                    const already = k !== 'OTHERS' && connectedKeys.has(normalizeCourierKey(k));
                                    return (
                                        <option key={k} value={k} disabled={already}>
                                            {t(v)}{already ? ` (${t('Already connected')})` : ''}
                                        </option>
                                    );
                                })}
                            </select>
                        </div>
                    )}

                    {(FIELD_DEFS[type] || []).map(([key, label, kind, placeholder]) => (
                        <div className="frow mt16" key={key}>
                            <label className="fl">{t(label)}</label>
                            {kind === 'check' ? (
                                <input
                                    type="checkbox"
                                    checked={!!creds[key]}
                                    onChange={(e) => setCreds({ ...creds, [key]: e.target.checked })}
                                />
                            ) : kind === 'secret' ? (
                                <PasswordInput
                                    className="sn-input"
                                    autoComplete="new-password"
                                    value={creds[key] ?? ''}
                                    placeholder={method?.credentials?.[key]?.set
                                        ? `•••••••• ${t('Saved')} — ${t('leave blank to keep')}`
                                        : t(placeholder || '')}
                                    onChange={(e) => setCreds({ ...creds, [key]: e.target.value })}
                                />
                            ) : (
                                <input
                                    className="sn-input"
                                    type="text"
                                    autoComplete="new-password"
                                    value={creds[key] ?? ''}
                                    placeholder={t(placeholder || '')}
                                    onChange={(e) => setCreds({ ...creds, [key]: e.target.value })}
                                />
                            )}
                        </div>
                    ))}

                    {GUIDE[type] && <p className="text-[12px] text-[var(--mut)] mt-3">{t(GUIDE[type])}</p>}

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 mt-4">
                        <div className="frow">
                            <label className="fl">{t('Inside Dhaka Charge')}</label>
                            <input className="sn-input sn-num" type="number" value={inside} onChange={(e) => setInside(e.target.value)} />
                        </div>
                        <div className="frow">
                            <label className="fl">{t('Outside Dhaka Charge')}</label>
                            <input className="sn-input sn-num" type="number" value={outside} onChange={(e) => setOutside(e.target.value)} />
                        </div>
                    </div>

                    <div className="frow mt16">
                        <label className="fl">{t('Default Shipping Note')}</label>
                        <input className="sn-input" value={note} onChange={(e) => setNote(e.target.value)} />
                    </div>

                    {SANDBOX_TYPES.includes(type) && (
                        <div className="mt-3">
                            <label className="inline-flex items-center gap-2 cursor-pointer text-[12px] text-[var(--mut)]">
                                <input
                                    type="checkbox"
                                    checked={sandbox}
                                    onChange={(e) => setSandbox(e.target.checked)}
                                />
                                <span>{t('Use Sandbox / Test Environment (e.g. courier-api-sandbox.pathao.com)')}</span>
                            </label>
                        </div>
                    )}

                    {SHARED_FRAUD_TYPES.includes(type) && (
                        <div className="mt-4 rounded-lg border border-[var(--line)] bg-[var(--bg)] p-3">
                            <label className="flex items-start gap-2.5 cursor-pointer text-[12.5px] text-[var(--ink)]">
                                <input
                                    type="checkbox"
                                    className="mt-0.5"
                                    checked={sharedFraudEnabled}
                                    onChange={(e) => setSharedFraudEnabled(e.target.checked)}
                                />
                                <span>
                                    <span className="font-medium block">
                                        {t('Allow my connected :courier API to be used as a shared platform Fraud Checker fallback when the central Fraud Checker API is unavailable or reaches its limit.', { courier: TYPE_LABELS[type] || type })}
                                    </span>
                                    <span className="block text-[11.5px] text-[var(--mut)] mt-1 leading-relaxed">
                                        {t('Your connected credentials may be used only for authorized read-only phone-number fraud checks requested by platform sellers. Your parcel bookings, delivery history, shipment information and other courier data will never be accessed.')}
                                    </span>
                                </span>
                            </label>
                        </div>
                    )}
                </div>

                <div
                    className="frow"
                    style={{
                        display: 'flex',
                        gap: 8,
                        padding: '14px 22px 18px',
                        justifyContent: 'flex-end',
                        borderTop: '1px solid var(--line)',
                        flexShrink: 0,
                    }}
                >
                    <Button variant="secondary" onClick={onClose}>{t('Cancel')}</Button>
                    <Button variant="primary" disabled={isDuplicateChoice} onClick={save}>{t('Verify & Connect')}</Button>
                </div>
            </div>
        </div>
    );
}

export default function CourierSettings({ couriers }) {
    const { methods = [], rules = [], products = [] } = couriers || {};
    const [sessionMethods, setSessionMethods] = useState(methods);

    useEffect(() => {
        setSessionMethods(methods);
    }, [methods]);

    // Enforces strict rule: only truly connected couriers render — ZERO Off rows, ZERO duplicates.
    const connectedMethods = useMemo(
        () => dedupeConnectedCouriers(sessionMethods),
        [sessionMethods],
    );

    const connectedKeys = useMemo(
        () => new Set(connectedMethods.map((m) => m.key)),
        [connectedMethods],
    );

    const unconnectedCore = useMemo(
        () => ['PATHAO', 'STEADFAST', 'PAPERFLY', 'ECOURIER', 'CARRYBEE', 'REDX']
            .filter((tp) => !connectedKeys.has(normalizeCourierKey(tp))),
        [connectedKeys],
    );

    const [editing, setEditing] = useState(null); // null | { initialType? } | method
    const [rule, setRule] = useState({
        scope: 'district',
        product_id: '',
        category: '',
        district: '',
        area: '',
        courier_method_id: '',
        priority: 10,
    });

    const saveRule = () => {
        router.post('/settings/courier-rules', {
            scope: rule.scope,
            product_id: rule.scope === 'product' ? Number(rule.product_id) || null : null,
            category: rule.scope === 'category' ? rule.category : null,
            district: rule.scope === 'district' ? rule.district : null,
            area: rule.scope === 'area' ? rule.area : null,
            courier_method_id: Number(rule.courier_method_id),
            priority: Number(rule.priority) || 10,
        }, {
            onSuccess: () => setRule({
                scope: 'district',
                product_id: '',
                category: '',
                district: '',
                area: '',
                courier_method_id: '',
                priority: 10,
            }),
        });
    };

    const disconnectMethod = async (m) => {
        if (!(await confirmDialog(t('Disconnect and remove this courier connection?')))) return;
        setSessionMethods((prev) => prev.filter((item) => item.id !== m.id));
        router.delete(`/settings/couriers/${m.id}`);
    };

    return (
        <div className="space-y-4">
            <Card
                title={t('Courier Integration')}
                subtitle={t('Only verified, connected courier accounts appear below (zero Off or duplicate rows). Delivery charges live here per courier.')}
                action={(
                    <Button
                        variant="primary"
                        size="sm"
                        onClick={() => setEditing({ initialType: unconnectedCore[0] || 'OTHERS' })}
                    >
                        <Plus size={14} aria-hidden="true" />
                        <span>{t('Add Courier')}</span>
                    </Button>
                )}
            >
                {connectedMethods.length === 0 ? (
                    <EmptyState
                        icon={Truck}
                        title={t('No courier connected yet')}
                        description={t('Connect Pathao, Steadfast, Paperfly, or Carrybee with valid API credentials to book parcels directly.')}
                        action={(
                            <Button
                                variant="primary"
                                size="sm"
                                onClick={() => setEditing({ initialType: 'PATHAO' })}
                            >
                                {t('Connect First Courier')}
                            </Button>
                        )}
                    />
                ) : (
                    <div className="space-y-2.5">
                        {connectedMethods.map((m) => (
                            <div className="conn-row" key={m.key}>
                                <div className="flex-1 min-w-0">
                                    <div className="flex items-center gap-2 flex-wrap">
                                        <CourierChip name={m.label} />
                                        <span className="ord-chip is-ok">
                                            <CheckCircle2 size={11} aria-hidden="true" />
                                            <span>{t('Connected')}</span>
                                        </span>
                                        {m.is_default && (
                                            <span className="ord-chip is-on">
                                                <Star size={11} aria-hidden="true" />
                                                <span>{t('Default')}</span>
                                            </span>
                                        )}
                                        {m.is_preferred && <span className="ord-chip">{t('Fallback')}</span>}
                                        {m.courier_type === 'PATHAO' && m.api_version && (
                                            <span className="ord-chip">{m.api_version === 'v2' ? 'API V2.0' : 'API V1'}</span>
                                        )}
                                        {SHARED_FRAUD_TYPES.includes(m.courier_type) && m.shared_fraud_checker_enabled && (
                                            <span className="ord-chip is-on">{t('Shared Fraud Fallback: On')}</span>
                                        )}
                                    </div>
                                    <div className="text-[12px] text-[var(--mut)] mt-1.5 sn-num">
                                        {t('Inside Dhaka')}: {fmt(m.charge_inside_dhaka)} · {t('Outside Dhaka')}: {fmt(m.charge_outside_dhaka)}
                                        {(m.stores || []).length > 0 && ` · ${toLocaleDigits(m.stores.length)} ${t('pickup stores')}`}
                                    </div>
                                    {SHARED_FRAUD_TYPES.includes(m.courier_type) && (
                                        <label className="mt-2 inline-flex items-start gap-2 cursor-pointer text-[12px] text-[var(--mut)]">
                                            <input
                                                type="checkbox"
                                                className="mt-0.5"
                                                checked={Boolean(m.shared_fraud_checker_enabled)}
                                                onChange={(e) => {
                                                    const next = e.target.checked;
                                                    setSessionMethods((prev) => prev.map((x) => (x.id === m.id ? { ...x, shared_fraud_checker_enabled: next } : x)));
                                                    router.post(`/settings/couriers/${m.id}/shared-fraud`, { enabled: next }, { preserveScroll: true });
                                                }}
                                            />
                                            <span>{t('Allow my connected :courier API to be used as a shared platform Fraud Checker fallback (Fraud Checker endpoint only).', { courier: m.label })}</span>
                                        </label>
                                    )}
                                    {m.webhook_unverified && (
                                        <div className="flex items-center gap-1.5 text-[12px] text-[var(--warn)] mt-1.5">
                                            <AlertTriangle size={13} aria-hidden="true" />
                                            <span>{t('No webhook secret saved — automatic delivery status updates for this courier are off.')}</span>
                                        </div>
                                    )}
                                </div>
                                <div className="flex flex-wrap items-center gap-1.5">
                                    <Button variant="secondary" size="sm" onClick={() => setEditing(m)}>
                                        <Settings size={13} aria-hidden="true" />
                                        <span>{t('Configure')}</span>
                                    </Button>
                                    {(m.courier_type === 'PATHAO' || m.courier_type === 'CARRYBEE') && (
                                        <Button
                                            variant="secondary"
                                            size="sm"
                                            onClick={() => router.post(`/settings/couriers/${m.id}/sync-stores`)}
                                        >
                                            <RefreshCw size={13} aria-hidden="true" />
                                            <span>{t('Sync Stores')}</span>
                                        </Button>
                                    )}
                                    {!m.is_default && (
                                        <Button
                                            variant="secondary"
                                            size="sm"
                                            onClick={() => {
                                                setSessionMethods((prev) => prev.map((x) => ({ ...x, is_default: x.id === m.id })));
                                                router.post(`/settings/couriers/${m.id}/default`);
                                            }}
                                        >
                                            {t('Set Default')}
                                        </Button>
                                    )}
                                    {!m.is_preferred && (
                                        <Button
                                            variant="secondary"
                                            size="sm"
                                            onClick={() => {
                                                setSessionMethods((prev) => prev.map((x) => ({ ...x, is_preferred: x.id === m.id })));
                                                router.post(`/settings/couriers/${m.id}/preferred`);
                                            }}
                                        >
                                            {t('Set Fallback')}
                                        </Button>
                                    )}
                                    <Button variant="danger" size="sm" onClick={() => disconnectMethod(m)}>
                                        <Trash2 size={13} aria-hidden="true" />
                                        <span>{t('Disconnect')}</span>
                                    </Button>
                                </div>
                            </div>
                        ))}
                    </div>
                )}

                {unconnectedCore.length > 0 && (
                    <div className="ord-unconnected mt-4">
                        <div className="ord-unconnected-lbl">{t('Available to connect')}:</div>
                        <div className="ord-unconnected-list">
                            {unconnectedCore.map((tp) => (
                                <button
                                    key={tp}
                                    type="button"
                                    className="ord-unconnected-link cursor-pointer"
                                    onClick={() => setEditing({ initialType: tp })}
                                >
                                    <Plus size={12} aria-hidden="true" />
                                    <span>{t(TYPE_LABELS[tp])}</span>
                                </button>
                            ))}
                        </div>
                    </div>
                )}
            </Card>

            <Card
                title={t('Which courier is suggested')}
                subtitle={t('Rules are checked in order: order pick, matching rules below, Default courier, then highest connected success rate.')}
            >
                {(rules || []).length === 0 ? (
                    <p className="text-[12.5px] text-[var(--mut)] mb-3">
                        {t('No routing rules added yet — Default courier is used automatically.')}
                    </p>
                ) : (
                    <div className="space-y-2 mb-3">
                        {rules.map((r) => (
                            <div className="conn-row" key={r.id}>
                                <div className="flex-1 min-w-0">
                                    <span className="font-bold text-[13px] text-[var(--ink)]">
                                        {t(
                                            r.scope === 'product'
                                                ? 'Product rule'
                                                : r.scope === 'category'
                                                    ? 'Category rule'
                                                    : r.scope === 'district'
                                                        ? 'District rule'
                                                        : 'Area rule',
                                        )}
                                    </span>
                                    <span className="text-[12px] text-[var(--mut)]">
                                        {': '}
                                        {r.scope === 'product'
                                            ? (products.find((p) => p.id === r.product_id)?.name || r.product_id)
                                            : r.scope === 'category'
                                                ? r.category
                                                : r.scope === 'district'
                                                    ? r.district
                                                    : r.area}
                                        {' → '}
                                        <strong className="text-[var(--ink)]">{r.method_label}</strong>
                                        {' · '}
                                        {t('Priority')} {toLocaleDigits(r.priority)}
                                    </span>
                                </div>
                                <Button
                                    variant="secondary"
                                    size="sm"
                                    onClick={async () => {
                                        if (await confirmDialog(t('Remove this rule?'))) {
                                            router.delete(`/settings/courier-rules/${r.id}`);
                                        }
                                    }}
                                >
                                    {t('Remove')}
                                </Button>
                            </div>
                        ))}
                    </div>
                )}

                <div className="flex flex-wrap items-center gap-2">
                    <select
                        className="sn-select"
                        style={{ maxWidth: 165 }}
                        value={rule.scope}
                        onChange={(e) => setRule({ ...rule, scope: e.target.value })}
                    >
                        <option value="product">{t('Product rule')}</option>
                        <option value="category">{t('Category rule')}</option>
                        <option value="district">{t('District rule')}</option>
                        <option value="area">{t('Area rule')}</option>
                    </select>
                    {rule.scope === 'product' && (
                        <select
                            className="sn-select"
                            style={{ maxWidth: 220 }}
                            value={rule.product_id}
                            onChange={(e) => setRule({ ...rule, product_id: e.target.value })}
                        >
                            <option value="">{t('Pick the product')}</option>
                            {products.map((p) => <option key={p.id} value={p.id}>{p.name} ({p.sku})</option>)}
                        </select>
                    )}
                    {rule.scope === 'category' && (
                        <input
                            className="sn-input"
                            style={{ maxWidth: 200 }}
                            placeholder={t('Category word in the product name')}
                            value={rule.category}
                            onChange={(e) => setRule({ ...rule, category: e.target.value })}
                        />
                    )}
                    {rule.scope === 'district' && (
                        <input
                            className="sn-input"
                            style={{ maxWidth: 180 }}
                            placeholder={t('District')}
                            value={rule.district}
                            onChange={(e) => setRule({ ...rule, district: e.target.value })}
                        />
                    )}
                    {rule.scope === 'area' && (
                        <input
                            className="sn-input"
                            style={{ maxWidth: 180 }}
                            placeholder={t('Area')}
                            value={rule.area}
                            onChange={(e) => setRule({ ...rule, area: e.target.value })}
                        />
                    )}
                    <select
                        className="sn-select"
                        style={{ maxWidth: 200 }}
                        value={rule.courier_method_id}
                        onChange={(e) => setRule({ ...rule, courier_method_id: e.target.value })}
                    >
                        <option value="">{t('Send with courier')}</option>
                        {connectedMethods.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}
                    </select>
                    <input
                        className="sn-input sn-num"
                        style={{ maxWidth: 90 }}
                        type="number"
                        title={t('Priority')}
                        value={rule.priority}
                        onChange={(e) => setRule({ ...rule, priority: e.target.value })}
                    />
                    <Button variant="primary" size="sm" disabled={!rule.courier_method_id} onClick={saveRule}>
                        {t('Add Rule')}
                    </Button>
                </div>
            </Card>

            {editing !== null && (
                <MethodModal
                    method={editing.id ? editing : null}
                    initialType={editing.initialType || 'STEADFAST'}
                    connectedKeys={connectedKeys}
                    onSaved={(saved) => {
                        setSessionMethods((prev) => {
                            const exists = prev.some((x) => x.id === saved.id);
                            if (exists) return prev.map((x) => (x.id === saved.id ? saved : x));
                            return [...prev, saved];
                        });
                    }}
                    onClose={() => setEditing(null)}
                />
            )}
        </div>
    );
}
