import CourierSettings from './CourierSettings';
import PixelSettings from './PixelSettings';
import PaymentGatewayForm from './PaymentGatewayForm';
import StaffRoles from './StaffRoles';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { confirmDialog } from '@/lib/confirm';
import './settings.css';

const GROUP_SUB = {
    home: 'Everything about your shop, in four groups. Nothing is more than two clicks away.',
    business: "Your shop's identity and payout accounts.",
    api: 'Connect couriers, messages, your website and apps.',
    calls: 'Order sources, message templates and call setup.',
    ai: 'How the AI answers, negotiates and learns for your shop.',
    security: 'Login devices, deletion history and advanced options.',
    staff: 'Who can do what in your shop.',
    packages: 'Point packs, pricing and registration checks.',
};
const GROUPS = [
    { id: 'home', label: 'Settings Dashboard', tabs: [] },
    { id: 'business', label: 'Business Settings', tabs: [['profile', 'Business Profile'], ['merchant', 'Merchant Profile']] },
    { id: 'api', label: 'API Connection', tabs: [['courier', 'Courier Integration'], ['channels', 'Messaging Channels'], ['app', 'App Integration'], ['website', 'Website Integration'], ['gateway', 'Payment Gateway']] },
    { id: 'calls', label: 'Calls & Orders', tabs: [['sources', 'Order Sources'], ['templates', 'Templates'], ['pbx', 'PBX & Auto Call']] },
    { id: 'ai', label: 'AI & Auto Reply', tabs: [['training', 'AI Training'], ['brain', 'Rule Brain'], ['ailvl', 'AI Reply'], ['negotiation', 'Price & Negotiation'], ['knowledge', 'Knowledge']] },
    { id: 'security', label: 'Security & Records', tabs: [['devices', 'Device Approvals'], ['records', 'Deletion Logs & History'], ['advanced', 'Advanced Settings']] },
];

function Sw({ on = false }) {
    const [v, setV] = useState(on);
    return <button className={`switch ${v ? 'on' : ''}`} onClick={() => setV(!v)} aria-label="toggle" />;
}
function SaveBar() {
    return <div className="flex mt16"><span className="spacer" /><button className="btn pri">{t('Save Changes')}</button></div>;
}
// Local form state that follows the server value until the user edits it.
// A plain useEffect sync wipes unsaved edits in THIS section whenever a
// sibling section's save reloads the page props (the Advanced Settings
// silent-loss trap); with the diverged check, an edited section keeps its
// edits across other sections' saves, while a clean section still picks
// up fresh server values.
function useSyncedState(serverValue) {
    const [value, setValue] = useState(serverValue);
    const prevServer = useRef(serverValue);
    useEffect(() => {
        setValue((cur) => (JSON.stringify(cur) === JSON.stringify(prevServer.current) ? serverValue : cur));
        prevServer.current = serverValue;
    }, [serverValue]);
    return [value, setValue];
}
// Shown in place of a shop-scoped form when there is no shop in scope
// (a platform admin outside view-as): the honest state, with no save
// path into a phantom business 0.
function ShopScopeNotice() {
    return (
        <div className="card"><h3>{t('These settings belong to a shop')}</h3>
            <div className="card-sub">{t('You are signed in as the platform admin, so there is no shop here to change. Open a shop from All Sellers and use View shop to see its settings.')}</div>
        </div>
    );
}
function Field({ label, value, type = 'text', area = false }) {
    // Display-only values (issued keys, endpoints): readOnly so the box
    // never pretends an edit here would save anywhere.
    return <div className="frow"><label className="fl">{t(label)}</label>{area
        ? <textarea className="inp" rows="3" defaultValue={value} readOnly />
        : <input className="inp" type={type} defaultValue={value} readOnly />}</div>;
}
function ConnRow({ name, desc, status, pillCls }) {
    return (
        <div className="conn-row">
            <div className="conn-ic"><b>{name[0]}</b></div>
            <div style={{ flex: 1 }}><div className="b">{name}</div><div className="sm mut">{t(desc)}</div></div>
            <span className={`pill ${pillCls}`}>{t(status)}</span>
        </div>
    );
}

// Where each checklist item is completed - the "Set up" button takes
// the seller straight there (it previously did nothing at all).
const SETUP_TARGETS = {
    'Business profile filled': ['business', 'profile'],
    'At least one courier connected': ['api', 'courier'],
    'Facebook Page connected': ['api', 'channels'],
    'WhatsApp connected': ['api', 'channels'],
    'Order sources set up': ['calls', 'sources'],
    'AI reply level chosen': ['ai', 'ailvl'],
};

const SEARCH_INDEX = [
    ['courier pathao steadfast delivery', 'api', 'courier', 'Courier Integration'],
    ['whatsapp facebook messenger instagram channel', 'api', 'channels', 'Messaging Channels'],
    ['api key app integration', 'api', 'app', 'App Integration'],
    ['website woocommerce store', 'api', 'website', 'Website Integration'],
    ['payment gateway bkash nagad bank payout', 'api', 'gateway', 'Payment Gateway'],
    ['business profile shop name address', 'business', 'profile', 'Business Profile'],
    ['merchant trade licence tin bank account', 'business', 'merchant', 'Merchant Profile'],
    ['order sources', 'calls', 'sources', 'Order Sources'],
    ['templates sms invoice slip', 'calls', 'templates', 'Templates'],
    ['pbx call auto call minutes', 'calls', 'pbx', 'PBX & Auto Call'],
    ['ai training shop rules saved q&a delivery test teach', 'ai', 'training', 'AI Training'],
    ['ai rule brain reply', 'ai', 'brain', 'Rule Brain'],
    ['ai reply level model', 'ai', 'ailvl', 'AI Reply'],
    ['negotiation price discount', 'ai', 'negotiation', 'Price & Negotiation'],
    ['knowledge notes', 'ai', 'knowledge', 'Knowledge'],
    ['device approval login security two factor', 'security', 'devices', 'Device Approvals'],
    ['deletion logs history', 'security', 'records', 'Deletion Logs & History'],
    ['advanced order form inventory finance toggles', 'security', 'advanced', 'Advanced Settings'],
];
const GROUP_CARDS = [
    ['business', 'Business Settings', "Your shop's identity and payout accounts.", 'Business Profile · Merchant Profile'],
    ['api', 'API Connection', 'Connect couriers, messages, your website and apps.', 'Courier · Messaging Channels · App · Website'],
    ['calls', 'Calls & Orders', 'Order sources, message templates and call setup.', 'Order Sources · Templates · PBX & Auto Call'],
    ['security', 'Security & Records', 'Login devices, deletion history and advanced options.', 'Device Approvals · Deletion Logs · Advanced'],
];
function Home({ home, onSetup, onGo }) {
    const checks = (home?.checks || []).map((c) => [c.label, c.done]);
    const cards = (home?.cards || []);
    const done = checks.filter((c) => c[1]).length;
    const [q, setQ] = useState('');
    const words = q.trim().toLowerCase().split(/\s+/).filter(Boolean);
    const results = words.length ? SEARCH_INDEX.filter(([keys]) => words.some((w) => keys.includes(w))) : [];
    const summaryFor = (id) => {
        const c = cards.find((x) => (x.label || '').toLowerCase().startsWith(id === 'api' ? 'api' : id));
        return c ? c.value : '';
    };
    return (
        <>
            <div className="setx-search">
                <input className="inp" placeholder={t('Search settings — try: courier, whatsapp, bank, device...')} value={q} onChange={(e) => setQ(e.target.value)} />
                {results.length > 0 && (
                    <div className="setx-results">
                        {results.map(([keys, gid, tid, label]) => (
                            <button key={label} className="setx-result" onClick={() => onGo(gid, tid)}>{t(label)}<span>{t(GROUPS.find((g) => g.id === gid)?.label || '')}</span></button>
                        ))}
                    </div>
                )}
            </div>
            <div className="card setx-card">
                <div className="setx-check-head"><h3>{t('Your shop setup')}</h3><span className="setx-done-pill">{done} {t('of')} {checks.length} {t('done')}</span></div>
                <div style={{ marginTop: 10 }}>
                {checks.map(([label, ok]) => (
                    <div className="setx-check" key={label}>
                        {ok
                            ? <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#16A34A" strokeWidth="3" strokeLinecap="round" strokeLinejoin="round"><path d="M20 6 9 17l-5-5" /></svg>
                            : <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#D97706" strokeWidth="2.5"><circle cx="12" cy="12" r="9" /></svg>}
                        {t(label)}
                        {!ok && SETUP_TARGETS[label] && <button className="btn" onClick={() => onSetup(label)}>{t('Set up')}</button>}
                    </div>
                ))}
                </div>
            </div>
            <div className="setx-grid">
                {GROUP_CARDS.map(([id, label, desc, inside]) => (
                    <button key={id} className="setx-group" onClick={() => onGo(id)}>
                        <h3>{t(label)}</h3><p>{t(desc)}</p>
                        {summaryFor(id) && <div className="setx-summary">{t(summaryFor(id))}</div>}
                        <div className="setx-inside">{t('Inside')}: {t(inside)}</div>
                    </button>
                ))}
            </div>
        </>
    );
}

const SETTINGS_PAGES = [
    ['Account', [
        ['merchant', 'Merchant Profile', 'business', 'merchant'],
        ['staff', 'User & Role', 'staff', null],
        ['devices', 'Device Approvals', 'security', 'devices'],
    ]],
    ['Business', [
        ['profile', 'Business Profile', 'business', 'profile'],
        ['features', 'Features & Menu', 'features', null],
        ['courier', 'Courier Integration', 'api', 'courier'],
        ['website', 'Website Integration', 'api', 'website'],
        ['channels', 'Messaging Channels', 'api', 'channels'],
        ['app', 'App Integration', 'api', 'app'],
        ['templates', 'Templates', 'calls', 'templates'],
        ['sources', 'Order Sources', 'calls', 'sources'],
        ['deletion', 'Deletion Logs', 'security', 'records'],
        ['advanced', 'Advanced Settings', 'security', 'advanced'],
    ]],
    ['Scalenow Bd', [
        ['home', 'Settings Dashboard', 'home', null],
        ['gateway', 'Payment Gateway', 'api', 'gateway'],
        ['pbx', 'PBX & Auto Call', 'calls', 'pbx'],
        ['ai', 'AI & Auto Reply', 'ai', 'training'],
    ]],
];
function FeaturesMenu({ m2 }) {
    const MODULES = ['Orders', 'POS', 'Delivery', 'Inventory', 'Messages', 'Purchase', 'Task & Follow-up', 'Call Center', 'Work Inbox', 'Ads', 'Marketing', 'Customers', 'Storefront', 'HRM', 'Finance', 'Reports', 'Points & Billing'];
    const [hidden, setHidden] = useState(m2?.features_menu?.hidden || []);
    useEffect(() => { setHidden(m2?.features_menu?.hidden || []); }, [m2]);
    const toggle = (m) => setHidden(hidden.includes(m) ? hidden.filter((x) => x !== m) : [...hidden, m]);
    return (
        <div className="card setx-card"><h3>{t('Features & Menu')}</h3>
            <div className="card-sub">{t('Turn off modules your shop does not use - they disappear from the sidebar for everyone in this shop')}</div>
            {MODULES.map((m) => (
                <div className="conn-row" key={m}><div style={{ flex: 1 }}><div className="b">{t(m)}</div></div>
                    <button type="button" className={`switch ${hidden.includes(m) ? '' : 'on'}`} aria-label={`toggle ${m}`} onClick={() => toggle(m)} /></div>
            ))}
            <div className="setx-save"><button className="btn pri" onClick={() => router.post('/settings/features-menu', { hidden }, { preserveScroll: true })}>{t('Save Changes')}</button></div>
        </div>
    );
}

function Business({ tab, m2 }) {
    if (tab === 'merchant') return <MerchantProfileForm m2={m2} />;
    return <BusinessProfileForm m2={m2} />;
}

function MerchantProfileForm({ m2 }) {
    const form = useForm({ ...(m2.merchant || {}) });
    return (
        <form className="card" onSubmit={(e) => { e.preventDefault(); form.post('/settings/merchant', { preserveScroll: true }); }}>
            <h3>{t('Merchant Profile')}</h3><div className="card-sub">{t('Verification details for courier and payment')}</div>
            <div className="frow"><label className="fl">{t('Trade Licence No.')}</label><input className="inp" value={form.data.trade_licence || ''} onChange={(e) => form.setData('trade_licence', e.target.value)} /></div>
            <div className="frow"><label className="fl">{t('TIN')}</label><input className="inp" value={form.data.tin || ''} onChange={(e) => form.setData('tin', e.target.value)} /></div>
            <div className="frow"><label className="fl">{t('Bank Account Name')}</label><input className="inp" value={form.data.bank_account_name || ''} onChange={(e) => form.setData('bank_account_name', e.target.value)} /></div>
            <div className="frow"><label className="fl">{t('Bank / Branch')}</label><input className="inp" value={form.data.bank_branch || ''} onChange={(e) => form.setData('bank_branch', e.target.value)} /></div>
            <div className="frow"><label className="fl">{t('Account Number')}</label><input className="inp" value={form.data.account_number || ''} onChange={(e) => form.setData('account_number', e.target.value)} /></div>
            <div className="flex mt16"><span className="spacer" /><button type="submit" className="btn pri" disabled={form.processing}>{t('Save Changes')}</button></div>
        </form>
    );
}

function BusinessProfileForm({ m2 }) {
    const form = useForm({ owner_name: '', email: '', category: 'Fashion & Lifestyle', website: '', currency: 'BDT', timezone: 'Asia/Dhaka', language: 'English', facebook_page: '', ...m2.business });
    const F = (label, key, opts) => (
        <div className="frow"><label className="fl">{t(label)}</label>
            {opts ? <select className="inp" value={form.data[key] || ''} onChange={(e) => form.setData(key, e.target.value)}>{opts.map((o) => <option key={o} value={o}>{t(o)}</option>)}</select>
                : <input className="inp" value={form.data[key] || ''} onChange={(e) => form.setData(key, e.target.value)} />}</div>
    );
    return (
        <form className="card setx-card" onSubmit={(e) => { e.preventDefault(); form.post('/settings/business', { preserveScroll: true }); }}>
            <div className="setx-form2">
                {F('Business Name', 'name')}{F('Owner Name', 'owner_name')}
                {F('Phone', 'mobile')}{F('Email', 'email')}
                {F('Business Category', 'category', ['Fashion & Lifestyle', 'Electronics', 'Grocery & Food', 'Health & Beauty', 'Home & Living', 'Other'])}
                {F('Website', 'website')}
                {F('Currency', 'currency', ['BDT', 'USD'])}
                {F('Timezone', 'timezone', ['Asia/Dhaka', 'Asia/Kolkata', 'UTC'])}
                {F('Language', 'language', ['English', 'Bangla'])}
                {F('Facebook Page', 'facebook_page')}
                <div className="frow full"><label className="fl">{t('Address')}</label><textarea className="inp" rows="3" value={form.data.address || ''} onChange={(e) => form.setData('address', e.target.value)} /></div>
                <div className="frow"><label className="fl">{t('Invoice Prefix')}</label><input className="inp" value={form.data.invoice_slug} onChange={(e) => form.setData('invoice_slug', e.target.value)} />
                    <div className="sm mut mt8">{t('Invoice numbers look like')} {form.data.invoice_slug || 'OB'}287 - {t('changing the prefix only affects new orders')}</div></div>
                <div className="frow"><label className="fl">{t('Default Delivery Charge (৳)')}</label><input className="inp" type="number" min="0" value={form.data.default_delivery_cost} onChange={(e) => form.setData('default_delivery_cost', e.target.value)} /></div>
                <div className="frow"><label className="fl">{t('Default Delivery Charge Outside Dhaka (৳)')}</label><input className="inp" type="number" min="0" value={form.data.default_delivery_cost_outside ?? ''} onChange={(e) => form.setData('default_delivery_cost_outside', e.target.value)} /></div>
            </div>
            <div className="setx-save"><button type="submit" className="btn pri" disabled={form.processing}>{t('Save Changes')}</button></div>
        </form>
    );
}

function AutoApproveForm({ data }) {
    const blank = { auto_approve_enabled: data?.enabled ?? true, auto_approve_threshold: data?.threshold ?? 60 };
    const form = useForm(blank);
    useEffect(() => { form.setData(blank); }, [data]);
    return (
        <form className="card" style={{ marginBottom: 16 }} onSubmit={(e) => { e.preventDefault(); form.post('/settings/auto-approve', { preserveScroll: true }); }}>
            <div className="conn-row">
                <div style={{ flex: 1 }}>
                    <div className="b">{t('Auto-approve trusted customers')}</div>
                    <div className="sm mut">{t('Orders from customers at or above this rate go straight to Ready to Ship. Others wait in the Order List for manual confirmation.')}</div>
                </div>
                <button type="button" className={`switch ${form.data.auto_approve_enabled ? 'on' : ''}`} aria-label="toggle auto-approve"
                    onClick={() => form.setData('auto_approve_enabled', !form.data.auto_approve_enabled)} />
            </div>
            <div className="frow"><label className="fl">{t('Minimum success rate %')}</label>
                <input className="inp" type="number" min="1" max="100" style={{ maxWidth: 140 }} value={form.data.auto_approve_threshold}
                    onChange={(e) => form.setData('auto_approve_threshold', e.target.value)} /></div>
            <div className="flex mt16"><span className="spacer" /><button className="btn pri" disabled={form.processing}>{t('Save Changes')}</button></div>
        </form>
    );
}

function Api({ tab, couriers, autoApprove, channels, myChannels, channelsPlatform, channelsReadOnly, paymentGateway, platformPaymentGateway, integration, woo = null, pixel = null, hasShop = true, m2 = null, onGo = null }) {
    if (tab === 'channels') return (
        <>
            {channelsPlatform && <ChannelsForm channels={channels} />}
            {myChannels && <SellerChannelsForm data={myChannels} readOnly={channelsReadOnly} />}
        </>
    );
    if (tab === 'gateway') return (
        <>
            {paymentGateway && (
                <PaymentGatewayForm
                    title={t('Payment Gateway - your shop')}
                    subtitle={t('Your own merchant accounts. Your customers pay YOU here - for example the advance-payment numbers shown on your storefront. Only your shop sees these.')}
                    data={paymentGateway}
                    action="/settings/payment-gateway"
                    saveLabel={t('Save - your shop')}
                />
            )}
            {platformPaymentGateway && (
                <div style={{ marginTop: paymentGateway ? 12 : 0 }}>
                    <PaymentGatewayForm
                        title={t('Payment Gateway - platform (Scalenow Bd)')}
                        subtitle={t('The platform\'s own merchant accounts. Sellers pay US for points packs with these numbers - they appear on every seller\'s Billing page. Sellers never see or change these.')}
                        data={platformPaymentGateway}
                        action="/settings/payment-gateway/platform"
                        saveLabel={t('Save - platform')}
                    />
                </div>
            )}
        </>
    );
    if (tab === 'app') {
        if (!hasShop) return <ShopScopeNotice />;
        const ig = m2?.integrations || {};
        const card = (name, desc, on, status, action) => (
            <div className="conn-row" key={name}>
                <div className="conn-ic"><b>{name[0]}</b></div>
                <div style={{ flex: 1 }}><div className="b">{name}</div><div className="sm mut">{t(desc)}</div></div>
                <span className={`pill ${on ? 'green' : 'amber'}`}>{t(status)}</span>
                {action}
            </div>
        );
        const tabBtn = (gid, tid, label) => <button type="button" className="btn" onClick={() => onGo && onGo(gid, tid)}>{t(label)}</button>;
        return (
        <div className="card"><h3>{t('App Integration')}</h3><div className="card-sub">{t('Every connected app for this shop - connect, disconnect and settings live on each app\'s own tab')}</div>
            {card('WooCommerce', ig.woo ? `Connected store: ${ig.woo.site_url}` : 'Orders from your WooCommerce store arrive here automatically',
                !!ig.woo && ig.woo.status === 'active', ig.woo ? (ig.woo.status === 'active' ? 'Connected' : ig.woo.status) : 'Not connected',
                <Link className="btn" href="/storefront/connect">{t(ig.woo ? 'Manage / Disconnect' : 'Connect')}</Link>)}
            {card('Couriers (Pathao, Steadfast, Paperfly, Carrybee)', `${ig.couriers_active ?? 0} of ${ig.couriers_total ?? 0} courier connections are active`,
                (ig.couriers_active ?? 0) > 0, (ig.couriers_active ?? 0) > 0 ? 'Connected' : 'Not connected',
                tabBtn('api', 'courier', 'Manage'))}
            {card('Facebook Messenger', 'Customers who message your Page appear in your Inbox', !!ig.facebook,
                ig.facebook ? 'Connected' : 'Not connected', tabBtn('api', 'channels', ig.facebook ? 'Manage / Disconnect' : 'Connect'))}
            {card('WhatsApp', 'Customers who message your WhatsApp number appear in your Inbox', !!ig.whatsapp,
                ig.whatsapp ? 'Connected' : 'Not connected', tabBtn('api', 'channels', ig.whatsapp ? 'Manage / Disconnect' : 'Connect'))}
            {card('Instagram', 'Instagram messages in your Inbox', !!ig.instagram,
                ig.instagram ? 'Connected' : 'Not connected', tabBtn('api', 'channels', 'Manage'))}
            {card('SMS Provider', ig.sms_has_key ? `Your own SMS account (${ig.sms_mode === 'live' ? 'Live' : 'Demo'} mode)` : 'Connect your own SMS provider account for campaign and order SMS',
                !!ig.sms_has_key, ig.sms_has_key ? 'Connected' : 'Not connected', tabBtn('calls', 'templates', ig.sms_has_key ? 'Manage' : 'Connect'))}
            {card('Payment Gateway', 'Your bKash / Nagad / Rocket merchant numbers customers pay advances to', !!ig.gateway,
                ig.gateway ? 'Connected' : 'Not connected', tabBtn('api', 'gateway', ig.gateway ? 'Manage' : 'Connect'))}
            {card('External API', integration?.api_key ? `A key is active (sk_••••${integration.api_key.last4}) for outside apps and AI systems` : 'API key for your own website, plugin or AI system to send orders',
                !!integration?.api_key, integration?.api_key ? 'Key active' : 'No key',
                <Link className="btn" href="/storefront/connect">{t(integration?.api_key ? 'Manage / Revoke' : 'Create key')}</Link>)}
            <Field label="API endpoint" value={integration?.endpoint || ''} />
        </div>
        );
    }
    if (tab === 'website') {
        if (!hasShop) return <ShopScopeNotice />;
        // The WooCommerce row tells the CONNECTION's truth (Round 2
        // follow-up 23b): a connected store is Connected here even
        // when the shop holds no API key — the key below is a separate
        // thing, only for a website or plugin sending orders through
        // the API endpoint, and the Woo connection never uses it.
        const wooPill = woo ? ({
            active: [t('Connected'), 'green'],
            pending: [t('Connecting'), 'amber'],
            failed: [t('Connection failed'), 'red'],
            disabled: [t('Disconnected'), 'amber'],
            paused: [t('Paused - no points'), 'amber'],
        }[woo.status] || [woo.status, 'amber']) : null;
        return (<>
        <div className="card"><h3>{t('Website Integration')}</h3><div className="card-sub">{t('Orders will come in from your own website / WooCommerce')}</div>
            {woo ? (
                <>
                    <ConnRow name="WooCommerce" desc={`${t('Connected store')}: ${woo.site_url}${woo.last_event_at ? ` · ${t('Last order received')} ${woo.last_event_at}` : ''}`}
                        status={wooPill[0]} pillCls={wooPill[1]} />
                    <div className="sm" style={{ margin: '8px 0 14px' }}><Link href="/storefront/connect">{t('View the connection and its recent events')}</Link></div>
                </>
            ) : (
                <>
                    <ConnRow name="WooCommerce" desc={t('Not connected yet. Connect your WooCommerce store and its orders will arrive here automatically.')}
                        status={t('Not connected')} pillCls="amber" />
                    <div className="sm" style={{ margin: '8px 0 14px' }}><Link href="/storefront/connect">{t('Connect WooCommerce')}</Link></div>
                </>
            )}
            <Field label="Order endpoint" value={integration?.endpoint || ''} />
            <Field label="Platform" value="WooCommerce / WordPress" />
            <ConnRow name="Website API key" desc={integration?.api_key ? t('A key is active - your own website or plugin can send orders to the endpoint above with it') : t('No API key yet. A key is only needed if your own website or a plugin sends orders through the API endpoint above. Your WooCommerce connection does not use this key.')}
                status={integration?.api_key ? (integration.api_key.last_used_at ? t('In use') : t('Key active')) : t('No key')} pillCls={integration?.api_key ? 'green' : 'amber'} /></div>
        <PixelSettings pixel={pixel} />
        </>);
    }
    if (!hasShop) return <ShopScopeNotice />;
    return (
        <>
            <AutoApproveForm data={autoApprove} />
            <CourierSettings couriers={couriers} />
        </>
    );
}

function ChannelsForm({ channels }) {
    const c = channels || {};
    const form = useForm({
        app_id: c.app_id || '',
        app_secret: '',
        facebook_account_id: c.facebook?.account_id || '',
        facebook_page_name: c.facebook?.page_name || '',
        facebook_token: '',
        whatsapp_account_id: c.whatsapp?.account_id || '',
        whatsapp_waba_id: c.whatsapp?.waba_id || '',
        whatsapp_phone_number: c.whatsapp?.phone_number || '',
        whatsapp_token: '',
        instagram_account_id: c.instagram?.account_id || '',
        instagram_username: c.instagram?.username || '',
        instagram_token: '',
    });
    const [checks, setChecks] = useState({});
    const save = (e) => { e.preventDefault(); form.post('/settings/channels', { preserveScroll: true }); };
    const check = async (channel) => {
        setChecks((s) => ({ ...s, [channel]: t('Checking...') }));
        try {
            const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
            const res = await fetch('/settings/channels/check', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, Accept: 'application/json' }, body: JSON.stringify({ channel }) });
            const j = await res.json();
            setChecks((s) => ({ ...s, [channel]: j.detail || (j.ok ? 'Connected' : 'Failed') }));
        } catch { setChecks((s) => ({ ...s, [channel]: t('Check failed - try again') })); }
    };
    const savedNote = (set) => set ? t('Saved - leave blank to keep it') : t('Not saved yet');
    const block = (title, channelKey, cfg, children) => (
        <div className="card" style={{ marginBottom: 12 }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                <h3 style={{ margin: 0 }}>{t(title)}</h3>
                <span style={{ marginLeft: 'auto', display: 'flex', gap: 8, alignItems: 'center' }}>
                    {checks[channelKey] ? <span style={{ fontSize: 12.5 }}>{checks[channelKey]}</span> : null}
                    <button type="button" className="btn" onClick={() => check(channelKey)}>{t('Check connection')}</button>
                </span>
            </div>
            {children}
        </div>
    );

    return (
        <form onSubmit={save}>
            <div className="card" style={{ marginBottom: 12 }}>
                <h3>{t('Meta App')}</h3>
                <div className="card-sub">{t('Messages from Facebook, WhatsApp and Instagram arrive at this webhook address. Put the same address and verify token in the Meta app.')}</div>
                <div className="frow"><label className="fl">{t('Webhook URL')}</label><input className="inp" readOnly value={c.webhook_url || ''} onFocus={(e) => e.target.select()} /></div>
                <div className="frow"><label className="fl">{t('Verify Token')}</label><input className="inp" readOnly value={c.verify_token || ''} onFocus={(e) => e.target.select()} /></div>
                <div className="frow"><label className="fl">{t('App ID')}</label><input className="inp" value={form.data.app_id} onChange={(e) => form.setData('app_id', e.target.value)} /></div>
                <div className="frow"><label className="fl">{t('App Secret')}</label><input className="inp" type="password" autoComplete="new-password" value={form.data.app_secret} onChange={(e) => form.setData('app_secret', e.target.value)} placeholder={savedNote(c.app_secret_set)} /></div>
            </div>

            {block('Facebook Page (Messenger)', 'facebook', c.facebook, (
                <>
                    <div className="frow"><label className="fl">{t('Page ID')}</label><input className="inp" value={form.data.facebook_account_id} onChange={(e) => form.setData('facebook_account_id', e.target.value)} /></div>
                    <div className="frow"><label className="fl">{t('Page name')}</label><input className="inp" value={form.data.facebook_page_name} onChange={(e) => form.setData('facebook_page_name', e.target.value)} /></div>
                    <div className="frow"><label className="fl">{t('Page Access Token')}</label><input className="inp" type="password" autoComplete="new-password" value={form.data.facebook_token} onChange={(e) => form.setData('facebook_token', e.target.value)} placeholder={savedNote(c.facebook?.token_set)} /></div>
                </>
            ))}

            {block('WhatsApp', 'whatsapp', c.whatsapp, (
                <>
                    <div className="frow"><label className="fl">{t('Phone Number ID')}</label><input className="inp" value={form.data.whatsapp_account_id} onChange={(e) => form.setData('whatsapp_account_id', e.target.value)} /></div>
                    <div className="frow"><label className="fl">{t('WhatsApp Business Account ID')}</label><input className="inp" value={form.data.whatsapp_waba_id} onChange={(e) => form.setData('whatsapp_waba_id', e.target.value)} /></div>
                    <div className="frow"><label className="fl">{t('Phone number')}</label><input className="inp" value={form.data.whatsapp_phone_number} onChange={(e) => form.setData('whatsapp_phone_number', e.target.value)} /></div>
                    <div className="frow"><label className="fl">{t('Permanent Access Token')}</label><input className="inp" type="password" autoComplete="new-password" value={form.data.whatsapp_token} onChange={(e) => form.setData('whatsapp_token', e.target.value)} placeholder={savedNote(c.whatsapp?.token_set)} /></div>
                </>
            ))}

            {block('Instagram', 'instagram', c.instagram, (
                <>
                    <div className="frow"><label className="fl">{t('Instagram User ID')}</label><input className="inp" value={form.data.instagram_account_id} onChange={(e) => form.setData('instagram_account_id', e.target.value)} /></div>
                    <div className="frow"><label className="fl">{t('Username')}</label><input className="inp" value={form.data.instagram_username} onChange={(e) => form.setData('instagram_username', e.target.value)} /></div>
                    <div className="frow"><label className="fl">{t('Access Token')}</label><input className="inp" type="password" autoComplete="new-password" value={form.data.instagram_token} onChange={(e) => form.setData('instagram_token', e.target.value)} placeholder={savedNote(c.instagram?.token_set)} /></div>
                </>
            ))}

            <div className="flex mt16"><span className="spacer" /><button className="btn pri" disabled={form.processing}>{t('Save Changes')}</button></div>
        </form>
    );
}

function SellerChannelCard({ channel, title, intro, conn, fields, readOnly }) {
    const form = useForm({
        channel,
        external_id: conn?.external_id || '',
        parent_external_id: conn?.parent_external_id || '',
        phone_number: conn?.phone_number || '',
        token: '',
    });
    const [checkMsg, setCheckMsg] = useState('');
    const save = (e) => { e.preventDefault(); form.post('/settings/my-channels', { preserveScroll: true }); };
    const check = async () => {
        setCheckMsg(t('Checking...'));
        try {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
            const res = await fetch('/settings/my-channels/check', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, Accept: 'application/json' }, body: JSON.stringify({ channel }) });
            const j = await res.json();
            setCheckMsg(j.detail || (j.ok ? t('Connected') : t('Not connected')));
        } catch { setCheckMsg(t('Check failed - try again')); }
    };
    const disconnect = async () => { if (await confirmDialog(t('Disconnect this channel?'))) router.post('/settings/my-channels/disconnect', { channel }, { preserveScroll: true }); };
    const broken = conn?.status === 'error';

    if (readOnly) {
        return (
            <div className="card" style={{ marginBottom: 12 }}>
                <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                    <h3 style={{ margin: 0 }}>{t(title)}</h3>
                    <span style={{ marginLeft: 'auto' }}>{conn ? (broken ? <span className="pill red">{t('Not working')}</span> : <span className="pill green">{t('Connected')}</span>) : <span className="pill amber">{t('Not connected')}</span>}</span>
                </div>
                {conn ? (<>
                    <Field label={fields[0].label} value={conn.external_id} />
                    {conn.display_name ? <Field label="Name" value={conn.display_name} /> : null}
                    <div className="sm mut">{conn.token_set ? t('Token saved') : t('Not saved yet')}{conn.last_checked_at ? ` · ${t('Last checked')} ${conn.last_checked_at}` : ''}</div>
                </>) : <div className="card-sub">{t(intro)}</div>}
            </div>
        );
    }

    return (
        <form onSubmit={save}>
            <div className="card" style={{ marginBottom: 12 }}>
                <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                    <h3 style={{ margin: 0 }}>{t(title)}</h3>
                    <span style={{ marginLeft: 'auto', display: 'flex', gap: 8, alignItems: 'center' }}>
                        {checkMsg ? <span style={{ fontSize: 12.5 }}>{checkMsg}</span> : null}
                        {conn ? <button type="button" className="btn" onClick={check}>{t('Check connection')}</button> : null}
                    </span>
                </div>
                <div className="card-sub">{t(intro)}</div>
                {conn && (broken
                    ? <div className="sm" style={{ color: 'var(--bad)', marginBottom: 8 }}>{t('Not working')}{conn.last_error ? ` - ${t('Meta said:')} ${conn.last_error}` : ''}</div>
                    : <div className="sm mut" style={{ marginBottom: 8 }}><span className="pill green">{t('Connected')}</span> {conn.display_name || conn.external_id}{conn.phone_number ? ` · ${conn.phone_number}` : ''}{conn.last_checked_at ? ` · ${t('Last checked')} ${conn.last_checked_at}` : ''}</div>)}
                {fields.map((f) => (
                    <div className="frow" key={f.key}><label className="fl">{t(f.label)}</label><input className="inp" type={f.password ? 'password' : 'text'} autoComplete={f.password ? 'new-password' : undefined} value={form.data[f.key]} onChange={(e) => form.setData(f.key, e.target.value)} placeholder={f.password ? (conn?.token_set ? t('Saved - leave blank to keep it') : '') : undefined} />
                        {form.errors[f.key] && <div className="sm" style={{ color: 'var(--bad)', marginTop: 6 }}>{form.errors[f.key]}</div>}</div>
                ))}
                {conn?.token_set ? <div className="sm mut">{t('Token saved')}{conn.token_last4 ? ` (••••${conn.token_last4})` : ''}</div> : null}
                <div className="flex mt16">
                    {conn ? <button type="button" className="btn" onClick={disconnect}>{t('Disconnect')}</button> : null}
                    <span className="spacer" />
                    <button className="btn pri" disabled={form.processing}>{conn ? (broken ? t('Reconnect') : t('Save Changes')) : t('Connect')}</button>
                </div>
            </div>
        </form>
    );
}

function SellerChannelsForm({ data, readOnly = false }) {
    return (
        <>
            <SellerChannelCard channel="facebook" title="Connect with Page token"
                intro="Paste your Facebook Page ID and Page token. Messages and comments will come to your Inbox, and AI replies will go out from here."
                conn={data?.facebook} readOnly={readOnly}
                fields={[
                    { key: 'external_id', label: 'Page ID' },
                    { key: 'token', label: 'Page Access Token', password: true },
                ]} />
            <SellerChannelCard channel="whatsapp" title="WhatsApp - your shop"
                intro="Customers who message your WhatsApp number appear in your Inbox, and replies go out from here."
                conn={data?.whatsapp} readOnly={readOnly}
                fields={[
                    { key: 'external_id', label: 'Phone Number ID' },
                    { key: 'parent_external_id', label: 'WhatsApp Business Account ID' },
                    { key: 'phone_number', label: 'Phone number' },
                    { key: 'token', label: 'Permanent Access Token', password: true },
                ]} />
            <div className="card">
                <h3>{t('Instagram')}</h3>
                <div className="card-sub">{t('Instagram connection is not available yet.')}</div>
            </div>
        </>
    );
}

function Calls({ tab, m2 }) {
    if (tab === 'templates') return (<><TemplatesForm m2={m2} /><MarketingSmsForm ms={m2.marketing_sms} /></>);
    if (tab === 'pbx') return (
        <div className="card setx-card"><h3>{t('PBX & Auto Call')}</h3><div className="card-sub">{t('Call setup, agents, minutes and auto-call live in the Call Center module')}</div>
            <div className="conn-row"><div style={{ flex: 1 }}><div className="b">{t('Call Center')}</div><div className="sm mut">{t('Dashboard, dial pad, minutes remaining and talked time')}</div></div><Link className="btn" href="/call-center/dashboard">{t('Open')}</Link></div>
            <div className="conn-row"><div style={{ flex: 1 }}><div className="b">{t('Call Setup & Minutes')}</div><div className="sm mut">{t('Request call minutes from the admin and see your balance')}</div></div><Link className="btn" href="/call-center/setup">{t('Open')}</Link></div>
            <div className="conn-row"><div style={{ flex: 1 }}><div className="b">{t('Calling Team')}</div><div className="sm mut">{t('The one calling staff seat for your shop')}</div></div><Link className="btn" href="/call-center/team">{t('Open')}</Link></div>
        </div>
    );
    return <SourcesForm m2={m2} />;
}

function SourcesForm({ m2 }) {
    const [rows, setRows] = useState(m2.sources);
    useEffect(() => { setRows(m2.sources); }, [m2.sources]);
    const [newLabel, setNewLabel] = useState('');
    const save = () => router.post('/settings/sources', { sources: rows.map((r) => ({ id: r.id, label: r.label, is_visible: !!r.is_visible })) }, { preserveScroll: true });
    const add = () => { if (newLabel.trim()) router.post('/settings/sources/add', { label: newLabel.trim() }, { preserveScroll: true, onSuccess: () => setNewLabel('') }); };
    const remove = async (r) => { if (await confirmDialog(`${t('Delete source')} ${r.label}?`)) router.delete(`/settings/sources/${r.id}`, { preserveScroll: true }); };
    return (
        <div className="card"><h3>{t('Order Sources')}</h3><div className="card-sub">{t('Which places orders may enter from - hidden sources do not appear on the New Order form')}</div>
            {rows.map((r, i) => (
                <div className="conn-row" key={r.id}>
                    <div style={{ flex: 1 }}><input className="inp" style={{ maxWidth: 260 }} value={r.label}
                        onChange={(e) => setRows(rows.map((x, j) => j === i ? { ...x, label: e.target.value } : x))} />
                        <div className="sm mut">{r.code} · {r.order_count ?? 0} {t('orders')}{r.is_system && <span className="chip chip-grey" style={{ marginLeft: 6 }}>{t('System type')}</span>}</div></div>
                    {!r.is_system && <button type="button" className="btn" onClick={() => remove(r)}>{t('Delete')}</button>}
                    <button className={`switch ${r.is_visible ? 'on' : ''}`} aria-label="toggle source"
                        onClick={() => setRows(rows.map((x, j) => j === i ? { ...x, is_visible: !x.is_visible } : x))} />
                </div>
            ))}
            <div className="conn-row">
                <input className="inp" style={{ maxWidth: 260 }} value={newLabel} placeholder={t('New source name, e.g. Daraz')}
                    onChange={(e) => setNewLabel(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter') add(); }} />
                <button type="button" className="btn pri" onClick={add}>{t('Add Source')}</button>
            </div>
            <div className="sm mut">{t('A source that already has orders cannot be deleted - hide it with the switch instead.')}</div>
            <div className="flex mt16">
                <button className="btn" onClick={() => router.post('/settings/sources/reset', {}, { preserveScroll: true })}>{t('Reset to Default')}</button>
                <span className="spacer" /><button className="btn pri" onClick={save}>{t('Save Changes')}</button>
            </div>
        </div>
    );
}

function MarketingSmsForm({ ms }) {
    const blank = { rate: ms?.rate ?? 1.5, cap_day: ms?.cap_day ?? 1, cap_week: ms?.cap_week ?? 3, add_balance: '', provider: ms?.provider ?? 'nishchit', mode: ms?.mode ?? 'demo', sender_id: ms?.sender_id ?? '', api_key: '', webhook_secret: '' };
    const form = useForm(blank);
    useEffect(() => { form.setData(blank); }, [ms]);
    const [check, setCheck] = useState(null);
    const runCheck = async () => {
        setCheck({ busy: true });
        const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
        try {
            const res = await fetch('/settings/sms-check', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' }, body: JSON.stringify({ key: form.data.api_key || '' }) });
            setCheck(await res.json());
        } catch {
            setCheck({ ok: false, error: t('Check failed - try again') });
        }
    };
    const test = useForm({ phone: '', message: 'Scalenow Bd test SMS' });
    return (
        <>
            <form className="card" style={{ marginTop: 16 }} onSubmit={(e) => { e.preventDefault(); form.post('/settings/marketing-sms', { preserveScroll: true, onSuccess: () => form.reset('api_key', 'webhook_secret') }); }}>
                <h3>{t('Marketing SMS')}</h3><div className="card-sub">{t('How campaign and automation SMS are priced and sent - the balance is prepaid and every SMS is charged from it')}</div>
                <div className="frow"><label className="fl">{t('SMS Balance')}</label><div className="b">৳{Number(ms?.balance ?? 0).toLocaleString('en-IN')}</div></div>
                <div className="frow"><label className="fl">{t('Add Balance (৳)')}</label><input className="inp" type="number" min="0" step="any" style={{ maxWidth: 200 }} value={form.data.add_balance} onChange={(e) => form.setData('add_balance', e.target.value)} placeholder="0" /></div>
                <div className="frow"><label className="fl">{t('Rate per SMS part (৳)')}</label><input className="inp" type="number" min="0" step="any" style={{ maxWidth: 200 }} value={form.data.rate} onChange={(e) => form.setData('rate', e.target.value)} /></div>
                <div className="frow"><label className="fl">{t('Frequency cap per customer')}</label>
                    <span style={{ display: 'inline-flex', gap: 8, alignItems: 'center' }}>
                        <input className="inp" type="number" min="0" style={{ maxWidth: 90 }} value={form.data.cap_day} onChange={(e) => form.setData('cap_day', e.target.value)} /> {t('per day')} ·
                        <input className="inp" type="number" min="0" style={{ maxWidth: 90 }} value={form.data.cap_week} onChange={(e) => form.setData('cap_week', e.target.value)} /> {t('per week')}
                    </span>
                    <div className="sm mut mt8">{t('Marketing SMS only - order news (thank-you, courier, delivered) is never capped')}</div></div>

                <div className="b" style={{ marginTop: 16 }}>{t('SMS Provider')}</div>
                <div className="sm mut">{t('Connect your own SMS provider account - in Live mode, SMS go out through your account')}</div>
                <div className="frow"><label className="fl">{t('Status')}</label>
                    {check && !check.busy
                        ? (check.ok ? <span className="pill green">{t('Connected')}</span> : <span className="pill red">{t('Not connected')}</span>)
                        : (ms?.has_key ? <span className="pill green">{t('Connected')}</span> : <span className="pill amber">{t('Not connected')}</span>)}
                    <button type="button" className="btn" style={{ marginLeft: 10 }} disabled={check?.busy} onClick={runCheck}>{t('Check connection')}</button></div>
                {check && !check.busy && (check.ok
                    ? <div className="sm" style={{ color: '#16A34A' }}>{t('Provider balance')}: ৳{Number(check.balance ?? 0).toLocaleString('en-IN')}</div>
                    : <div className="sm" style={{ color: '#DC2626' }}>{check.error}</div>)}
                <div className="frow"><label className="fl">{t('SMS provider')}</label>
                    <select className="inp" style={{ maxWidth: 300 }} value={form.data.provider} onChange={(e) => form.setData('provider', e.target.value)}>
                        <option value="nishchit">Nishchit</option>
                        <option value="amarsms">Amar SMS</option>
                    </select></div>
                <div className="frow"><label className="fl">{t('Mode')}</label>
                    <select className="inp" style={{ maxWidth: 300 }} value={form.data.mode} onChange={(e) => form.setData('mode', e.target.value)}>
                        <option value="demo">{t('Demo - logged only, no real SMS sent')}</option>
                        <option value="live">{t('Live - real SMS via your provider')}</option>
                    </select></div>
                <div className="frow"><label className="fl">{t('Sender ID (masking name)')}</label><input className="inp" style={{ maxWidth: 300 }} value={form.data.sender_id} onChange={(e) => form.setData('sender_id', e.target.value)} /></div>
                <div className="frow"><label className="fl">{t('API key')}</label><input className="inp" type="password" autoComplete="new-password" style={{ maxWidth: 300 }} value={form.data.api_key} onChange={(e) => form.setData('api_key', e.target.value)} placeholder={ms?.has_key ? t('Saved - leave blank to keep it') : ''} /></div>
                <div className="frow"><label className="fl">{t('Webhook secret')}</label><input className="inp" type="password" autoComplete="new-password" style={{ maxWidth: 300 }} value={form.data.webhook_secret} onChange={(e) => form.setData('webhook_secret', e.target.value)} placeholder={ms?.has_webhook_secret ? t('Saved - leave blank to keep it') : ''} /></div>
                <div className="flex mt16"><span className="spacer" /><button className="btn pri" disabled={form.processing}>{t('Save Changes')}</button></div>
            </form>

            <form className="card" style={{ marginTop: 16 }} onSubmit={(e) => { e.preventDefault(); test.post('/settings/sms-test', { preserveScroll: true }); }}>
                <h3>{t('Send test SMS')}</h3>
                <div className="card-sub">{t('Sends one SMS right now in the current mode - in Demo mode it is only logged, in Live mode your provider sends it for real')}</div>
                <div className="frow"><label className="fl">{t('Phone number')}</label><input className="inp" style={{ maxWidth: 300 }} value={test.data.phone} onChange={(e) => test.setData('phone', e.target.value)} placeholder="01XXXXXXXXX" />
                    {test.errors.phone && <div className="sm" style={{ color: 'var(--bad)', marginTop: 6 }}>{test.errors.phone}</div>}</div>
                <div className="frow"><label className="fl">{t('Message')}</label><input className="inp" style={{ maxWidth: 420 }} value={test.data.message} onChange={(e) => test.setData('message', e.target.value)} /></div>
                <div className="flex mt16"><span className="spacer" /><button className="btn pri" disabled={test.processing}>{t('Send test SMS')}</button></div>
            </form>
        </>
    );
}

function TemplatesForm({ m2 }) {
    const initial = {
        reminder: m2.templates.reminder, advance: m2.templates.advance,
        invoice_template: m2.templates.invoice_template, slip_template: m2.templates.slip_template || 'a4',
        shipping_label_template: m2.templates.shipping_label_template || 'label',
        purchase_voucher_template: m2.templates.purchase_voucher_template || 'a4',
    };
    const form = useForm(initial);
    useEffect(() => { form.setData(initial); }, [m2.templates]);
    const [tab, setTab] = useState('invoice');
    const tabs = [['invoice', 'Invoice'], ['sticker', 'Sticker'], ['voucher', 'Purchase Voucher'], ['label', 'Shipping Label'], ['message', 'Message']];
    const sizeField = (label, field, options, note) => (
        <div className="frow"><label className="fl">{t(label)}</label>
            <select className="inp" style={{ maxWidth: 300 }} value={form.data[field]} onChange={(e) => form.setData(field, e.target.value)}>
                {options.map(([v, l]) => <option key={v} value={v}>{t(l)}</option>)}
            </select>
            {note && <div className="sm mut mt8">{t(note)}</div>}</div>
    );
    return (
        <form className="card" onSubmit={(e) => { e.preventDefault(); form.post('/settings/templates', { preserveScroll: true }); }}>
            <h3>{t('Templates')}</h3><div className="card-sub">{t('Print sizes and message texts - each one is used by its print page or order action')}</div>
            <div className="setx-tabs" style={{ marginBottom: 14 }}>
                {tabs.map(([id, label]) => <button type="button" key={id} className={`setx-tab ${tab === id ? 'act' : ''}`} onClick={() => setTab(id)}>{t(label)}</button>)}
            </div>
            {tab === 'invoice' && sizeField('Invoice Template', 'invoice_template',
                [['a4', 'A4 Full Page'], ['a5', 'A5 Half Page'], ['thermal', 'Thermal Label 4.5 × 3.5 inch'], ['t80', 'Thermal Roll 80mm'], ['t58', 'Thermal Roll 58mm']],
                'Used when you print an order invoice. You can also change it on the print page itself.')}
            {tab === 'sticker' && sizeField('Sticker / Packing Slip Size', 'slip_template',
                [['a4', 'A4 Full Page'], ['a5', 'A5 Half Page'], ['label', 'Courier Label 100 × 150mm'], ['t80', 'Thermal Roll 80mm']],
                'Used when you print the packing slip sticker for a parcel.')}
            {tab === 'voucher' && sizeField('Purchase Voucher Size', 'purchase_voucher_template',
                [['a4', 'A4 Full Page'], ['a5', 'A5 Half Page'], ['t80', 'Thermal Roll 80mm']],
                'Used when you print a purchase voucher from a purchase page.')}
            {tab === 'label' && sizeField('Shipping Label Size', 'shipping_label_template',
                [['label', 'Courier Label 100 × 150mm'], ['a4', 'A4 Full Page'], ['a5', 'A5 Half Page'], ['t80', 'Thermal Roll 80mm']],
                'Used for the shipping label print of a parcel (packing slip page, shipping-label view).')}
            {tab === 'message' && (<>
                <div className="frow"><label className="fl">{t('Order Reminder SMS')}</label>
                    <textarea className="inp" rows="3" value={form.data.reminder} onChange={(e) => form.setData('reminder', e.target.value)} />
                    <div className="sm mut mt8">{'{name}'} · {'{invoice}'} · {'{amount}'} · {'{shop}'} {t('are filled in from the order')}</div></div>
                <div className="frow"><label className="fl">{t('Advance Payment SMS')}</label>
                    <textarea className="inp" rows="3" value={form.data.advance} onChange={(e) => form.setData('advance', e.target.value)} />
                    <div className="sm mut mt8">{'{name}'} · {'{invoice}'} · {'{advance}'} · {'{shop}'} {t('are filled in from the order')}</div></div>
            </>)}
            <div className="flex mt16"><span className="spacer" /><button type="submit" className="btn pri" disabled={form.processing}>{t('Save Changes')}</button></div>
        </form>
    );
}

function Ai({ tab, ai, hasShop = true }) {
    const rules = ai?.rules || [];
    const proposals = (ai?.proposals || []).filter((p) => p.status === 'pending');
    const [testText, setTestText] = useState('');
    const [testResult, setTestResult] = useState(null);
    const runTest = async () => {
        const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const res = await fetch('/settings/ai-rules/test', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' }, body: JSON.stringify({ text: testText }) });
        setTestResult(await res.json());
    };
    if (tab === 'training') {
        if (!hasShop) return <ShopScopeNotice />;
        return <AiTraining ai={ai} />;
    }
    if (tab === 'ailvl') {
        return <><AiReplyForm ai={ai} /><TalkerForm ai={ai} /><BehaviorForm ai={ai} /></>;
    }
    if (tab === 'negotiation') {
        return <NegotiationForm ai={ai} />;
    }
    if (tab === 'knowledge') {
        if (!hasShop) return <ShopScopeNotice />;
        return <KnowledgeForm ai={ai} />;
    }
    if (!hasShop) return <ShopScopeNotice />;
    return (
        <div className="card"><h3>{t('Rule Brain')}</h3><div className="card-sub">{t('When a rule matches, the AI gives that answer - every number comes from live data')}</div>
            {rules.map((r) => <RuleRow key={r.id} rule={r} />)}
            {rules.length === 0 && <div className="sm mut">{t('No rules yet - add the first one below')}</div>}
            <RuleAddForm />
            <div className="rule-card note-box">
                <div className="b">{t('Learning from your edits')}</div>
                <div className="sm mut mt8">{t('The AI reads staff edits and conversations and proposes new rules here')} - <b>{t('no rule ever turns on unless a human approves it.')}</b> {proposals.length > 0 ? `${proposals.length} ${t('proposals are waiting now.')}` : t('No proposals are waiting.')}</div>
                {proposals.map((p) => (
                    <div key={p.id} className="rule-card" style={{ background: '#fff' }}>
                        <div className="b">{p.title}</div>
                        <div className="sm mut mt8">{p.detail}</div>
                        {p.actionable === false && <div className="sm mut mt8">{t('This proposal only records a staff edit - no rule will change.')}</div>}
                        <div className="flex mt8" style={{ gap: 8 }}>
                            <button type="button" className="btn pri" onClick={() => router.post(`/settings/ai-proposals/${p.id}/approve`, {}, { preserveScroll: true })}>{p.actionable === false ? t('Mark as noted') : t('Approve')}</button>
                            <button type="button" className="btn" onClick={() => router.post(`/settings/ai-proposals/${p.id}/reject`, {}, { preserveScroll: true })}>{t('Reject')}</button>
                        </div>
                    </div>
                ))}
            </div>
            <div className="frow"><label className="fl">{t('Try a message')}</label>
                <div className="flex" style={{ gap: 8, flex: 1 }}>
                    <input className="inp" style={{ flex: 1 }} placeholder={t('e.g. How much is this?')} value={testText} onChange={(e) => setTestText(e.target.value)} />
                    <button type="button" className="btn pri" onClick={runTest}>{t('Test')}</button>
                </div>
            </div>
            {testResult && (
                <div className="rule-card">
                    {testResult.matched
                        ? <><div className="b">{t('Rule')}: {testResult.rule} ({testResult.action})</div><div className="sm mt8">{testResult.reply}</div><div className="sm mut mt8">{testResult.verified ? t('Money figures verified against live data') : t('Money figures did NOT match - this would be held as a flagged draft')}</div></>
                        : <div className="sm">{testResult.note}</div>}
                </div>
            )}
        </div>
    );
}

/* AI Training: one simple screen, 4 boxes. It only feeds facts to the
   Rule Brain underneath - the brain still decides every reply. */
function AiTraining({ ai }) {
    const tr = ai?.training || {};
    const rules = tr.shop_rules || [];
    const qa = (ai?.knowledge || []).filter((e) => e.title !== 'Delivery & COD');
    const ruleForm = useForm({ rule: '' });
    const qaForm = useForm({ title: '', body: '' });
    const delivery = useForm({ delivery_inside: tr.delivery_inside ?? 60, delivery_outside: tr.delivery_outside ?? 120 });
    const [question, setQuestion] = useState('');
    const [answer, setAnswer] = useState(null);
    const [teach, setTeach] = useState('');
    const [busy, setBusy] = useState(false);
    const runTest = async () => {
        if (!question.trim()) return;
        setBusy(true); setAnswer(null);
        const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
        try {
            const res = await fetch('/settings/ai-training/test', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' }, body: JSON.stringify({ text: question }) });
            setAnswer(await res.json());
        } catch { setAnswer({ matched: false, note: t('Check failed - try again') }); }
        setBusy(false);
    };
    return (<>
        <div className="card"><h3>{t('Shop Rules')}</h3>
            <div className="card-sub">{t('Write your shop rules in plain words - the AI follows them when it replies')}</div>
            {rules.map((r, i) => (
                <div key={i} className="conn-row"><div style={{ flex: 1 }}>{r}</div>
                    <button type="button" className="btn" onClick={async () => { if (await confirmDialog(t('Delete this rule?'))) router.delete(`/settings/ai-training/rules/${i}`, { preserveScroll: true }); }}>{t('Delete')}</button>
                </div>
            ))}
            {rules.length === 0 && <div className="sm mut">{t('No shop rules yet - add the first one below, e.g. Free delivery on 2+ items')}</div>}
            <form onSubmit={(e) => { e.preventDefault(); ruleForm.post('/settings/ai-training/rules', { preserveScroll: true, onSuccess: () => ruleForm.reset() }); }} className="flex mt8" style={{ gap: 8 }}>
                <input className="inp" style={{ flex: 1 }} placeholder={t('e.g. Free delivery on 2+ items')} value={ruleForm.data.rule} onChange={(e) => ruleForm.setData('rule', e.target.value)} required />
                <button type="submit" className="btn pri">{t('Add')}</button>
            </form>
            <div className="flex mt8" style={{ gap: 8, alignItems: 'center' }}>
                <button type="button" className="btn" onClick={() => router.post('/settings/ai-training/learn', {}, { preserveScroll: true })}>{t('Learn from past chats')}</button>
                <span className="sm mut">{t('The AI reads past customer chats and staff replies, then suggests rules - nothing is added unless you approve it')}</span>
            </div>
            {(tr.suggestions || []).map((s, i) => (
                <div key={i} className="rule-card">
                    <div className="sm mut">{s.type === 'rule' ? t('Suggested shop rule') : t('Suggested saved answer')}</div>
                    {s.type === 'rule'
                        ? <div className="b mt8">{s.rule}</div>
                        : <><div className="b mt8">{s.question}</div><div className="sm mt8">{s.answer}</div></>}
                    <div className="flex mt8" style={{ gap: 8 }}>
                        <button type="button" className="btn pri" onClick={() => router.post(`/settings/ai-training/suggestions/${i}/approve`, {}, { preserveScroll: true })}>{t('Approve')}</button>
                        <button type="button" className="btn" onClick={() => router.post(`/settings/ai-training/suggestions/${i}/reject`, {}, { preserveScroll: true })}>{t('Reject')}</button>
                    </div>
                </div>
            ))}
        </div>

        <div className="card" style={{ marginTop: 16 }}><h3>{t('Saved Q&A')}</h3>
            <div className="card-sub">{t('Teach question and answer once - the AI reuses it for every customer')}</div>
            {qa.map((e) => (
                <div key={e.id} className="rule-card">
                    <div className="b">{e.title}</div>
                    <div className="sm mt8">{e.body}</div>
                    <div className="flex mt8"><span className="spacer" />
                        <button type="button" className="btn" onClick={async () => { if (await confirmDialog(t('Delete this answer?'))) router.delete(`/settings/ai-knowledge/${e.id}`, { preserveScroll: true }); }}>{t('Delete')}</button>
                    </div>
                </div>
            ))}
            {qa.length === 0 && <div className="sm mut">{t('No saved answers yet')}</div>}
            <form onSubmit={(e) => { e.preventDefault(); qaForm.post('/settings/ai-knowledge', { preserveScroll: true, onSuccess: () => qaForm.reset() }); }} className="rule-card">
                <div className="frow"><label className="fl">{t('Customer asks')}</label><input className="inp" value={qaForm.data.title} onChange={(e) => qaForm.setData('title', e.target.value)} required /></div>
                <div className="frow"><label className="fl">{t('AI replies')}</label><textarea className="inp" rows="2" value={qaForm.data.body} onChange={(e) => qaForm.setData('body', e.target.value)} required /></div>
                <SaveBar />
            </form>
        </div>

        <form onSubmit={(e) => { e.preventDefault(); delivery.post('/settings/ai-training/profile', { preserveScroll: true }); }}>
            <div className="card" style={{ marginTop: 16 }}><h3>{t('Delivery Charges')}</h3>
                <div className="card-sub">{t('The AI quotes exactly these charges - same charges your orders use')}</div>
                <div className="frow"><label className="fl">{t('Inside Dhaka (৳)')}</label><input className="inp" type="number" min="0" value={delivery.data.delivery_inside} onChange={(e) => delivery.setData('delivery_inside', e.target.value)} required /></div>
                <div className="frow"><label className="fl">{t('Outside Dhaka (৳)')}</label><input className="inp" type="number" min="0" value={delivery.data.delivery_outside} onChange={(e) => delivery.setData('delivery_outside', e.target.value)} required /></div>
                <SaveBar />
            </div>
        </form>

        <div className="card" style={{ marginTop: 16 }}><h3>{t('Test')}</h3>
            <div className="card-sub">{t('Ask like a customer and see what the AI would reply')}</div>
            <div className="flex" style={{ gap: 8 }}>
                <input className="inp" style={{ flex: 1 }} placeholder={t('e.g. Delivery charge koto?')} value={question} onChange={(e) => setQuestion(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter') runTest(); }} />
                <button type="button" className="btn pri" disabled={busy} onClick={runTest}>{t('Ask')}</button>
            </div>
            {answer && (
                <div className="rule-card mt8">
                    {answer.matched
                        ? <><div className="sm">{answer.reply}</div>
                            <div className="sm mut mt8">{answer.verified ? t('Money figures verified against live data') : t('Money figures did NOT match - this would be held as a flagged draft')}</div></>
                        : <div className="sm">{answer.note}</div>}
                    <div className="b" style={{ marginTop: 14 }}>{t('Wrong answer? Teach the right one')}</div>
                    <textarea className="inp mt8" rows="2" placeholder={t('Write the correct answer')} value={teach} onChange={(e) => setTeach(e.target.value)} />
                    <div className="flex mt8"><span className="spacer" />
                        <button type="button" className="btn pri" disabled={!teach.trim()} onClick={() => router.post('/settings/ai-training/teach', { question, answer: teach }, { preserveScroll: true, onSuccess: () => { setTeach(''); runTest(); } })}>{t('Save & teach')}</button>
                    </div>
                </div>
            )}
        </div>
    </>);
}

function RuleRow({ rule }) {
    const form = useForm({ name: rule.name, trigger_type: rule.trigger_type, match_text: rule.match_text || '', action: rule.action, reply_template: rule.reply_template || '', active: rule.active });
    const [open, setOpen] = useState(false);
    const submit = (e) => { e.preventDefault(); form.patch(`/settings/ai-rules/${rule.id}`, { preserveScroll: true }); };
    return (
        <div className="rule-card">
            <div className="flex"><div style={{ flex: 1 }}><div className="b">{rule.name}</div>
                <div className="sm mut">{rule.trigger_type === 'intent' ? `${t('Intent')}: ${rule.match_text}` : `${t('Keywords')}: ${rule.match_text}`} · {rule.action}{rule.reply_template ? ` - ${rule.reply_template}` : ''}</div></div>
                <button type="button" className={`switch ${form.data.active ? 'on' : ''}`} aria-label="toggle" onClick={() => { const next = !form.data.active; form.setData('active', next); router.patch(`/settings/ai-rules/${rule.id}`, { ...form.data, active: next }, { preserveScroll: true }); }} />
            </div>
            <div className="flex mt8" style={{ gap: 8 }}>
                <button type="button" className="btn" onClick={() => setOpen(!open)}>{t('Edit')}</button>
                <button type="button" className="btn" onClick={async () => { if (await confirmDialog(t('Delete this rule?'))) router.delete(`/settings/ai-rules/${rule.id}`, { preserveScroll: true }); }}>{t('Delete')}</button>
            </div>
            {open && (
                <form onSubmit={submit} className="mt8">
                    <div className="frow"><label className="fl">{t('Rule name')}</label><input className="inp" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} /></div>
                    <div className="frow"><label className="fl">{t('Trigger')}</label>
                        <select className="inp" value={form.data.trigger_type} onChange={(e) => form.setData('trigger_type', e.target.value)}>
                            <option value="intent">{t('Intent')}</option><option value="keyword">{t('Keywords')}</option>
                        </select></div>
                    <div className="frow"><label className="fl">{t('Intent / Keywords')}</label><input className="inp" value={form.data.match_text} onChange={(e) => form.setData('match_text', e.target.value)} /></div>
                    <div className="frow"><label className="fl">{t('Action')}</label>
                        <select className="inp" value={form.data.action} onChange={(e) => form.setData('action', e.target.value)}>
                            <option value="answer">{t('Answer')}</option><option value="draft">{t('Draft')}</option><option value="hide">{t('Hide (comments)')}</option><option value="handover">{t('Hand to human')}</option>
                        </select></div>
                    <div className="frow"><label className="fl">{t('Reply template')}</label><textarea className="inp" rows="3" value={form.data.reply_template} onChange={(e) => form.setData('reply_template', e.target.value)} /></div>
                    <div className="sm mut">{'{product} · {price} · {stock} · {delivery_inside} · {delivery_outside} '}{t('are filled in from live data')}</div>
                    <SaveBar />
                </form>
            )}
        </div>
    );
}

function RuleAddForm() {
    const form = useForm({ name: '', trigger_type: 'keyword', match_text: '', action: 'answer', reply_template: '' });
    const [open, setOpen] = useState(false);
    if (!open) return <div className="mt8"><button type="button" className="btn pri" onClick={() => setOpen(true)}>{t('Add Rule')}</button></div>;
    return (
        <form onSubmit={(e) => { e.preventDefault(); form.post('/settings/ai-rules', { preserveScroll: true, onSuccess: () => { form.reset(); setOpen(false); } }); }} className="rule-card">
            <div className="frow"><label className="fl">{t('Rule name')}</label><input className="inp" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} required /></div>
            <div className="frow"><label className="fl">{t('Trigger')}</label>
                <select className="inp" value={form.data.trigger_type} onChange={(e) => form.setData('trigger_type', e.target.value)}>
                    <option value="intent">{t('Intent')}</option><option value="keyword">{t('Keywords')}</option>
                </select></div>
            <div className="frow"><label className="fl">{t('Intent / Keywords')}</label><input className="inp" value={form.data.match_text} onChange={(e) => form.setData('match_text', e.target.value)} placeholder={t('price, delivery, stock - or keywords separated by commas')} /></div>
            <div className="frow"><label className="fl">{t('Action')}</label>
                <select className="inp" value={form.data.action} onChange={(e) => form.setData('action', e.target.value)}>
                    <option value="answer">{t('Answer')}</option><option value="draft">{t('Draft')}</option><option value="hide">{t('Hide (comments)')}</option><option value="handover">{t('Hand to human')}</option>
                </select></div>
            <div className="frow"><label className="fl">{t('Reply template')}</label><textarea className="inp" rows="3" value={form.data.reply_template} onChange={(e) => form.setData('reply_template', e.target.value)} /></div>
            <SaveBar />
        </form>
    );
}

function AiReplyForm({ ai }) {
    const a = ai?.autonomy || {};
    const form = useForm({ facebook: a.facebook || 'draft', whatsapp: a.whatsapp || 'draft', instagram: a.instagram || 'draft', comment: a.comment || 'draft', working_hours: ai?.working_hours || '' });
    const MODES = [['off', 'Off'], ['draft', 'Draft only - AI writes, a human sends'], ['auto', 'Auto - simple answers sent by itself'], ['full_auto', 'Full auto - everything including bargaining']];
    const rows = [['facebook', 'Messenger'], ['whatsapp', 'WhatsApp'], ['instagram', 'Instagram'], ['comment', 'Comments']];
    return (
        <form onSubmit={(e) => { e.preventDefault(); form.post('/settings/ai-reply', { preserveScroll: true }); }}>
            <div className="card"><h3>{t('AI Reply')}</h3><div className="card-sub">{t('How much the AI may do alone, per channel - for a new channel, starting with Draft only for the first 7 days is recommended')}</div>
                {rows.map(([key, label]) => (
                    <div className="frow" key={key}><label className="fl">{label}{key === 'comment' ? <span className="mut"> ({t('runs one step more cautiously')})</span> : ''}</label>
                        <select className="inp" value={form.data[key]} onChange={(e) => form.setData(key, e.target.value)}>
                            {MODES.map(([v, l]) => <option key={v} value={v}>{t(l)}</option>)}
                        </select></div>
                ))}
                <div className="frow"><label className="fl">{t('Working Hours')}</label><input className="inp" value={form.data.working_hours} onChange={(e) => form.setData('working_hours', e.target.value)} /></div>
                <div className="sm mut">{t('Outside working hours the AI only drafts. The first 7 days in Draft only is a recommendation, not a lock.')}</div>
                <SaveBar />
            </div>
        </form>
    );
}

function TalkerForm({ ai }) {
    const tk = ai?.talker || {};
    // The provider (model + API keys) is the platform's: sellers and
    // view-as sessions see this form read-only. Their own AI behaviour
    // lives in the AI Reply / Negotiation / Behaviour forms, which are
    // namespaced to their shop. The Check connection button stays live
    // for everyone - it changes nothing and never shows the key.
    const editable = ai?.talkerEditable === true;
    const form = useForm({
        enabled: !!tk.enabled,
        normal_provider: tk.normal_provider || 'gemini',
        normal_model: tk.normal_model || 'gemini-3.5-flash',
        complex_provider: tk.complex_provider || 'claude',
        complex_model: tk.complex_model || 'claude-sonnet-4-5',
        route_angry: tk.route_angry !== false,
        route_long_bargain: tk.route_long_bargain !== false,
        gemini_key: '',
        claude_key: '',
    });
    const [checks, setChecks] = useState({});
    const runCheck = async (provider, typedKey) => {
        setChecks((c) => ({ ...c, [provider]: { busy: true } }));
        const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
        try {
            const res = await fetch('/settings/ai-talker/test', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' }, body: JSON.stringify({ provider, key: typedKey || '' }) });
            const json = await res.json();
            setChecks((c) => ({ ...c, [provider]: json }));
        } catch {
            setChecks((c) => ({ ...c, [provider]: { ok: false, detail: t('Check failed - try again') } }));
        }
    };
    const tier = (name, label) => {
        const provider = form.data[name + '_provider'];
        const keyField = provider + '_key';
        const keySet = provider === 'gemini' ? tk.gemini_key_set : tk.claude_key_set;
        const check = checks[provider];
        return (
            <>
                <div className="b" style={{ marginTop: 14 }}>{t(label)}</div>
                <div className="frow"><label className="fl">{t('Provider')}</label>
                    <select className="inp" value={provider} disabled={!editable} onChange={(e) => form.setData(name + '_provider', e.target.value)}>
                        <option value="gemini">Gemini (Google)</option>
                        <option value="claude">Claude (Anthropic)</option>
                    </select></div>
                <div className="frow"><label className="fl">{t('Model')}</label><input className="inp" value={form.data[name + '_model']} disabled={!editable} onChange={(e) => form.setData(name + '_model', e.target.value)} /></div>
                <div className="frow"><label className="fl">{t('API key')}</label>
                    <div className="flex" style={{ gap: 8, flex: 1 }}>
                        <input className="inp" type="password" autoComplete="new-password" style={{ flex: 1 }} value={form.data[keyField]} disabled={!editable} onChange={(e) => form.setData(keyField, e.target.value)} placeholder={keySet ? (editable ? t('Saved - leave blank to keep it') : t('Saved - set by the platform')) : ''} />
                        <button type="button" className="btn" disabled={check?.busy} onClick={() => runCheck(provider, form.data[keyField])}>{t('Check connection')}</button>
                    </div></div>
                {check && !check.busy && (
                    <div className="sm" style={{ color: check.ok ? '#16A34A' : '#DC2626' }}>{check.detail}</div>
                )}
            </>
        );
    };
    return (
        <form onSubmit={(e) => { e.preventDefault(); form.post('/settings/ai-talker', { preserveScroll: true, onSuccess: () => form.reset('gemini_key', 'claude_key') }); }}>
            <div className="card" style={{ marginTop: 16 }}><h3>{t('AI Model')}</h3>
                <div className="card-sub">{t('The model only writes the reply in a natural voice - the Rule Brain still decides every fact and figure, and every figure is re-checked before sending')}</div>
                {!editable && <div className="sm mut" style={{ marginBottom: 8 }}>{t('The AI model and its API keys are set by the platform - every shop uses the same model.')}</div>}
                <div className="frow"><label className="fl">{t('Use AI model for replies')}</label>
                    <button type="button" className={`switch ${form.data.enabled ? 'on' : ''}`} aria-label="toggle" disabled={!editable} onClick={() => form.setData('enabled', !form.data.enabled)} /></div>
                {tier('normal', 'Everyday replies')}
                {tier('complex', 'Complex replies')}
                <div className="b" style={{ marginTop: 14 }}>{t('Which replies use the complex model')}</div>
                <div className="frow"><label className="fl">{t('Angry customers')}</label>
                    <button type="button" className={`switch ${form.data.route_angry ? 'on' : ''}`} aria-label="toggle" disabled={!editable} onClick={() => form.setData('route_angry', !form.data.route_angry)} /></div>
                <div className="frow"><label className="fl">{t('Long bargaining (3rd offer onwards)')}</label>
                    <button type="button" className={`switch ${form.data.route_long_bargain ? 'on' : ''}`} aria-label="toggle" disabled={!editable} onClick={() => form.setData('route_long_bargain', !form.data.route_long_bargain)} /></div>
                {editable && <SaveBar />}
            </div>
        </form>
    );
}

function BehaviorForm({ ai }) {
    const b = ai?.behavior || {};
    const form = useForm({
        angry_holding: !!b.angry_holding,
        honorific: b.honorific || 'auto',
        daily_llm_cap: b.daily_llm_cap ?? 0,
        debounce_seconds: b.debounce_seconds ?? 0,
    });
    return (
        <form onSubmit={(e) => { e.preventDefault(); form.post('/settings/ai-behavior', { preserveScroll: true }); }}>
            <div className="card" style={{ marginTop: 16 }}><h3>{t('AI Behaviour')}</h3>
                <div className="card-sub">{t('How the AI speaks and how much it may spend - code enforces every limit here')}</div>
                <div className="frow"><label className="fl">{t('Holding line for angry customers')}</label>
                    <button type="button" className={`switch ${form.data.angry_holding ? 'on' : ''}`} aria-label="toggle" onClick={() => form.setData('angry_holding', !form.data.angry_holding)} /></div>
                <div className="sm mut">{t('One short line - "our admin has been told" - then a human takes over. Off = fully silent handover.')}</div>
                <div className="frow"><label className="fl">{t('How replies address the customer')}</label>
                    <select className="inp" value={form.data.honorific} onChange={(e) => form.setData('honorific', e.target.value)}>
                        <option value="auto">{t('Auto - from the customer name')}</option>
                        <option value="apu">{t('Everyone: আপু')}</option>
                        <option value="bhaiya">{t('Everyone: ভাইয়া')}</option>
                        <option value="none">{t('No honorific')}</option>
                    </select></div>
                <div className="frow"><label className="fl">{t('Daily AI model call limit (0 = no limit)')}</label><input className="inp" type="number" min="0" value={form.data.daily_llm_cap} onChange={(e) => form.setData('daily_llm_cap', e.target.value)} /></div>
                <div className="frow"><label className="fl">{t('Wait seconds before answering a burst of messages (0 = off)')}</label><input className="inp" type="number" min="0" max="60" value={form.data.debounce_seconds} onChange={(e) => form.setData('debounce_seconds', e.target.value)} /></div>
                <div className="sm mut">{t('Customers often send 3-4 short messages in a row. With this on, the AI waits, reads them together, and answers once.')}</div>
                <SaveBar />
            </div>
        </form>
    );
}

function NegotiationForm({ ai }) {
    const n = ai?.negotiation || { max: 15, step: 5, free_delivery_min: 1000 };
    const form = useForm({ max_discount: n.max, step: n.step, free_delivery_min: n.free_delivery_min });
    const price = 600;
    // Mirror NegotiationService::ladder() exactly (Z4 observation):
    // rungs step down by the step %, each clamped at the floor, and
    // the true floor (max discount, rounded UP) is appended whenever
    // the last step does not land on it. The old loop stopped at the
    // last whole step and labelled THAT the floor - at step 10 / max
    // 15 it called ৳540 the floor while the AI really goes to ৳510.
    const stepPct = Math.max(1, Number(form.data.step) || 5);
    const maxPct = Number(form.data.max_discount) || 0;
    const floorPrice = Math.ceil(price * (1 - maxPct / 100));
    const rungs = [price];
    const stepCount = Math.floor(maxPct / stepPct);
    for (let i = 1; i <= stepCount; i++) rungs.push(Math.max(Math.round(price * (1 - (stepPct * i) / 100)), floorPrice));
    if (rungs[rungs.length - 1] > floorPrice) rungs.push(floorPrice);
    return (
        <form onSubmit={(e) => { e.preventDefault(); form.post('/settings/ai-negotiation', { preserveScroll: true }); }}>
            <div className="card"><h3>{t('Price & Negotiation')}</h3><div className="card-sub">{t('The AI lowers the price step by step - never below the floor, held back by code')}</div>
                <div className="frow"><label className="fl">{t('Maximum discount (%)')}</label><input className="inp" type="number" value={form.data.max_discount} onChange={(e) => form.setData('max_discount', e.target.value)} /></div>
                <div className="frow"><label className="fl">{t('Discount per step (%)')}</label><input className="inp" type="number" value={form.data.step} onChange={(e) => form.setData('step', e.target.value)} /></div>
                <div className="rule-card"><div className="b">{t('Price ladder (example)')}</div>
                    <div className="flex mt8" style={{ gap: 8, flexWrap: 'wrap' }}>
                        {rungs.map((x, i) => <span key={i} style={{ display: 'contents' }}>{i > 0 && <span>→</span>}<span className={i === rungs.length - 1 ? 'pill red' : 'pill'}>৳{x}{i === rungs.length - 1 ? ' (floor)' : ''}</span></span>)}
                    </div></div>
                <div className="frow"><label className="fl">{t('Free delivery (at least ৳)')}</label><input className="inp" type="number" value={form.data.free_delivery_min} onChange={(e) => form.setData('free_delivery_min', e.target.value)} /></div>
                <SaveBar />
            </div>
        </form>
    );
}

function KnowledgeForm({ ai }) {
    const entries = ai?.knowledge || [];
    const add = useForm({ title: '', body: '' });
    return (
        <div className="card"><h3>{t('Knowledge')}</h3><div className="card-sub">{t('The AI reads these notes to build answers - if it is not here, the AI will not make it up')}</div>
            {entries.map((e) => <KnowledgeRow key={e.id} entry={e} />)}
            <form onSubmit={(ev) => { ev.preventDefault(); add.post('/settings/ai-knowledge', { preserveScroll: true, onSuccess: () => add.reset() }); }} className="rule-card">
                <div className="frow"><label className="fl">{t('New note title')}</label><input className="inp" value={add.data.title} onChange={(e) => add.setData('title', e.target.value)} required /></div>
                <div className="frow"><label className="fl">{t('Note')}</label><textarea className="inp" rows="3" value={add.data.body} onChange={(e) => add.setData('body', e.target.value)} required /></div>
                <SaveBar />
            </form>
        </div>
    );
}

function KnowledgeRow({ entry }) {
    const form = useForm({ title: entry.title, body: entry.body });
    return (
        <form onSubmit={(e) => { e.preventDefault(); form.patch(`/settings/ai-knowledge/${entry.id}`, { preserveScroll: true }); }} className="rule-card">
            <div className="frow"><label className="fl">{entry.title}</label><textarea className="inp" rows="3" value={form.data.body} onChange={(e) => form.setData('body', e.target.value)} /></div>
            <div className="flex" style={{ gap: 8 }}>
                <span className="spacer" />
                <button type="button" className="btn" onClick={async () => { if (await confirmDialog(t('Delete this note?'))) router.delete(`/settings/ai-knowledge/${entry.id}`, { preserveScroll: true }); }}>{t('Delete')}</button>
                <button type="submit" className="btn pri">{t('Save Changes')}</button>
            </div>
        </form>
    );
}

function DeletionLogs({ m2 }) {
    const [q, setQ] = useState('');
    const [by, setBy] = useState('');
    const [from, setFrom] = useState('');
    const [to, setTo] = useState('');
    const logs = m2.deletionLogs || [];
    const people = [...new Set(logs.map((l) => l.by).filter(Boolean))];
    const shown = logs.filter((l) =>
        (!q || `${l.ref} ${l.reason || ''} ${l.by || ''}`.toLowerCase().includes(q.toLowerCase()))
        && (!by || l.by === by)
        && (!from || (l.date && l.date >= from))
        && (!to || (l.date && l.date <= to)));
    const restore = async (l) => { if (await confirmDialog(`${t('Restore order')} ${l.ref}?`)) router.post(`/settings/deletion-logs/${l.id}/restore`, {}, { preserveScroll: true }); };
    return (
        <div className="card mb12"><h3>{t('Deletion Logs')}</h3><div className="card-sub">{t('Deleted orders can be restored from here - the order comes back exactly as it was')}</div>
            <div className="flex" style={{ gap: 8, flexWrap: 'wrap', marginBottom: 12 }}>
                <input className="inp" style={{ maxWidth: 240 }} placeholder={t('Search invoice, reason, person')} value={q} onChange={(e) => setQ(e.target.value)} />
                <select className="inp" style={{ maxWidth: 200 }} value={by} onChange={(e) => setBy(e.target.value)}>
                    <option value="">{t('Deleted by: everyone')}</option>
                    {people.map((person) => <option key={person} value={person}>{person}</option>)}
                </select>
                <input className="inp" type="date" style={{ maxWidth: 170 }} value={from} onChange={(e) => setFrom(e.target.value)} aria-label={t('From date')} />
                <input className="inp" type="date" style={{ maxWidth: 170 }} value={to} onChange={(e) => setTo(e.target.value)} aria-label={t('To date')} />
            </div>
            <table className="tbl"><thead><tr><th>{t('Item')}</th><th>{t('Deleted By')}</th><th>{t('Reason')}</th><th>{t('When')}</th><th></th></tr></thead>
                <tbody>
                    {shown.map((l) => <tr key={l.id}><td>{t(l.type || 'Order')} {l.ref}</td><td>{l.by}</td><td>{l.reason}</td><td>{l.when}</td>
                        <td>{l.restored ? <span className="pill green">{t('Restored')}</span>
                            : l.restorable ? <button type="button" className="btn" onClick={() => restore(l)}>{t('Restore')}</button>
                            : <span className="sm mut">{t('View only')}</span>}</td></tr>)}
                    {shown.length === 0 && <tr><td colSpan="5" className="mut">{logs.length === 0 ? t('Nothing has been deleted yet') : t('No deletion matches this search')}</td></tr>}
                </tbody></table></div>
    );
}

function AdvancedSections({ m2, autoApprove, orderArchive }) {
    const [adv, setAdv] = useSyncedState(m2.advanced || { invoice_show_sku: true, default_source: '', auto_call_enabled: false });
    const [aa, setAa] = useSyncedState(autoApprove || { enabled: true, threshold: 60 });
    const [oa, setOa] = useSyncedState(orderArchive || { enabled: true, days: 30 });
    const visibleSources = (m2.sources || []).filter((s) => s.is_visible);
    return (<>
        <div className="card mb12"><h3>{t('Order Creation & Invoice')}</h3><div className="card-sub">{t('Defaults the New Order form and the printed invoice start with')}</div>
            <div className="conn-row">
                <div style={{ flex: 1 }}><div className="b">{t('Default Order Source')}</div><div className="sm mut">{t('Pre-selected on the New Order form - staff can still change it')}</div></div>
                <select className="inp" style={{ maxWidth: 240 }} value={adv.default_source || ''} onChange={(e) => setAdv({ ...adv, default_source: e.target.value })}>
                    <option value="">{t('None - staff must choose')}</option>
                    {visibleSources.map((s) => <option key={s.code} value={s.code}>{s.label}</option>)}
                </select>
            </div>
            <div className="conn-row">
                <div style={{ flex: 1 }}><div className="b">{t('Show SKU on Invoice')}</div><div className="sm mut">{t('The printed invoice shows each product SKU next to its name')}</div></div>
                <button type="button" className={`switch ${adv.invoice_show_sku ? 'on' : ''}`} aria-label="Show SKU on Invoice" onClick={() => setAdv({ ...adv, invoice_show_sku: !adv.invoice_show_sku })} />
            </div>
            <div className="flex mt16"><span className="spacer" /><button type="button" className="btn pri" onClick={() => router.post('/settings/advanced', { invoice_show_sku: !!adv.invoice_show_sku, default_source: adv.default_source || '' }, { preserveScroll: true })}>{t('Save Changes')}</button></div>
        </div>
        <div className="card mb12"><h3>{t('Auto Call & Courier Automation')}</h3><div className="card-sub">{t('Automatic confirmation calls and courier auto-approve for this shop')}</div>
            <div className="conn-row">
                <div style={{ flex: 1 }}><div className="b">{t('Auto Confirmation Call')}</div><div className="sm mut">{t('New orders get an automatic press-1 / press-2 confirmation call. Key actions and the announcement are set in Call Center.')}</div></div>
                <button type="button" className={`switch ${adv.auto_call_enabled ? 'on' : ''}`} aria-label="Auto Confirmation Call"
                    onClick={() => { const next = !adv.auto_call_enabled; setAdv({ ...adv, auto_call_enabled: next }); router.post('/call-center/auto/toggle', { enabled: next }, { preserveScroll: true }); }} />
            </div>
            <div className="conn-row">
                <div style={{ flex: 1 }}><div className="b">{t('Courier Auto-Approve')}</div><div className="sm mut">{t('Orders from customers with a good delivery history approve themselves')}</div></div>
                <input className="inp" type="number" min="1" max="100" style={{ maxWidth: 90 }} value={aa.threshold}
                    onChange={(e) => setAa({ ...aa, threshold: e.target.value })} aria-label={t('Minimum success rate %')} />
                <span className="sm mut">% {t('success')}</span>
                <button type="button" className={`switch ${aa.enabled ? 'on' : ''}`} aria-label="Courier Auto-Approve" onClick={() => setAa({ ...aa, enabled: !aa.enabled })} />
            </div>
            <div className="flex mt16"><span className="spacer" /><button type="button" className="btn pri" onClick={() => router.post('/settings/auto-approve', { auto_approve_enabled: !!aa.enabled, auto_approve_threshold: Number(aa.threshold) || 60 }, { preserveScroll: true })}>{t('Save Changes')}</button></div>
        </div>
        <div className="card mb12"><h3>{t('Order Archive')}</h3><div className="card-sub">{t('Delivered orders move out of the order list after this many days. Nothing is deleted - money, reports and success rate stay exactly the same, and archived orders are under the Archived tab.')}</div>
            <div className="conn-row">
                <div style={{ flex: 1 }}><div className="b">{t('Auto-archive delivered orders')}</div><div className="sm mut">{t('Counted from the delivery date')}</div></div>
                <input className="inp" type="number" min="1" max="3650" style={{ maxWidth: 90 }} value={oa.days}
                    onChange={(e) => setOa({ ...oa, days: e.target.value })} aria-label={t('Archive after days')} />
                <span className="sm mut">{t('days')}</span>
                <button type="button" className={`switch ${oa.enabled ? 'on' : ''}`} aria-label="Auto-archive delivered orders" onClick={() => setOa({ ...oa, enabled: !oa.enabled })} />
            </div>
            <div className="flex mt16"><span className="spacer" /><button type="button" className="btn pri" onClick={() => router.post('/settings/order-archive', { auto_archive_enabled: !!oa.enabled, auto_archive_days: Number(oa.days) || 30 }, { preserveScroll: true })}>{t('Save Changes')}</button></div>
        </div>
        <div className="card mb12"><h3>{t('Maintenance')}</h3><div className="card-sub">{t('Safe housekeeping actions for this shop - nothing here deletes orders or products')}</div>
            <div className="conn-row">
                <div style={{ flex: 1 }}><div className="b">{t('Clear Cache')}</div><div className="sm mut">{t('Drops this shop\'s cached settings and summary figures so every screen re-reads fresh values')}</div></div>
                <button type="button" className="btn" onClick={() => router.post('/settings/cache-clear', {}, { preserveScroll: true })}>{t('Clear Cache')}</button>
            </div>
            <div className="conn-row">
                <div style={{ flex: 1 }}><div className="b">{t('Rebuild Branch Stock')}</div><div className="sm mut">{t('Re-derives branch stock figures from product stock')}</div></div>
                <button type="button" className="btn" onClick={() => router.post('/settings/maintenance/rederive-stock', {}, { preserveScroll: true })}>{t('Rebuild')}</button>
            </div>
        </div>
    </>);
}


function Security({ tab, totpEnabled, totpEnrolled, m2, devices = null, hasShop = true, isPlatform = false, viewing = false, autoApprove = null, orderArchive = null }) {
    if (tab === 'records') return <><DeletionLogs m2={m2} />
            <div className="card"><h3>{t('Settings Change History')}</h3><div className="card-sub">{t('Who changed which setting, and when - record only, no rollback (v1)')}</div>
                <table className="tbl"><thead><tr><th>{t('Setting')}</th><th>{t('Change')}</th><th>{t('By')}</th><th>{t('When')}</th></tr></thead>
                    <tbody>
                        {m2.changeHistory.map((c, i) => <tr key={i}><td>{c.key}</td><td>{c.old} → {c.new}</td><td>{c.by}</td><td>{c.when}</td></tr>)}
                        {m2.changeHistory.length === 0 && <tr><td colSpan="4" className="mut">{t('No setting has been changed yet')}</td></tr>}
                    </tbody></table></div>
        </>;
    if (tab === 'advanced') {
        // security.totp_enabled is ONE platform-wide switch, not a shop
        // setting: only a platform admin outside view-as may flip it.
        // Everyone else sees the current status read-only - a live
        // switch here used to fire a POST that 403'd into a full-screen
        // error modal for sellers (Round 2 Hunt B F2).
        const canToggleTotp = isPlatform && !viewing;
        const toggleTotp = () => { if (canToggleTotp) router.post('/settings/totp', { enabled: !totpEnabled }, { preserveScroll: true }); };
        return (
            <>
                <div className="card mb12"><h3>{t('Advanced Settings')}</h3><div className="card-sub">{t('Change with care - these affect the whole shop')}</div>
                    <div className="conn-row">
                        <div style={{ flex: 1 }}>
                            <div className="b">{t('Two-Factor Login (TOTP)')}</div>
                            <div className="sm mut">{totpEnabled
                                ? (totpEnrolled ? t('On - your account asks for an authenticator code at every login') : t('On - set up your authenticator to finish turning it on for your account'))
                                : t('When on, every login also needs a 6-digit code from Google Authenticator')}</div>
                            {canToggleTotp
                                ? <div className="sm mut">{t('This switch applies to every login on the platform.')}</div>
                                : (!isPlatform && <div className="sm mut">{t('Set by the platform - only the platform admin can change this')}</div>)}
                        </div>
                        {totpEnabled && !totpEnrolled && <Link href="/totp/setup" className="btn pri">{t('Set up authenticator')}</Link>}
                        <button className={`switch ${totpEnabled ? 'on' : ''}`} onClick={toggleTotp} disabled={!canToggleTotp} aria-label="toggle two-factor login" style={!canToggleTotp ? { opacity: .5, cursor: 'not-allowed' } : undefined} />
                    </div>
                    <div className="conn-row"><div style={{ flex: 1 }}><div className="b">{t('Require Device Approval')}</div><div className="sm mut">{t('A new device cannot enter until an admin approves it')}</div>{hasShop && !devices?.can_manage && <div className="sm mut">{t('Only the shop owner can change this')}</div>}</div><button type="button" className={`switch ${devices?.require_device_approval ? 'on' : ''}`} disabled={!hasShop || !devices?.can_manage} onClick={() => router.post('/settings/devices/toggle', { enabled: !devices?.require_device_approval }, { preserveScroll: true })} aria-label="toggle require device approval" style={(!hasShop || !devices?.can_manage) ? { opacity: .5, cursor: 'not-allowed' } : undefined} /></div>
                    <div className="conn-row"><div style={{ flex: 1 }}><div className="b" style={{ color: 'var(--bad)' }}>{t('Reset Shop Data')}</div><div className="sm mut">{t('Every order and product will be deleted - this cannot be undone')}</div><div className="sm mut">{t('Module is not developed yet')}</div></div><button className="btn" disabled style={{ color: 'var(--bad)', borderColor: '#f0caca', opacity: .5, cursor: 'not-allowed' }}>{t('Reset')}</button></div>
                </div>
                {hasShop ? <><AdvancedSections m2={m2} autoApprove={autoApprove} orderArchive={orderArchive} /><OrderTogglesForm m2={m2} /><InventorySettingsForm m2={m2} /><FinanceSettingsForm m2={m2} /></> : <ShopScopeNotice />}
            </>
        );
    }
    if (!hasShop) return <ShopScopeNotice />;
    if (!devices?.can_manage) return (
        <div className="card"><h3>{t('Device Approvals')}</h3>
            <div className="card-sub">{t('Only the shop owner can approve devices.')}</div></div>
    );
    const deviceRow = (d, actions) => (
        <div className="conn-row" key={d.id}>
            <div style={{ flex: 1, minWidth: 0 }}>
                <div className="b">{d.user_name} <span className="sm mut">{d.user_email}</span></div>
                <div className="sm mut" style={{ wordBreak: 'break-all' }}>{d.user_agent || t('Unknown device')}</div>
                <div className="sm mut">{t('IP')}: {d.ip || '-'} · {t('Last seen')}: {d.last_seen_at || '-'} · {t('First seen')}: {d.first_seen_at || '-'}</div>
                {d.approved_by && <div className="sm mut">{t('Approved by')} {d.approved_by}{d.approved_at ? ` · ${d.approved_at}` : ''}</div>}
            </div>
            {actions}
        </div>
    );
    const act = (d, action) => router.post(`/settings/devices/${d.id}/${action}`, {}, { preserveScroll: true });
    return (
        <>
            <div className="card mb12"><h3>{t('Device Approvals')}</h3>
                <div className="card-sub">{devices.require_device_approval
                    ? t('Device approval is on - a new device cannot sign in until you approve it here')
                    : t('Device approval is off - turn it on in Advanced Settings to hold new devices for approval')}</div>
                <h4 style={{ margin: '14px 0 4px' }}>{t('Pending')} ({devices.pending.length})</h4>
                {devices.pending.length === 0 && <div className="sm mut">{t('No pending device requests')}</div>}
                {devices.pending.map((d) => deviceRow(d, (
                    <div className="flex" style={{ gap: 8 }}>
                        <button type="button" className="btn pri" onClick={() => act(d, 'approve')}>{t('Approve')}</button>
                        <button type="button" className="btn" style={{ color: 'var(--bad)' }} onClick={() => act(d, 'reject')}>{t('Reject')}</button>
                    </div>
                )))}
            </div>
            <div className="card mb12"><h3>{t('Approved devices')} ({devices.approved.length})</h3>
                {devices.approved.length === 0 && <div className="sm mut">{t('No approved devices yet')}</div>}
                {devices.approved.map((d) => deviceRow(d, (
                    <button type="button" className="btn" style={{ color: 'var(--bad)' }} onClick={async () => { if (await confirmDialog(t('Revoke this device? It will not be able to sign in while device approval is on.'))) act(d, 'revoke'); }}>{t('Revoke')}</button>
                )))}
            </div>
            {devices.rejected.length > 0 && (
                <div className="card"><h3>{t('Rejected devices')} ({devices.rejected.length})</h3>
                    {devices.rejected.map((d) => deviceRow(d, (
                        <button type="button" className="btn pri" onClick={() => act(d, 'approve')}>{t('Approve')}</button>
                    )))}
                </div>
            )}
        </>
    );
}

function FinanceSettingsForm({ m2 }) {
    const [fin, setFin] = useSyncedState(m2.finance);
    if (!fin) return null;
    return (
        <div className="card"><h3>{t('Finance')}</h3><div className="card-sub">{t('How the Finance module behaves for this shop')}</div>
            <div className="conn-row">
                <div style={{ flex: 1 }}><div className="b">{t('Daily Closing')}</div><div className="sm mut">{t('Match the cash in hand against the books every day; a mismatch raises a Work Inbox task')}</div></div>
                <button className={`switch ${fin.daily_closing ? 'on' : ''}`} aria-label="Daily Closing" onClick={() => setFin({ ...fin, daily_closing: !fin.daily_closing })} />
            </div>
            <div className="conn-row">
                <div style={{ flex: 1 }}><div className="b">{t('Advance Money Goes To')}</div><div className="sm mut">{t('When a customer pays an order advance (bKash/Nagad), the money lands in this account')}</div></div>
                <select className="inp" style={{ maxWidth: 240 }} value={fin.advance_account_id || ''} onChange={(e) => setFin({ ...fin, advance_account_id: Number(e.target.value) || 0 })}>
                    <option value="">{t('First mobile account')}</option>
                    {(fin.accounts || []).map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
                </select>
            </div>
            <div className="flex mt16"><span className="spacer" /><button className="btn pri" onClick={() => router.post('/settings/finance', { daily_closing: !!fin.daily_closing, advance_account_id: fin.advance_account_id || 0 }, { preserveScroll: true })}>{t('Save Changes')}</button></div>
        </div>
    );
}

function InventorySettingsForm({ m2 }) {
    const [inv, setInv] = useSyncedState(m2.inventory);
    const rows = [
        ['branch_stock_enabled', 'Multi Warehouse / Branch Stock', 'Each branch keeps its own stock count; transfers move stock between branches'],
        ['warehouse_cartons', 'Warehouse Cartons', 'Transfers also record how many cartons move'],
        ['stock_management_disabled', 'Disable Stock Management', 'Orders flow without reserving or deducting stock'],
    ];
    return (
        <div className="card"><h3>{t('Inventory')}</h3><div className="card-sub">{t('How stock is kept across the shop')}</div>
            {rows.map(([key, label, desc]) => (
                <div className="conn-row" key={key}>
                    <div style={{ flex: 1 }}><div className="b">{t(label)}</div><div className="sm mut">{t(desc)}</div></div>
                    <button className={`switch ${inv[key] ? 'on' : ''}`} aria-label={label} onClick={() => setInv({ ...inv, [key]: !inv[key] })} />
                </div>
            ))}
            <div className="conn-row">
                <div style={{ flex: 1 }}><div className="b">{t('Stock Valuation')}</div><div className="sm mut">{t('How the Stock Ledger values your stock')}</div></div>
                <select className="inp" style={{ maxWidth: 240 }} value={inv.valuation} onChange={(e) => setInv({ ...inv, valuation: e.target.value })}>
                    <option value="average_cost">{t('Product Average Cost')}</option>
                </select>
            </div>
            <div className="flex mt16"><span className="spacer" /><button className="btn pri" onClick={() => router.post('/settings/inventory', inv, { preserveScroll: true })}>{t('Save Changes')}</button></div>
        </div>
    );
}

function OrderTogglesForm({ m2 }) {
    const [tg, setTg] = useSyncedState(m2.toggles);
    const rows = [
        ['show_email', 'Show Email Field', 'The New Order form shows an email field'],
        ['show_alt_number', 'Show Alternative Number Field', 'The New Order form shows a second phone number field'],
        ['mandatory_source', 'Order Source is Mandatory', 'A new order cannot be saved without choosing its source'],
        ['mandatory_shipping_note', 'Shipping Note is Mandatory', 'A new order cannot be saved without a shipping note'],
        ['mandatory_advance_txn', 'Advance Needs a Transaction ID', 'When an advance is taken, the bKash/Nagad transaction ID must be written'],
        ['cross_sale', 'Cross Sale Suggestions', 'Related products can be offered while taking an order'],
    ];
    return (
        <div className="card"><h3>{t('New Order Form')}</h3><div className="card-sub">{t('These switches shape the New Order form - change one and the form changes')}</div>
            {rows.map(([key, label, desc]) => (
                <div className="conn-row" key={key}>
                    <div style={{ flex: 1 }}><div className="b">{t(label)}</div><div className="sm mut">{t(desc)}</div></div>
                    <button className={`switch ${tg[key] ? 'on' : ''}`} aria-label={label} onClick={() => setTg({ ...tg, [key]: !tg[key] })} />
                </div>
            ))}
            <div className="flex mt16"><span className="spacer" /><button className="btn pri" onClick={() => router.post('/settings/order-toggles', tg, { preserveScroll: true })}>{t('Save Changes')}</button></div>
        </div>
    );
}

const pkgTk = (n) => `৳${Number(n || 0).toLocaleString('en-IN')}`;

/** Pack feature catalog - mirrors PointPack::FEATURE_CATALOG on the server. */
const PACK_FEATURES = [{ key: 'call_center', label: 'PBX Call Center' }];

function PackagesSettings({ data }) {
    const packs = data?.packs || [];
    const pricing0 = data?.pricing || {};
    const [editing, setEditing] = useState(null);
    const addForm = useForm({ name: '', price_bdt: '', credits: '', validity_type: 'monthly', features: [] });
    const editForm = useForm({ name: '', price_bdt: '', credits: '', validity_type: 'monthly', active: true, features: [] });
    const add = (e) => { e.preventDefault(); addForm.post('/settings/packages', { preserveScroll: true, onSuccess: () => addForm.reset() }); };
    const openEdit = (p) => { setEditing(p); editForm.setData({ name: p.name, price_bdt: p.price_bdt, credits: p.credits, validity_type: p.validity_type, active: p.active, features: p.features || [] }); };
    const saveEdit = (e) => { e.preventDefault(); editForm.patch(`/settings/packages/${editing.id}`, { preserveScroll: true, onSuccess: () => setEditing(null) }); };
    const remove = async (p) => { if (await confirmDialog(`${t('Delete pack')} ${p.name}?`)) router.delete(`/settings/packages/${p.id}`, { preserveScroll: true }); };
    const fields = (form) => (
        <>
            <div className="frow"><label className="fl">{t('Pack name')}</label><input className="inp" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} required /></div>
            <div className="frow"><label className="fl">{t('Price (৳)')}</label><input className="inp" type="number" min="0" value={form.data.price_bdt} onChange={(e) => form.setData('price_bdt', e.target.value)} required /></div>
            <div className="frow"><label className="fl">{t('Points (credits)')}</label><input className="inp" type="number" min="1" value={form.data.credits} onChange={(e) => form.setData('credits', e.target.value)} required /></div>
            <div className="frow"><label className="fl">{t('Validity')}</label>
                <select className="inp" value={form.data.validity_type} onChange={(e) => form.setData('validity_type', e.target.value)}>
                    <option value="monthly">{t('Monthly - points reset every 30 days')}</option>
                    <option value="yearly_wallet">{t('Yearly wallet - points carry for 12 months')}</option>
                </select>
            </div>
            {Number(form.data.credits) > 0 && Number(form.data.price_bdt) >= 0 && form.data.price_bdt !== '' && (
                <div style={{ fontSize: 12.5, color: 'var(--muted)' }}>{t('Per-order rate')}: {pkgTk((Number(form.data.price_bdt) / Number(form.data.credits)).toFixed(2))} / {t('order')}</div>
            )}
            <div className="frow"><label className="fl">{t('Included features')}</label>
                {PACK_FEATURES.map((f) => (
                    <label key={f.key} style={{ display: 'flex', gap: 8, alignItems: 'center', fontSize: 13.5, marginTop: 4 }}>
                        <input type="checkbox" checked={(form.data.features || []).includes(f.key)} onChange={(e) => form.setData('features', e.target.checked ? [...(form.data.features || []), f.key] : (form.data.features || []).filter((x) => x !== f.key))} /> {t(f.label)}
                    </label>
                ))}
                <div style={{ fontSize: 12, color: 'var(--muted)', marginTop: 4 }}>{t('A feature shows for a seller only when their current pack includes it. Changing a pack here applies to new purchases - sellers who already bought keep the features from their purchase.')}</div>
            </div>
        </>
    );

    return (
        <div>
            <div style={{ fontSize: 13, color: 'var(--muted)', marginBottom: 14 }}>{t('Sellers buy points with these packs. One point is spent when an order enters. Packs differ in points, price and included features - a feature like the PBX Call Center shows only for sellers whose pack includes it.')}</div>
            <div className="plat-pkgs" style={{ display: 'grid', gridTemplateColumns: 'repeat(3,1fr)', gap: 12, marginBottom: 14 }}>
                {packs.map((p) => (
                    <div key={p.id} className="card" style={{ display: 'flex', flexDirection: 'column' }}>
                        <div style={{ display: 'flex', alignItems: 'center' }}>
                            <div style={{ fontSize: 16, fontWeight: 700 }}>{p.name}</div>
                            <span style={{ marginLeft: 'auto' }}>{p.active ? <span className="pill green">{t('Active')}</span> : <span className="pill">{t('Off')}</span>}</span>
                        </div>
                        <div style={{ fontSize: 26, fontWeight: 700, margin: '8px 0 2px' }}>{pkgTk(p.price_bdt)}</div>
                        <div style={{ fontSize: 13.5 }}>{Number(p.credits).toLocaleString('en-IN')} {t('points')} · {pkgTk(p.rate)} / {t('order')}</div>
                        <div style={{ fontSize: 12.5, color: 'var(--muted)', marginTop: 2 }}>{p.validity_type === 'monthly' ? t('Monthly - points reset every 30 days') : t('Yearly wallet - points carry for 12 months')}</div>
                        {(p.feature_labels || []).length > 0 && <div style={{ fontSize: 12.5, color: '#1E7B34', fontWeight: 600, marginTop: 2 }}>{t('Includes')} {p.feature_labels.join(', ')}</div>}
                        <div style={{ marginTop: 'auto', display: 'flex', gap: 8, alignItems: 'center', paddingTop: 10 }}>
                            <span style={{ fontSize: 12.5, color: 'var(--muted)' }}>{p.sellers} {t('sellers')}</span>
                            <button className="btn" style={{ marginLeft: 'auto' }} onClick={() => openEdit(p)}>{t('Edit')}</button>
                            <button className="btn" style={{ color: '#B91C1C' }} onClick={() => remove(p)}>{t('Delete')}</button>
                        </div>
                    </div>
                ))}
            </div>

            <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: 12, alignItems: 'start' }}>
                <div className="card">
                    <h4 style={{ fontSize: 15, marginBottom: 10 }}>{t('Add a pack')}</h4>
                    <form onSubmit={add}>
                        {fields(addForm)}
                        <div className="flex mt16"><span className="spacer" /><button className="btn pri" disabled={addForm.processing}>{t('Create pack')}</button></div>
                    </form>
                </div>
                <PricingSettingsForm pricing={pricing0} />
                <RegistrationVerificationForm registration={data?.registration || {}} />
            </div>

            {editing && (
                <div className="modal-overlay" onClick={() => setEditing(null)}>
                    <div className="modal" onClick={(e) => e.stopPropagation()} style={{ maxWidth: 560, maxHeight: '88vh', overflowY: 'auto' }}>
                        <h3 style={{ fontSize: 17, marginBottom: 14 }}>{t('Edit pack')} - {editing.name}</h3>
                        <form onSubmit={saveEdit}>
                            {fields(editForm)}
                            <label style={{ display: 'flex', gap: 8, alignItems: 'center', marginTop: 10, fontSize: 13.5 }}>
                                <input type="checkbox" checked={!!editForm.data.active} onChange={(e) => editForm.setData('active', e.target.checked)} /> {t('Pack is active (sellers can buy it)')}
                            </label>
                            <div style={{ display: 'flex', gap: 8, marginTop: 16 }}>
                                <button type="button" className="btn" onClick={() => setEditing(null)}>{t('Cancel')}</button>
                                <button className="btn pri" disabled={editForm.processing} style={{ marginLeft: 'auto' }}>{t('Save')}</button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </div>
    );
}

function PricingSettingsForm({ pricing }) {
    const form = useForm({
        points_per_order: pricing.points_per_order ?? 1,
        onboarding_fee_bdt: pricing.onboarding_fee_bdt ?? 1000,
        onboarding_fee_enabled: pricing.onboarding_fee_enabled ?? true,
        low_balance_threshold: pricing.low_balance_threshold ?? 20,
        payment_instructions: pricing.payment_instructions ?? '',
        enforcement_enabled: pricing.enforcement_enabled ?? true,
    });
    useEffect(() => {
        form.setData({
            points_per_order: pricing.points_per_order ?? 1,
            onboarding_fee_bdt: pricing.onboarding_fee_bdt ?? 1000,
            onboarding_fee_enabled: pricing.onboarding_fee_enabled ?? true,
            low_balance_threshold: pricing.low_balance_threshold ?? 20,
            payment_instructions: pricing.payment_instructions ?? '',
            enforcement_enabled: pricing.enforcement_enabled ?? true,
        });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [pricing.points_per_order, pricing.onboarding_fee_bdt, pricing.onboarding_fee_enabled, pricing.low_balance_threshold, pricing.payment_instructions, pricing.enforcement_enabled]);
    const save = (e) => { e.preventDefault(); form.post('/settings/pricing', { preserveScroll: true }); };
    return (
        <div className="card">
            <h4 style={{ fontSize: 15, marginBottom: 4 }}>{t('Pricing settings')}</h4>
            <div style={{ fontSize: 12.5, color: 'var(--muted)', marginBottom: 10 }}>{t('These numbers drive the whole points system - change one here and it applies everywhere at once.')}</div>
            <form onSubmit={save}>
                <div className="frow"><label className="fl">{t('Points per order')}</label><input className="inp" type="number" min="1" max="100" value={form.data.points_per_order} onChange={(e) => form.setData('points_per_order', e.target.value)} required /></div>
                <div className="frow"><label className="fl">{t('Onboarding fee (৳, one-time)')}</label><input className="inp" type="number" min="0" value={form.data.onboarding_fee_bdt} onChange={(e) => form.setData('onboarding_fee_bdt', e.target.value)} required /></div>
                <div className="conn-row">
                    <div style={{ flex: 1 }}><div className="b">{t('Onboarding fee on')}</div><div className="sm mut">{t('When on, this fee is added to a new seller\'s first pack purchase and shown in the total on the pricing page and at checkout. When off, no fee is charged and it is not shown anywhere.')}</div></div>
                    <button type="button" className={`switch ${form.data.onboarding_fee_enabled ? 'on' : ''}`} aria-label={t('Onboarding fee on')} onClick={() => form.setData('onboarding_fee_enabled', !form.data.onboarding_fee_enabled)} />
                </div>
                <div className="frow"><label className="fl">{t('Low-balance warning at (points)')}</label><input className="inp" type="number" min="0" value={form.data.low_balance_threshold} onChange={(e) => form.setData('low_balance_threshold', e.target.value)} required /></div>
                <div className="frow"><label className="fl">{t('How to pay (shown to sellers)')}</label><textarea className="inp" rows={3} value={form.data.payment_instructions} onChange={(e) => form.setData('payment_instructions', e.target.value)} placeholder={t('e.g. Send money to bKash 01XXXXXXXXX, then tell us the transaction ID')} /></div>
                <div className="conn-row">
                    <div style={{ flex: 1 }}><div className="b">{t('Points system on')}</div><div className="sm mut">{t('When off, orders are never blocked and no points are spent. Turn off only in an emergency.')}</div></div>
                    <button type="button" className={`switch ${form.data.enforcement_enabled ? 'on' : ''}`} aria-label={t('Points system on')} onClick={() => form.setData('enforcement_enabled', !form.data.enforcement_enabled)} />
                </div>
                <div className="flex mt16"><span className="spacer" /><button className="btn pri" disabled={form.processing}>{t('Save pricing settings')}</button></div>
            </form>
        </div>
    );
}

function RegistrationVerificationForm({ registration }) {
    const form = useForm({
        verify_enabled: registration.verify_enabled ?? false,
        verify_channel: registration.verify_channel ?? 'email',
    });
    useEffect(() => {
        form.setData({
            verify_enabled: registration.verify_enabled ?? false,
            verify_channel: registration.verify_channel ?? 'email',
        });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [registration.verify_enabled, registration.verify_channel]);
    const save = (e) => { e.preventDefault(); form.post('/settings/registration', { preserveScroll: true }); };
    return (
        <div className="card">
            <h4 style={{ fontSize: 15, marginBottom: 4 }}>{t('Registration verification')}</h4>
            <div style={{ fontSize: 12.5, color: 'var(--muted)', marginBottom: 10 }}>{t('Controls the code a brand-new seller must enter right after signup, before their account opens. Sellers who already signed up are not affected.')}</div>
            <form onSubmit={save}>
                <div className="conn-row">
                    <div style={{ flex: 1 }}><div className="b">{t('Verify new sellers with a code')}</div><div className="sm mut">{t('When on, a new seller gets one 6-digit code after signup and must enter it to continue. When off, nothing is sent and signup works exactly as before.')}</div></div>
                    <button type="button" className={`switch ${form.data.verify_enabled ? 'on' : ''}`} aria-label={t('Verify new sellers with a code')} onClick={() => form.setData('verify_enabled', !form.data.verify_enabled)} />
                </div>
                <div className="frow" style={{ marginTop: 12 }}>
                    <label className="fl">{t('Send the code by')}</label>
                    <select className="inp" value={form.data.verify_channel} onChange={(e) => form.setData('verify_channel', e.target.value)} disabled={!form.data.verify_enabled}>
                        <option value="email">{t('Email only')}</option>
                        <option value="sms">{t('SMS only (to the mobile number)')}</option>
                        <option value="both">{t('Both SMS and email')}</option>
                    </select>
                </div>
                <div style={{ fontSize: 12.5, color: 'var(--muted)' }}>{t('SMS codes are sent from the platform gateway and paid by the platform - never from a seller balance.')}</div>
                <div className="flex mt16"><span className="spacer" /><button className="btn pri" disabled={form.processing}>{t('Save verification settings')}</button></div>
            </form>
        </div>
    );
}

export default function SettingsIndex({ group: initial = 'home', totpEnabled = false, totpEnrolled = false, devices = null, m2, couriers, autoApprove = null, orderArchive = null, ai, isPlatform = false, hasShop = true, packagesData = null, channels = null, myChannels = null, channelsPlatform = false, paymentGateway = null, platformPaymentGateway = null, home = null, integration = null, woo = null, pixel = null, staffRoles = null }) {
    const viewing = !!usePage().props.viewAs;
    const groups = [
        ...GROUPS,
        { id: 'features', label: 'Features & Menu', tabs: [] },
        ...(staffRoles?.can_manage ? [{ id: 'staff', label: 'Staff & Roles', tabs: [] }] : []),
        ...(isPlatform ? [{ id: 'packages', label: 'Seller Packages', tabs: [] }] : []),
    ];
    const [group, setGroup] = useState(initial);
    const g = groups.find((x) => x.id === group) || groups[0];
    const [tab, setTab] = useState(g.tabs[0]?.[0]);
    const pick = (id) => { setGroup(id); const ng = groups.find((x) => x.id === id); setTab(ng?.tabs[0]?.[0]); };
    useEffect(() => { pick(initial); }, [initial]);
    useEffect(() => { document.body.classList.add('setx-rail'); return () => document.body.classList.remove('setx-rail'); }, []);
    const [colQ, setColQ] = useState('');
    // Mobile: Settings opens as a full-screen submenu list; tapping an
    // item opens its content full-screen with a back button (desktop
    // keeps rail + column, both visible - CSS decides).
    const [mView, setMView] = useState('list');
    const pageId = group === 'staff' ? 'staff' : group === 'features' ? 'features' : group === 'home' ? 'home' : (tab || group);
    const go = (gid, tid) => { setGroup(gid); const ng = groups.find((x) => x.id === gid); setTab(tid || ng?.tabs[0]?.[0]); setMView('content'); window.scrollTo(0, 0); };
    return (
        <AppLayout>
            <Head title={t(g.label)} />
            <div className={`setx-wrap setx-m-${mView}`}>
            <div className="setx-col">
                <h2>{t('Settings')}</h2>
                <input className="inp" placeholder={t('Search settings')} value={colQ} onChange={(e) => setColQ(e.target.value)} />
                {SETTINGS_PAGES.map(([sec, items]) => {
                    const vis = items.filter(([, label]) => !colQ || label.toLowerCase().includes(colQ.toLowerCase()));
                    if (!vis.length) return null;
                    return (<div key={sec}><div className="setx-col-sec">{t(sec)}</div>
                        {vis.map(([id, label, gid, tid]) => (
                            <button key={id} className={`setx-col-item ${pageId === id || (id === 'ai' && group === 'ai') ? 'act' : ''}`} onClick={() => go(gid, tid)}><span>{t(label)}</span><svg className="setx-chev" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round"><path d="m9 18 6-6-6-6" /></svg></button>
                        ))}</div>);
                })}
                {isPlatform && <div><div className="setx-col-sec">{t('Platform')}</div><button className={`setx-col-item ${group === 'packages' ? 'act' : ''}`} onClick={() => go('packages')}><span>{t('Seller Packages')}</span></button></div>}
                <div className="setx-col-foot">
                    <Link className="setx-col-item" href="/support">{t('Help & Support')}</Link>
                    <div className="setx-col-item" style={{ cursor: 'default', color: 'var(--mut)' }}>{t('Scalenow Bd')} · {t('Updates')}</div>
                </div>
            </div>
            <div className="setx-body">
            <button type="button" className="setx-back" onClick={() => { setMView('list'); window.scrollTo(0, 0); }}>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round"><path d="m15 18-6-6 6-6" /></svg>
                {t('Settings')}
            </button>
            <div className="setx-head"><h1>{t(g.label)}</h1>{GROUP_SUB[group] && <p>{t(GROUP_SUB[group])}</p>}</div>
            {g.tabs.length > 0 && (
                <div className="setx-tabs">
                    {g.tabs.map(([id, label]) => <button key={id} className={`setx-tab ${tab === id ? 'act' : ''}`} onClick={() => setTab(id)}>{t(label)}</button>)}
                </div>
            )}
            <div style={{ height: g.tabs.length ? 0 : 18 }} />
            {group === 'home' && (hasShop ? <Home home={home} onGo={go} onSetup={(label) => { const [gid, tid] = SETUP_TARGETS[label] || []; if (gid) go(gid, tid); }} /> : <ShopScopeNotice />)}
            {group === 'business' && (hasShop ? <Business tab={tab} m2={m2} /> : <ShopScopeNotice />)}
            {group === 'api' && <Api tab={tab} couriers={couriers} autoApprove={autoApprove} channels={channels} myChannels={myChannels} channelsPlatform={channelsPlatform} channelsReadOnly={viewing} paymentGateway={paymentGateway} platformPaymentGateway={platformPaymentGateway} integration={integration} woo={woo} pixel={pixel} hasShop={hasShop} m2={m2} onGo={go} />}
            {group === 'calls' && (hasShop ? <Calls tab={tab} m2={m2} /> : <ShopScopeNotice />)}
            {group === 'ai' && <Ai tab={tab} ai={ai} hasShop={hasShop} />}
            {group === 'security' && <Security tab={tab} totpEnabled={totpEnabled} totpEnrolled={totpEnrolled} devices={devices} m2={m2} hasShop={hasShop} isPlatform={isPlatform} viewing={viewing} autoApprove={autoApprove} orderArchive={orderArchive} />}
            {group === 'packages' && isPlatform && <PackagesSettings data={packagesData} />}
            {group === 'staff' && staffRoles?.can_manage && <StaffRoles data={staffRoles} />}
            {group === 'features' && (hasShop ? <FeaturesMenu m2={m2} /> : <ShopScopeNotice />)}
            </div>
            </div>
        </AppLayout>
    );
}
