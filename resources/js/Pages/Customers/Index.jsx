import { useMemo, useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    Award,
    Ban,
    CheckCircle2,
    Plus,
    Repeat,
    Search,
    ShoppingBag,
    Users,
    Wallet,
    X,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { tk } from '@/lib/money';
import {
    classifyCustomer,
    filterCustomersList,
    getAvatarTone,
    getInitials,
    isValidBdPhone,
} from '@/lib/step10Modules';

function CustomerBadge({ customer }) {
    const kind = classifyCustomer(customer);
    if (kind === 'blocked') {
        return <span className="cust-chip red"><Ban size={11} strokeWidth={2.2} /> {t('Blocked')}</span>;
    }
    if (kind === 'risky') {
        return <span className="cust-chip amber"><AlertTriangle size={11} strokeWidth={2.2} /> {t('Risky')}</span>;
    }
    if (kind === 'repeat') {
        return <span className="cust-chip green"><Repeat size={11} strokeWidth={2.2} /> {t('Repeat')}</span>;
    }
    return null;
}

function SuccessMeter({ rate }) {
    if (rate === null || rate === undefined) {
        return <span className="cust-muted">—</span>;
    }
    const n = Number(rate);
    const tone = n >= 80 ? 'ok' : n >= 55 ? 'warn' : 'bad';
    return (
        <div className="cust-rate">
            <span className="cust-rate-track">
                <i className={tone} style={{ width: `${Math.min(100, Math.max(4, n))}%` }} />
            </span>
            <b className={`sn-mono cust-rate-val ${tone}`}>{n}%</b>
        </div>
    );
}

export default function CustomersIndex({ customers = [], stats = {}, q = '' }) {
    const [search, setSearch] = useState(q || '');
    const [segment, setSegment] = useState('all');
    const [addOpen, setAddOpen] = useState(false);
    const form = useForm({ name: '', phone: '', address: '', district: '' });

    const counts = useMemo(() => {
        const res = { all: customers.length, repeat: 0, risky: 0, blocked: 0 };
        for (const c of customers) {
            const k = classifyCustomer(c);
            if (k === 'repeat') res.repeat += 1;
            else if (k === 'risky') res.risky += 1;
            if (c.blacklisted) res.blocked += 1;
        }
        return res;
    }, [customers]);

    const visible = useMemo(
        () => filterCustomersList(customers, { segment, query: search }),
        [customers, segment, search],
    );

    const submitSearch = (e) => {
        e.preventDefault();
        router.get('/customers', { q: search }, { preserveState: true });
    };

    const add = (e) => {
        e.preventDefault();
        form.post('/customers', {
            onSuccess: () => {
                setAddOpen(false);
                form.reset();
            },
        });
    };

    const phoneLooksInvalid = form.data.phone.trim().length >= 5 && !isValidBdPhone(form.data.phone);

    return (
        <AppLayout title={t('Customer List')}>
            <Head title={t('Customer List')} />
            <div className="sn-page cust-page">
                <div className="sn-page-head">
                    <div>
                        <h1 className="sn-page-title">{t('Customers')}</h1>
                        <p className="sn-page-sub">
                            {t('Every buyer who ordered from your shop. Click any customer to open their full details report, loyalty points, channels, and order history.')}
                        </p>
                    </div>
                    <div className="cust-head-actions">
                        <button type="button" className="sn-btn sn-btn-primary" onClick={() => setAddOpen(true)}>
                            <Plus size={15} strokeWidth={2.2} /> {t('Add Customer')}
                        </button>
                    </div>
                </div>

                <div className="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-4">
                    <div className="sn-card cust-kpi">
                        <div className="cust-kpi-top">
                            <span className="cust-kpi-lbl">{t('TOTAL CUSTOMERS')}</span>
                            <span className="cust-kpi-ic violet"><Users size={16} /></span>
                        </div>
                        <div className="cust-kpi-val sn-mono">{Number(stats.total || 0).toLocaleString('en-IN')}</div>
                        <div className="cust-kpi-sub">{t('Active shop buyers')}</div>
                    </div>

                    <div className="sn-card cust-kpi">
                        <div className="cust-kpi-top">
                            <span className="cust-kpi-lbl">{t('AVERAGE ORDER VALUE')}</span>
                            <span className="cust-kpi-ic teal"><ShoppingBag size={16} /></span>
                        </div>
                        <div className="cust-kpi-val sn-mono">{tk(stats.aov || 0)}</div>
                        <div className="cust-kpi-sub">{t('Delivered orders average')}</div>
                    </div>

                    <div className="sn-card cust-kpi">
                        <div className="cust-kpi-top">
                            <span className="cust-kpi-lbl">{t('CUSTOMER LIFETIME VALUE')}</span>
                            <span className="cust-kpi-ic green"><Wallet size={16} /></span>
                        </div>
                        <div className="cust-kpi-val sn-mono">{tk(stats.clv || 0)}</div>
                        <div className="cust-kpi-sub">{t('Average delivered spend')}</div>
                    </div>

                    <div className="sn-card cust-kpi">
                        <div className="cust-kpi-top">
                            <span className="cust-kpi-lbl">{t('LOYALTY POINTS')}</span>
                            <span className="cust-kpi-ic violet"><Award size={16} /></span>
                        </div>
                        <div className="cust-kpi-val sn-mono">{Number(stats.loyaltyPoints || 0).toLocaleString('en-IN')}</div>
                        <div className="cust-kpi-sub">{t('Total points across buyers')}</div>
                    </div>
                </div>

                <div className="sn-card cust-list-card">
                    <div className="cust-toolbar">
                        <div className="cust-seg-tabs" role="tablist" aria-label={t('Customer segments')}>
                            {[
                                ['all', 'All', counts.all],
                                ['repeat', 'Repeat', counts.repeat],
                                ['risky', 'Risky', counts.risky],
                                ['blocked', 'Blocked', counts.blocked],
                            ].map(([key, label, count]) => (
                                <button
                                    key={key}
                                    type="button"
                                    role="tab"
                                    aria-selected={segment === key}
                                    className={`cust-seg-tab${segment === key ? ' act' : ''}`}
                                    onClick={() => setSegment(key)}
                                >
                                    <span>{t(label)}</span>
                                    <b className="sn-mono">{count}</b>
                                </button>
                            ))}
                        </div>

                        <form className="cust-search-form" onSubmit={submitSearch}>
                            <Search size={15} className="cust-search-ic" />
                            <input
                                className="sn-input cust-search-inp"
                                placeholder={t('Search name or phone...')}
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                            />
                            {search && (
                                <button
                                    type="button"
                                    className="cust-search-clear"
                                    onClick={() => {
                                        setSearch('');
                                        router.get('/customers', { q: '' }, { preserveState: true });
                                    }}
                                    aria-label={t('Clear search')}
                                >
                                    <X size={14} />
                                </button>
                            )}
                        </form>
                    </div>

                    <div className="cust-tbl-desktop">
                        <table className="sn-table cust-table">
                            <thead>
                                <tr>
                                    <th>{t('Customer')}</th>
                                    <th>{t('Phone')}</th>
                                    <th className="num">{t('Orders')}</th>
                                    <th>{t('Success Rate')}</th>
                                    <th className="num">{t('Points')}</th>
                                    <th className="num">{t('Total Spent')}</th>
                                    <th>{t('Last Order')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {visible.map((c) => {
                                    const tone = getAvatarTone(c.name || c.phone);
                                    const returned = c.returned !== undefined ? c.returned : Math.max(0, (c.orders || 0) - (c.delivered || 0));
                                    return (
                                        <tr
                                            key={c.id}
                                            className="cust-row"
                                            onClick={() => router.get(`/customers/${c.id}`)}
                                        >
                                            <td>
                                                <div className="cust-person">
                                                    <span className={`cust-avatar hrm-av-${tone}`}>{getInitials(c.name)}</span>
                                                    <div className="cust-person-info">
                                                        <div className="cust-name-line">
                                                            <span className="cust-name">{c.name || '-'}</span>
                                                            <CustomerBadge customer={c} />
                                                        </div>
                                                        <div className="cust-addr">
                                                            {[c.address, c.district].filter(Boolean).join(', ') || '-'}
                                                        </div>
                                                    </div>
                                                </div>
                                            </td>
                                            <td className="sn-mono" dir="ltr">{c.phone880 || c.phone}</td>
                                            <td className="num">
                                                <div className="sn-mono" style={{ fontWeight: 600 }}>
                                                    {c.delivered} / {c.orders}
                                                </div>
                                                {returned > 0 && (
                                                    <div className="cust-ret-note">
                                                        {t(':count returned', { count: returned })}
                                                    </div>
                                                )}
                                            </td>
                                            <td><SuccessMeter rate={c.success_rate} /></td>
                                            <td className="num">
                                                <span className="inline-flex items-center gap-1 rounded-full bg-[#f4eef8] text-[#411550] px-2 py-0.5 text-[12px] font-semibold sn-mono">
                                                    <Award size={11} aria-hidden="true" />
                                                    {Number(c.loyalty_points || 0).toLocaleString('en-IN')}
                                                </span>
                                            </td>
                                            <td className="num sn-mono" style={{ fontWeight: 600 }}>{tk(c.spent)}</td>
                                            <td className="sn-mono cust-muted">{c.last_order || '-'}</td>
                                        </tr>
                                    );
                                })}
                                {visible.length === 0 && (
                                    <tr>
                                        <td colSpan={7}>
                                            <div className="cust-empty-inline">
                                                <Users size={24} strokeWidth={1.6} />
                                                <div>{t('No customers found')}</div>
                                            </div>
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>

                    <div className="cust-mob-list">
                        {visible.map((c) => {
                            const tone = getAvatarTone(c.name || c.phone);
                            const returned = c.returned !== undefined ? c.returned : Math.max(0, (c.orders || 0) - (c.delivered || 0));
                            return (
                                <div
                                    key={c.id}
                                    className="cust-mob-card"
                                    onClick={() => router.get(`/customers/${c.id}`)}
                                    role="button"
                                    tabIndex={0}
                                    onKeyDown={(e) => { if (e.key === 'Enter') router.get(`/customers/${c.id}`); }}
                                >
                                    <div className="cust-mob-top">
                                        <div className="cust-person">
                                            <span className={`cust-avatar hrm-av-${tone}`}>{getInitials(c.name)}</span>
                                            <div className="cust-person-info">
                                                <div className="cust-name-line">
                                                    <span className="cust-name">{c.name || '—'}</span>
                                                    <CustomerBadge customer={c} />
                                                </div>
                                                <div className="cust-addr sn-mono">{c.phone}</div>
                                            </div>
                                        </div>
                                        <b className="sn-mono">{tk(c.spent)}</b>
                                    </div>
                                    <div className="cust-mob-grid">
                                        <div>
                                            <span>{t('Delivered / Orders')}</span>
                                            <b className="sn-mono">{c.delivered} / {c.orders}{returned > 0 ? ` (${returned} ${t('ret.')})` : ''}</b>
                                        </div>
                                        <div>
                                            <span>{t('Success Rate')}</span>
                                            <b className="sn-mono">{c.success_rate === null ? '—' : `${c.success_rate}%`}</b>
                                        </div>
                                    </div>
                                    <div className="cust-mob-foot">
                                        <span>{[c.address, c.district].filter(Boolean).join(', ') || t('No address')}</span>
                                        <span className="sn-mono">{c.last_order || '—'}</span>
                                    </div>
                                </div>
                            );
                        })}
                        {visible.length === 0 && (
                            <div className="cust-empty-inline">
                                <Users size={24} strokeWidth={1.6} />
                                <div>{t('No customers found')}</div>
                            </div>
                        )}
                    </div>

                    <div className="cust-table-foot">
                        <span>{t('Total')} <b className="sn-mono">{visible.length}</b> {t('customers')}</span>
                        {segment !== 'all' && (
                            <button type="button" className="cust-link-btn" onClick={() => setSegment('all')}>
                                {t('Show all customers')}
                            </button>
                        )}
                    </div>
                </div>
            </div>

            {addOpen && (
                <div className="hrm-modal-overlay" role="presentation" onClick={() => setAddOpen(false)}>
                    <div
                        className="cust-modal"
                        role="dialog"
                        aria-modal="true"
                        aria-label={t('Add Customer')}
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="cust-modal-head">
                            <h3>{t('Add Customer')}</h3>
                            <button type="button" className="sn-btn sn-btn-sm" onClick={() => setAddOpen(false)} aria-label={t('Close')}>
                                <X size={15} />
                            </button>
                        </div>
                        <form onSubmit={add} className="cust-modal-form">
                            <div className="hrm-fld">
                                <label>{t('Name')}</label>
                                <input
                                    className="sn-input"
                                    value={form.data.name}
                                    onChange={(e) => form.setData('name', e.target.value)}
                                    placeholder={t('e.g. Farhana Akter')}
                                    required
                                />
                            </div>
                            <div className="hrm-fld">
                                <label>{t('Phone')}</label>
                                <input
                                    className="sn-input sn-mono"
                                    value={form.data.phone}
                                    onChange={(e) => form.setData('phone', e.target.value)}
                                    placeholder="88017XXXXXXXX / 017XXXXXXXX"
                                    required
                                />
                                {phoneLooksInvalid && (
                                    <span className="cust-field-warn">
                                        {t('Enter a valid BD mobile number (8801XXXXXXXXX or 01XXXXXXXXX).')}
                                    </span>
                                )}
                            </div>
                            <div className="hrm-fld">
                                <label>{t('Address')}</label>
                                <input
                                    className="sn-input"
                                    value={form.data.address}
                                    onChange={(e) => form.setData('address', e.target.value)}
                                    placeholder={t('House, road, area')}
                                />
                            </div>
                            <div className="hrm-fld">
                                <label>{t('District')}</label>
                                <input
                                    className="sn-input"
                                    value={form.data.district}
                                    onChange={(e) => form.setData('district', e.target.value)}
                                    placeholder={t('e.g. Dhaka, Chattogram')}
                                />
                            </div>
                            <div className="hrm-form-actions">
                                <button type="button" className="sn-btn" onClick={() => setAddOpen(false)}>
                                    {t('Cancel')}
                                </button>
                                <button
                                    className="sn-btn sn-btn-primary"
                                    type="submit"
                                    disabled={form.processing || !form.data.name.trim() || !form.data.phone.trim()}
                                >
                                    <CheckCircle2 size={15} /> {t('Save')}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
