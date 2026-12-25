import { Head, Link, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import {
    AlertTriangle,
    CheckCircle2,
    Info,
    MessageSquareText,
    Pause,
    Play,
    Send,
    ShieldBan,
    ShieldCheck,
    Smartphone,
    Sparkles,
    Tag,
    Trash2,
    UserPlus,
    Wallet,
    X,
    XCircle,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import MarketingStudioNav from '@/Components/MarketingStudioNav';
import ModuleSettingsShortcut from '@/Components/ModuleSettingsShortcut';
import { confirmDialog } from '@/lib/confirm';
import { Verdict, fmt, fmtNum } from './parts';
import { buildSmsPreview, calculateSmsMetrics } from '@/lib/step10Modules';

function makeIdempotencyKey() {
    return `camp-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
}

export default function Sms({
    balance = 0,
    rate = 0,
    channel_mode = 'own',
    platform_rate_configured = false,
    wallet_summary = null,
    success_rate = null,
    audiences = [],
    selected_audience = '',
    dnd_count = 0,
    opt_outs = [],
    templates = [],
    coupons = [],
    campaigns = [],
}) {
    const isPlatformMode = channel_mode === 'platform';
    const defaultAudKey = selected_audience && audiences.some((a) => a.key === selected_audience)
        ? selected_audience
        : (audiences.find((a) => a.key === 'dormant_60d')?.key || audiences[0]?.key || '');

    const [audKey, setAudKey] = useState(defaultAudKey);
    const [message, setMessage] = useState('');
    const [coupon, setCoupon] = useState('');
    const [controlEnabled, setControlEnabled] = useState(false);
    const [controlPct, setControlPct] = useState(10);
    const [sentNotice, setSentNotice] = useState('');
    const [idemKey, setIdemKey] = useState(() => makeIdempotencyKey());
    const [sending, setSending] = useState(false);

    const [suggestions, setSuggestions] = useState([]);
    const [suggestBusy, setSuggestBusy] = useState(false);
    const [suggestGoal, setSuggestGoal] = useState('promo');
    const [suggestProduct, setSuggestProduct] = useState('');

    const [blockModal, setBlockModal] = useState(false);
    const [blockPhone, setBlockPhone] = useState('');
    const [blockReason, setBlockReason] = useState('');

    const aud = audiences.find((a) => a.key === audKey) || { count: 0, sendable: 0, label: '' };
    const selectedCoupon = coupons.find((c) => c.code === coupon) || null;
    const preview = useMemo(
        () => buildSmsPreview(message, coupon, selectedCoupon?.discount_label || ''),
        [message, coupon, selectedCoupon],
    );
    const metrics = useMemo(
        () => calculateSmsMetrics(preview, isPlatformMode ? rate : 0, aud.sendable, isPlatformMode ? balance : Number.MAX_SAFE_INTEGER),
        [preview, rate, isPlatformMode, aud.sendable, balance],
    );

    const pickTemplate = (id) => {
        const tpl = templates.find((x) => String(x.id) === String(id));
        if (tpl) {
            setMessage(tpl.body);
            setIdemKey(makeIdempotencyKey());
        }
    };

    const runSuggestCopy = async () => {
        setSuggestBusy(true);
        const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
        try {
            const res = await fetch('/marketing/sms/suggest-copy', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': token,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({
                    goal: suggestGoal,
                    product_name: suggestProduct,
                    coupon_code: coupon || '',
                }),
            });
            const json = await res.json();
            setSuggestions(json.options || []);
        } finally {
            setSuggestBusy(false);
        }
    };

    const loadFestivalDrafts = () => {
        router.post('/marketing/sms/festival-drafts', {}, { preserveScroll: true });
    };

    const addBlock = (e) => {
        e.preventDefault();
        if (!blockPhone.trim()) return;
        router.post('/marketing/opt-out', { phone: blockPhone, reason: blockReason }, {
            preserveScroll: true,
            onSuccess: () => { setBlockPhone(''); setBlockReason(''); },
        });
    };

    const removeBlock = async (id) => {
        if (await confirmDialog('এই নম্বরটি আবার SMS পাওয়ার তালিকায় ফেরাবেন?')) {
            router.delete(`/marketing/opt-out/${id}`, { preserveScroll: true });
        }
    };

    const cannotSendPlatform = isPlatformMode && !platform_rate_configured;
    const walletInsufficient = isPlatformMode && metrics.insufficientBalance;

    const send = () => {
        if (sending || cannotSendPlatform || walletInsufficient) return;
        setSending(true);
        router.post(
            '/marketing/sms/send',
            {
                audience_key: audKey,
                message,
                coupon: coupon || null,
                idempotency_key: idemKey,
                control_enabled: controlEnabled,
                control_pct: Number(controlPct) || 10,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSentNotice(`${fmtNum(aud.sendable)} জনের কাছে SMS পাঠানোর জন্য জমা হয়েছে।`);
                    setIdemKey(makeIdempotencyKey());
                },
                onFinish: () => setSending(false),
            },
        );
    };

    const campaignAction = (id, action) => {
        router.post(`/marketing/campaigns/${id}/${action}`, {}, { preserveScroll: true });
    };

    const fillPct = Math.min(100, Math.round((metrics.chars / Math.max(1, metrics.currentPartLimit)) * 100));

    const statusBadge = (c) => {
        if (c.status === 'draft') return <span className="hrm-chip grey">ড্রাফট</span>;
        if (c.status === 'queued') return <span className="hrm-chip blue">অপেক্ষায়</span>;
        if (c.status === 'sending') return <span className="hrm-chip amber">যাচ্ছে</span>;
        if (c.status === 'paused') return <span className="hrm-chip amber">থামানো</span>;
        if (c.status === 'cancelled') return <span className="hrm-chip grey">বাতিল</span>;
        if (c.status === 'not_sent' || c.recipients === 0) return <span className="hrm-chip grey">যায়নি</span>;
        return <Verdict profit={c.profit} />;
    };

    return (
        <AppLayout title="SMS পাঠান">
            <Head title="মার্কেটিং - SMS পাঠান" />
            <div className="sn-page mkt-page">
                <div className="sn-page-head">
                    <div>
                        <h1 className="sn-page-title">SMS পাঠান</h1>
                        <p className="sn-page-sub">
                            সহজ ৩টি ধাপে কাস্টমারদের SMS পাঠান। পাঠানোর পর কে কিনল আর কে কিনল না, সব রিপোর্টে অটোমেটিক দেখাবে।
                        </p>
                    </div>
                    <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                        <Link href="/marketing/coupons" className="sn-btn sn-btn-ghost">
                            <Tag size={14} /> কুপন ({coupons.length})
                        </Link>
                        <button type="button" className="sn-btn sn-btn-ghost" onClick={() => setBlockModal(true)}>
                            <ShieldBan size={14} /> যাদের SMS যাবে না ({fmtNum(dnd_count)})
                        </button>
                        <ModuleSettingsShortcut href="/settings?group=api&tab=sms" label="SMS সেটিংস" />
                    </div>
                </div>

                <MarketingStudioNav active="campaigns" />

                <div className="mkt-gateway-banner">
                    <ShieldCheck size={16} strokeWidth={2} />
                    <span>
                        {isPlatformMode ? (
                            <>
                                <b>Scalenow SMS চালু আছে</b>{' - '}
                                {platform_rate_configured
                                    ? `প্রতি SMS পার্ট ৳${Number(rate || 0).toFixed(2)} আপনার ওয়ালেট থেকে কাটবে। না পৌঁছালে টাকা ফেরত পাবেন।`
                                    : 'Admin এখনো দাম বসাননি। SMS সেটিংসে গিয়ে নিজের প্রোভাইডার ব্যবহার করুন।'}
                            </>
                        ) : (
                            <>
                                <b>নিজের SMS প্রোভাইডার চালু আছে</b>{' - '}
                                SMS-এর খরচ সরাসরি আপনার নিজের অ্যাকাউন্ট থেকে যাবে। এখানে ওয়ালেট থেকে কিছু কাটা হবে না।
                            </>
                        )}
                    </span>
                </div>

                <div className="mkt-kpi-grid">
                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">SMS ব্যালেন্স</span>
                            <span className="hrm-kpi-ic violet"><Wallet size={16} /></span>
                        </div>
                        <div className="hrm-kpi-val sn-mono">{fmt(balance)}</div>
                        <div className="hrm-kpi-sub">
                            {isPlatformMode && Number(wallet_summary?.active_reserve_paisa || 0) > 0
                                ? `আটকানো আছে: ${fmt(Number(wallet_summary.active_reserve_paisa) / 100)}`
                                : (isPlatformMode ? 'ব্যবহারের জন্য প্রস্তুত' : 'নিজের প্রোভাইডারে হাত দেয় না')}
                        </div>
                    </div>

                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">প্রতি পার্ট খরচ</span>
                            <span className="hrm-kpi-ic blue"><MessageSquareText size={16} /></span>
                        </div>
                        <div className="hrm-kpi-val sn-mono">
                            {isPlatformMode
                                ? (platform_rate_configured ? `৳${Number(rate || 0).toFixed(2)}` : 'সেট হয়নি')
                                : 'নিজের বিল'}
                        </div>
                        <div className="hrm-kpi-sub">{isPlatformMode ? 'Admin নির্ধারিত' : 'আপনার গেটওয়ে রেট'}</div>
                    </div>

                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">গত মাসে সফল SMS</span>
                            <span className="hrm-kpi-ic green"><CheckCircle2 size={16} /></span>
                        </div>
                        <div className="hrm-kpi-val green sn-mono">
                            {success_rate === null ? '-' : `${success_rate}%`}
                        </div>
                        <div className="hrm-kpi-sub">গত ৩০ দিনের হিসাব</div>
                    </div>
                </div>

                {sentNotice && <div className="hrm-inline-ok">{sentNotice}</div>}

                {/* Step 1: Audience */}
                <div className="sn-card mkt-step-card">
                    <div className="mkt-step-head">
                        <span className="mkt-step-num sn-mono">১</span>
                        <div>
                            <h4>কাকে পাঠাবেন?</h4>
                            <p>
                                যাদের SMS যাবে না তালিকার {fmtNum(dnd_count)} জনকে অটোমেটিক বাদ দেওয়া হবে।
                            </p>
                        </div>
                    </div>
                    <div className="mkt-aud-grid">
                        {audiences.map((a) => {
                            const sel = a.key === audKey;
                            return (
                                <button
                                    key={a.key}
                                    type="button"
                                    className={`mkt-aud-btn${sel ? ' sel' : ''}`}
                                    onClick={() => {
                                        setAudKey(a.key);
                                        setIdemKey(makeIdempotencyKey());
                                    }}
                                >
                                    <span className="mkt-aud-lbl">{a.label}</span>
                                    <span className="mkt-aud-cnt sn-mono">
                                        {fmtNum(a.sendable)} জনকে পাঠানো যাবে
                                        {a.sendable !== a.count ? ` (মোট ${fmtNum(a.count)})` : ''}
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                </div>

                {/* Step 2: Message */}
                <div className="sn-card mkt-step-card">
                    <div className="mkt-step-head">
                        <span className="mkt-step-num sn-mono">২</span>
                        <div>
                            <h4>কী লিখবেন?</h4>
                            <p>বাংলায় ৭০ অক্ষরে ১টি SMS (এরপর ৬৭ অক্ষর প্রতি পার্ট)। ইংরেজিতে ১৪৫ অক্ষরে ১টি SMS।</p>
                        </div>
                    </div>

                    <div className="mkt-composer-grid">
                        <div className="mkt-composer-left">
                            <div className="hrm-fld">
                                <label>রেডি লেখা বাছুন (অথবা নিচে নিজে লিখুন)</label>
                                <select className="sn-input" defaultValue="" onChange={(e) => pickTemplate(e.target.value)}>
                                    <option value="">রেডি টেমপ্লেট বাছুন...</option>
                                    {templates.map((tpl) => (
                                        <option key={tpl.id} value={tpl.id}>{tpl.name}</option>
                                    ))}
                                </select>
                            </div>

                            <div className="hrm-fld" style={{ marginTop: 12 }}>
                                <label>SMS মেসেজ</label>
                                <textarea
                                    className="sn-input hrm-textarea"
                                    rows={4}
                                    value={message}
                                    onChange={(e) => {
                                        setMessage(e.target.value);
                                        setIdemKey(makeIdempotencyKey());
                                    }}
                                    placeholder="এখানে লিখুন। কাস্টমারের নাম বসাতে {name} লিখুন।"
                                />
                            </div>

                            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center', marginTop: 10 }}>
                                <select className="sn-input" style={{ maxWidth: 145 }} value={suggestGoal} onChange={(e) => setSuggestGoal(e.target.value)}>
                                    <option value="promo">অফার</option>
                                    <option value="new_arrival">নতুন পণ্য</option>
                                    <option value="winback">পুরনো কাস্টমার</option>
                                    <option value="reminder">রিমাইন্ডার</option>
                                </select>
                                <input className="sn-input" style={{ maxWidth: 185 }} value={suggestProduct} onChange={(e) => setSuggestProduct(e.target.value)} placeholder="পণ্যের নাম (ঐচ্ছিক)" />
                                <button type="button" className="sn-btn sn-btn-ghost" disabled={suggestBusy} onClick={runSuggestCopy}>
                                    <Sparkles size={14} /> {suggestBusy ? 'তৈরি হচ্ছে...' : 'লেখা সাজেস্ট করুন'}
                                </button>
                                <button type="button" className="sn-btn sn-btn-ghost" onClick={loadFestivalDrafts}>
                                    উৎসবের ড্রাফট
                                </button>
                            </div>

                            {suggestions.length > 0 && (
                                <div style={{ display: 'grid', gap: 6, marginTop: 8 }}>
                                    {suggestions.map((opt, idx) => (
                                        <button
                                            key={idx}
                                            type="button"
                                            className="sn-card"
                                            style={{ padding: '8px 12px', textAlign: 'left', cursor: 'pointer', fontSize: 13, display: 'flex', justifyContent: 'space-between', gap: 8, alignItems: 'center' }}
                                            onClick={() => { setMessage(opt.text); setIdemKey(makeIdempotencyKey()); }}
                                        >
                                            <span>{opt.text}</span>
                                            <span className="hrm-chip grey sn-mono">{opt.parts} পার্ট</span>
                                        </button>
                                    ))}
                                </div>
                            )}

                            <div className={`mkt-meter-box${metrics.isUnicode ? ' unicode' : ''}`} style={{ marginTop: 12 }}>
                                <div className="mkt-meter-top">
                                    <span className={`hrm-chip ${metrics.isUnicode ? 'amber' : 'blue'}`}>
                                        {metrics.isUnicode ? 'বাংলা (৭০/৬৭ অক্ষর)' : 'ইংরেজি (১৪৫ অক্ষর)'}
                                    </span>
                                    <span className="sn-mono mkt-meter-counts">
                                        <b>{metrics.chars} অক্ষর · {metrics.parts} পার্ট</b> · এই পার্টে বাকি {metrics.remainingInPart}
                                    </span>
                                </div>
                                <div className="mkt-meter-bar">
                                    <i
                                        style={{
                                            width: `${fillPct}%`,
                                            background: metrics.parts > 2 ? 'var(--bad)' : metrics.parts > 1 ? 'var(--warn)' : 'var(--ok)',
                                        }}
                                    />
                                </div>
                                {metrics.isUnicode && metrics.parts > 1 && (
                                    <div className="mkt-meter-note">
                                        <Info size={13} strokeWidth={2} />
                                        <span>৭০ অক্ষরের বেশি হওয়ায় প্রতি কাস্টমারের জন্য {metrics.parts} পার্ট খরচ হবে। খরচ কমাতে ছোট করে লিখুন।</span>
                                    </div>
                                )}
                            </div>

                            <div className="mkt-coupon-row">
                                <label className="mkt-coupon-lbl">
                                    <Tag size={14} /> কুপন যোগ করুন:
                                </label>
                                <select
                                    className="sn-input"
                                    style={{ maxWidth: 230 }}
                                    value={coupon}
                                    onChange={(e) => {
                                        setCoupon(e.target.value);
                                        setIdemKey(makeIdempotencyKey());
                                    }}
                                >
                                    <option value="">কুপন ছাড়াই</option>
                                    {coupons.map((cp) => (
                                        <option key={cp.id} value={cp.code}>
                                            {cp.code} - {cp.discount_label}
                                        </option>
                                    ))}
                                </select>
                                <Link href="/marketing/coupons" style={{ fontSize: 12.5, color: '#411550', marginLeft: 6, fontWeight: 600 }}>
                                    কুপন তৈরি / দেখুন
                                </Link>
                            </div>

                            <details style={{ marginTop: 10, fontSize: 13 }}>
                                <summary style={{ cursor: 'pointer', color: '#411550', fontWeight: 600 }}>উন্নত অপশন</summary>
                                <div style={{ marginTop: 8, padding: '10px 12px', borderRadius: 10, background: '#F9F7FB', border: '1px solid #E8E1EE' }}>
                                    <label style={{ display: 'inline-flex', alignItems: 'center', gap: 8, cursor: 'pointer' }}>
                                        <input
                                            type="checkbox"
                                            checked={controlEnabled}
                                            onChange={(e) => setControlEnabled(e.target.checked)}
                                        />
                                        <span><b>তুলনা গ্রুপ রাখুন (ঐচ্ছিক)</b> - কয়েকজনকে SMS না পাঠিয়ে দেখবেন আসলেই SMS-এ বিক্রি বাড়ছে কিনা</span>
                                    </label>
                                    {controlEnabled && (
                                        <div style={{ marginTop: 8, display: 'inline-flex', alignItems: 'center', gap: 6 }}>
                                            <span>বাদ রাখুন:</span>
                                            <input
                                                type="number"
                                                className="sn-input sn-mono"
                                                min="5"
                                                max="30"
                                                style={{ width: 68 }}
                                                value={controlPct}
                                                onChange={(e) => setControlPct(e.target.value)}
                                            />
                                            <span>%</span>
                                        </div>
                                    )}
                                </div>
                            </details>
                        </div>

                        <div className="mkt-phone-wrap">
                            <div className="mkt-phone-frame">
                                <div className="mkt-phone-bar">
                                    <Smartphone size={13} />
                                    <span>কাস্টমারের ফোনে যেমন দেখাবে</span>
                                </div>
                                <div className="mkt-phone-body">
                                    <div className="mkt-sms-bubble">
                                        {preview || 'এখানে লিখলেই দেখাবে কেমন লাগবে...'}
                                    </div>
                                    <div className="mkt-phone-meta sn-mono">
                                        {metrics.isUnicode ? 'বাংলা' : 'ইংরেজি'} · {metrics.chars}/{metrics.currentPartLimit} · {metrics.parts} পার্ট
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                {/* Step 3: Cost & Launch */}
                <div className="sn-card mkt-step-card">
                    <div className="mkt-step-head">
                        <span className="mkt-step-num sn-mono">৩</span>
                        <div>
                            <h4>খরচ দেখে পাঠান</h4>
                            <p>সব হিসাব পরিষ্কার দেখে তারপর বাটনে চাপ দিন।</p>
                        </div>
                    </div>

                    <div className="mkt-cost-row">
                        <div className="mkt-cost-item">
                            <span>পাঠানো হবে</span>
                            <b className="sn-mono">{fmtNum(aud.sendable)} জন</b>
                        </div>
                        <div className="mkt-cost-item">
                            <span>প্রতি জনে</span>
                            <b className="sn-mono">
                                {isPlatformMode ? `${metrics.parts} পার্ট (${fmt(metrics.costPerRecipient)})` : `${metrics.parts} পার্ট`}
                            </b>
                        </div>
                        <div className="mkt-cost-item highlight">
                            <span>মোট</span>
                            <b className="sn-mono">
                                {isPlatformMode ? fmt(metrics.totalCost) : `${fmtNum(metrics.parts * aud.sendable)} পার্ট`}
                            </b>
                        </div>
                        {isPlatformMode && (
                            <div className="mkt-cost-item">
                                <span>পাঠানোর পর থাকবে</span>
                                <b className="sn-mono" style={{ color: walletInsufficient ? 'var(--bad)' : undefined }}>
                                    {fmt(metrics.balanceAfter)}
                                </b>
                            </div>
                        )}
                        <button
                            type="button"
                            className="sn-btn sn-btn-primary mkt-send-btn"
                            disabled={sending || !message.trim() || aud.sendable === 0 || cannotSendPlatform || walletInsufficient}
                            onClick={send}
                        >
                            <Send size={15} strokeWidth={2} /> {sending ? 'পাঠানো হচ্ছে...' : 'এখনই পাঠান'}
                        </button>
                    </div>

                    {cannotSendPlatform && (
                        <div className="hrm-policy-banner red" style={{ marginTop: 12 }}>
                            <AlertTriangle size={16} strokeWidth={2} />
                            <div>Admin এখনো দাম বসাননি। SMS সেটিংসে গিয়ে নিজের প্রোভাইডার চালু করুন।</div>
                        </div>
                    )}

                    {walletInsufficient && (
                        <div className="hrm-policy-banner red" style={{ marginTop: 12 }}>
                            <AlertTriangle size={16} strokeWidth={2} />
                            <div>
                                ব্যালেন্স কম আছে (আরও <b>{fmt(metrics.shortfall)}</b> লাগবে)। লেখা ছোট করুন অথবা কম কাস্টমার বাছুন।
                            </div>
                        </div>
                    )}
                </div>

                {/* Previous Campaigns */}
                <div className="sn-card cust-list-card">
                    <div className="hrm-payroll-head">
                        <div>
                            <h4>আগে পাঠানো SMS ও ফলাফল</h4>
                            <p>যেকোনো নামের ওপর ক্লিক করলেই দেখবেন কে কিনল, কে কিনল না।</p>
                        </div>
                    </div>

                    <div className="cust-tbl-desktop">
                        <table className="sn-table cust-table">
                            <thead>
                                <tr>
                                    <th>ক্যাম্পেইন</th>
                                    <th>কতজন পেয়েছে</th>
                                    <th className="num">খরচ</th>
                                    <th className="num">অর্ডার এসেছে</th>
                                    <th>অবস্থা</th>
                                </tr>
                            </thead>
                            <tbody>
                                {campaigns.map((c) => (
                                    <tr key={c.id}>
                                        <td>
                                            <Link href={`/marketing/campaigns/${c.id}`} style={{ fontWeight: 600, color: '#411550', textDecoration: 'none' }}>
                                                {c.name}
                                            </Link>
                                            <div className="hrm-person-sub sn-mono">{c.date} · {c.audience_label}</div>
                                        </td>
                                        <td>
                                            <div>{fmtNum(c.sent_count ?? c.recipients)} জন</div>
                                            {(c.failed_count > 0 || c.skipped_optout > 0 || c.skipped_cap > 0) && (
                                                <div className="hrm-person-sub sn-mono">
                                                    {c.failed_count > 0 ? `যায়নি: ${c.failed_count} · ` : ''}
                                                    {c.skipped_optout > 0 ? `ব্লক: ${c.skipped_optout} · ` : ''}
                                                    {c.skipped_cap > 0 ? `লিমিট: ${c.skipped_cap}` : ''}
                                                </div>
                                            )}
                                        </td>
                                        <td className="num sn-mono">{c.mode === 'platform' ? fmt(c.total_cost) : 'নিজের বিল'}</td>
                                        <td className="num sn-mono">
                                            <b>{fmtNum(c.orders)}</b> · {fmt(c.sales)}
                                        </td>
                                        <td>
                                            <div style={{ display: 'flex', alignItems: 'center', gap: 6, flexWrap: 'wrap' }}>
                                                {statusBadge(c)}
                                                <Link href={`/marketing/campaigns/${c.id}`} className="sn-btn sn-btn-ghost sn-btn-sm">
                                                    কে কিনল দেখুন
                                                </Link>
                                                {(c.status === 'queued' || c.status === 'sending') && (
                                                    <>
                                                        <button type="button" className="sn-btn sn-btn-ghost" title="থামান" onClick={() => campaignAction(c.id, 'pause')}>
                                                            <Pause size={13} />
                                                        </button>
                                                        <button type="button" className="sn-btn sn-btn-ghost" title="বাতিল" onClick={() => campaignAction(c.id, 'cancel')}>
                                                            <XCircle size={13} />
                                                        </button>
                                                    </>
                                                )}
                                                {c.status === 'paused' && (
                                                    <>
                                                        <button type="button" className="sn-btn sn-btn-ghost" title="আবার চালু করুন" onClick={() => campaignAction(c.id, 'resume')}>
                                                            <Play size={13} />
                                                        </button>
                                                        <button type="button" className="sn-btn sn-btn-ghost" title="বাতিল" onClick={() => campaignAction(c.id, 'cancel')}>
                                                            <XCircle size={13} />
                                                        </button>
                                                    </>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                                {campaigns.length === 0 && (
                                    <tr>
                                        <td colSpan={5} className="hrm-empty-cell">এখনো কোনো ক্যাম্পেইন পাঠানো হয়নি।</td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>

                    <div className="cust-mob-list">
                        {campaigns.map((c) => (
                            <div key={c.id} className="cust-mob-card">
                                <div className="cust-mob-top">
                                    <div>
                                        <Link href={`/marketing/campaigns/${c.id}`} style={{ fontWeight: 700, color: '#411550', textDecoration: 'none' }}>
                                            {c.name}
                                        </Link>
                                        <div className="hrm-person-sub sn-mono">{c.date} · {fmtNum(c.sent_count ?? c.recipients)} জন</div>
                                    </div>
                                    <b className="sn-mono">{c.mode === 'platform' ? fmt(c.total_cost) : 'নিজের বিল'}</b>
                                </div>
                                <div className="cust-mob-foot">
                                    <span className="sn-mono">{fmtNum(c.orders)} অর্ডার · {fmt(c.sales)}</span>
                                    <Link href={`/marketing/campaigns/${c.id}`} className="sn-btn sn-btn-ghost sn-btn-sm">কে কিনল</Link>
                                </div>
                            </div>
                        ))}
                    </div>
                </div>
            </div>

            {blockModal && (
                <div className="hrm-modal-overlay" role="presentation" onClick={() => setBlockModal(false)}>
                    <div className="cust-modal" role="dialog" aria-modal="true" style={{ maxWidth: 540 }} onClick={(e) => e.stopPropagation()}>
                        <div className="cust-modal-head">
                            <h3>যাদের SMS যাবে না (ব্লক লিস্ট)</h3>
                            <button type="button" className="sn-btn sn-btn-sm" onClick={() => setBlockModal(false)}><X size={15} /></button>
                        </div>
                        <div className="cust-modal-form">
                            <p className="hrm-muted" style={{ fontSize: 13, marginTop: 0 }}>
                                যে কাস্টমার অফার SMS নিতে চান না, তার নম্বর এখানে যোগ করে রাখুন। কোনো ক্যাম্পেইন SMS তার কাছে যাবে না।
                            </p>
                            <form style={{ display: 'flex', gap: 8, flexWrap: 'wrap', marginBottom: 14 }} onSubmit={addBlock}>
                                <input
                                    className="sn-input"
                                    style={{ maxWidth: 180 }}
                                    value={blockPhone}
                                    onChange={(e) => setBlockPhone(e.target.value)}
                                    placeholder="01... বা 8801..."
                                    required
                                />
                                <input
                                    className="sn-input"
                                    style={{ flex: 1, minWidth: 140 }}
                                    value={blockReason}
                                    onChange={(e) => setBlockReason(e.target.value)}
                                    placeholder="কারণ (ঐচ্ছিক)"
                                />
                                <button type="submit" className="sn-btn sn-btn-primary">
                                    <UserPlus size={14} /> যোগ করুন
                                </button>
                            </form>

                            <div style={{ maxHeight: 280, overflowY: 'auto', display: 'grid', gap: 6 }}>
                                {opt_outs.map((o) => (
                                    <div key={o.id} style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', padding: '8px 10px', borderRadius: 8, border: '1px solid #E5E7EB' }}>
                                        <div>
                                            <div className="sn-mono" style={{ fontWeight: 600 }}>{o.phone}</div>
                                            {o.reason && <div className="hrm-muted" style={{ fontSize: 12 }}>{o.reason}</div>}
                                        </div>
                                        <button type="button" className="sn-btn sn-btn-ghost sn-btn-sm" onClick={() => removeBlock(o.id)}>
                                            <Trash2 size={14} /> সরান
                                        </button>
                                    </div>
                                ))}
                                {opt_outs.length === 0 && (
                                    <div className="hrm-muted" style={{ fontSize: 13, textAlign: 'center', padding: 16 }}>
                                        এখনো কোনো নম্বর ব্লক করা নেই।
                                    </div>
                                )}
                            </div>
                        </div>
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
