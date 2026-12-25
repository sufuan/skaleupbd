import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Search, ShieldBan, Trash2, UserPlus } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import MarketingStudioNav from '@/Components/MarketingStudioNav';
import { confirmDialog } from '@/lib/confirm';
import { fmt, fmtNum } from './parts';
import { t } from '@/lib/i18n';

const SEGMENTS = [
    ['all', 'All Customers'],
    ['bought_30d', 'Bought 30d'],
    ['vip', 'VIP'],
    ['repeat', 'Repeat Buyers'],
    ['dormant_60d', 'Dormant 60d+'],
    ['outside_dhaka', 'Outside Dhaka'],
    ['returned_before', 'Returned Before'],
    ['opted_out', 'Opted Out (DND)'],
];

export default function Customers({
    segment = 'all',
    q = '',
    counts = {},
    customers = [],
    opt_outs = [],
}) {
    const [search, setSearch] = useState(q);
    const [dndPhone, setDndPhone] = useState('');
    const [dndReason, setDndReason] = useState('');

    const applyFilter = (nextSeg = segment, nextQ = search) => {
        router.get('/marketing/customers', { segment: nextSeg, q: nextQ || undefined }, { preserveScroll: true });
    };

    const addOptOut = (e) => {
        e.preventDefault();
        if (!dndPhone.trim()) return;
        router.post('/marketing/opt-out', { phone: dndPhone, reason: dndReason }, {
            preserveScroll: true,
            onSuccess: () => { setDndPhone(''); setDndReason(''); },
        });
    };

    const removeOptOut = async (id) => {
        if (await confirmDialog(t('Remove this number from Do Not Send list?'))) {
            router.delete(`/marketing/opt-out/${id}`, { preserveScroll: true });
        }
    };

    const quickOptOut = (phone) => {
        router.post('/marketing/opt-out', { phone, reason: 'Blocked from segment view' }, { preserveScroll: true });
    };

    return (
        <AppLayout title={t('Marketing Customers')}>
            <Head title={t('Marketing - Customers & Opt-outs')} />
            <div className="sn-page mkt-page">
                <div className="sn-page-head">
                    <div>
                        <h1 className="sn-page-title">{t('Customers & Segments')}</h1>
                        <p className="sn-page-sub">
                            {t('Browse ready segments in canonical 880 format and manage Do Not Send opt-outs.')}
                        </p>
                    </div>
                </div>

                <MarketingStudioNav active="customers" />

                <div className="hrm-tabs" style={{ flexWrap: 'wrap', marginBottom: 14 }}>
                    {SEGMENTS.map(([key, label]) => (
                        <button
                            key={key}
                            type="button"
                            className={`hrm-tab${segment === key ? ' act' : ''}`}
                            onClick={() => applyFilter(key, search)}
                        >
                            {t(label)}
                            <span className="hrm-tab-count sn-mono">{fmtNum(counts[key] ?? 0)}</span>
                        </button>
                    ))}
                </div>

                {/* Opt-out add bar */}
                <form className="sn-card" style={{ padding: 14, marginBottom: 14, display: 'flex', gap: 10, flexWrap: 'wrap', alignItems: 'center' }} onSubmit={addOptOut}>
                    <ShieldBan size={16} style={{ color: '#B91C1C' }} />
                    <input
                        className="sn-input"
                        style={{ maxWidth: 210 }}
                        value={dndPhone}
                        onChange={(e) => setDndPhone(e.target.value)}
                        placeholder="01... or 8801..."
                    />
                    <input
                        className="sn-input"
                        style={{ flex: 1, minWidth: 160 }}
                        value={dndReason}
                        onChange={(e) => setDndReason(e.target.value)}
                        placeholder={t('Reason (optional)')}
                    />
                    <button type="submit" className="sn-btn sn-btn-primary">
                        <UserPlus size={14} /> {t('Add Opt-out')}
                    </button>
                </form>

                {segment === 'opted_out' ? (
                    <div className="sn-card cust-list-card">
                        <div className="cust-tbl-desktop">
                            <table className="sn-table cust-table">
                                <thead>
                                    <tr>
                                        <th>{t('Phone (880)')}</th>
                                        <th>{t('Reason')}</th>
                                        <th>{t('Added')}</th>
                                        <th>{t('Action')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {opt_outs.map((o) => (
                                        <tr key={o.id}>
                                            <td className="sn-mono" style={{ fontWeight: 600 }}>{o.phone}</td>
                                            <td>{o.reason || '-'}</td>
                                            <td className="sn-mono">{o.created_at}</td>
                                            <td>
                                                <button type="button" className="sn-btn sn-btn-ghost" onClick={() => removeOptOut(o.id)}>
                                                    <Trash2 size={14} /> {t('Remove')}
                                                </button>
                                            </td>
                                        </tr>
                                    ))}
                                    {opt_outs.length === 0 && (
                                        <tr><td colSpan={4} className="hrm-empty-cell">{t('No numbers on the Do Not Send list.')}</td></tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>
                ) : (
                    <div className="sn-card cust-list-card">
                        <div className="hrm-payroll-head" style={{ gap: 10, flexWrap: 'wrap' }}>
                            <div style={{ display: 'flex', gap: 8, alignItems: 'center', flex: 1, minWidth: 220 }}>
                                <Search size={15} className="hrm-muted" />
                                <input
                                    className="sn-input"
                                    style={{ maxWidth: 320 }}
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    onKeyDown={(e) => e.key === 'Enter' && applyFilter(segment, search)}
                                    placeholder={t('Search name, phone (01/880) or district')}
                                />
                                <button type="button" className="sn-btn sn-btn-ghost" onClick={() => applyFilter(segment, search)}>
                                    {t('Filter')}
                                </button>
                            </div>
                        </div>

                        <div className="cust-tbl-desktop">
                            <table className="sn-table cust-table">
                                <thead>
                                    <tr>
                                        <th>{t('Customer')}</th>
                                        <th>{t('Phone (880)')}</th>
                                        <th className="num">{t('Delivered')}</th>
                                        <th className="num">{t('Spent')}</th>
                                        <th className="num">{t('Points')}</th>
                                        <th>{t('Marketing')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {customers.map((c) => (
                                        <tr key={c.id}>
                                            <td>
                                                <Link href={`/customers/${c.id}`} style={{ fontWeight: 600, color: '#411550', textDecoration: 'none' }}>
                                                    {c.name}
                                                </Link>
                                                {c.district && <div className="hrm-person-sub">{c.district}</div>}
                                            </td>
                                            <td className="sn-mono">{c.phone}</td>
                                            <td className="num sn-mono">{fmtNum(c.delivered_orders)}</td>
                                            <td className="num sn-mono">{fmt(c.total_spent)}</td>
                                            <td className="num sn-mono">{fmtNum(c.loyalty_points)}</td>
                                            <td>
                                                {c.is_opt_out ? (
                                                    <button type="button" className="hrm-chip red" style={{ border: 0, cursor: 'pointer' }} onClick={() => removeOptOut(c.opt_out_id)}>
                                                        {t('Opted out')} ×
                                                    </button>
                                                ) : (
                                                    <button type="button" className="sn-btn sn-btn-ghost" onClick={() => quickOptOut(c.phone)}>
                                                        {t('Opt-out')}
                                                    </button>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                    {customers.length === 0 && (
                                        <tr><td colSpan={6} className="hrm-empty-cell">{t('No customers in this segment.')}</td></tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
