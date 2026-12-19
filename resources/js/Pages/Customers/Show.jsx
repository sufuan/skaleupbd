import { useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowLeft,
    Ban,
    Calendar,
    Check,
    CheckCircle2,
    Copy,
    Phone,
    Repeat,
    Save,
    ShieldCheck,
    ShoppingBag,
    Trash2,
    Wallet,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { confirmDialog } from '@/lib/confirm';
import { t } from '@/lib/i18n';
import { tk } from '@/lib/money';
import { classifyCustomer, getAvatarTone, getInitials } from '@/lib/step10Modules';

function orderStatusTone(status) {
    const s = String(status || '').toLowerCase();
    if (s.includes('deliver')) return 'green';
    if (s.includes('return') || s.includes('cancel')) return 'red';
    if (s.includes('ship') || s.includes('confirm')) return 'blue';
    return 'amber';
}

export default function CustomerShow({ customer = {}, orders = [], ordersTotal = 0 }) {
    const [blacklisted, setBlacklisted] = useState(Boolean(customer.blacklisted));
    const [copied, setCopied] = useState(false);
    const [savedMsg, setSavedMsg] = useState('');

    const form = useForm({
        name: customer.name || '',
        address: customer.address || '',
        district: customer.district || '',
        area: customer.area || '',
        email: customer.email || '',
    });

    const save = (e) => {
        e.preventDefault();
        form.patch(`/customers/${customer.id}`, {
            preserveScroll: true,
            onSuccess: () => {
                setSavedMsg(t('Customer details saved.'));
                setTimeout(() => setSavedMsg(''), 2500);
            },
        });
    };

    const toggleBlacklist = () => {
        setBlacklisted((b) => !b);
        router.post(`/customers/${customer.id}/blacklist`, {}, { preserveScroll: true });
    };

    const copyPhone = () => {
        if (!customer.phone) return;
        try {
            navigator.clipboard?.writeText(String(customer.phone));
            setCopied(true);
            setTimeout(() => setCopied(false), 1800);
        } catch {}
    };

    const kind = classifyCustomer({ ...customer, blacklisted });
    const tone = getAvatarTone(customer.name || customer.phone);
    const returned = customer.returned !== undefined
        ? customer.returned
        : Math.max(0, (Number(customer.orders) || 0) - (Number(customer.delivered) || 0));

    return (
        <AppLayout title={customer.name || t('Customer')}>
            <Head title={customer.name || t('Customer')} />
            <div className="sn-page cust-page">
                <div className="cust-show-head">
                    <div className="cust-show-left">
                        <Link href="/customers" className="sn-btn sn-btn-sm">
                            <ArrowLeft size={14} strokeWidth={2} /> {t('Customer List')}
                        </Link>
                        <div className="cust-profile-id">
                            <span className={`cust-avatar lg hrm-av-${tone}`}>{getInitials(customer.name)}</span>
                            <div>
                                <div className="cust-name-line">
                                    <h1 className="sn-page-title" style={{ margin: 0 }}>{customer.name || '—'}</h1>
                                    {kind === 'blocked' && (
                                        <span className="cust-chip red"><Ban size={11} /> {t('Blocked')}</span>
                                    )}
                                    {kind === 'risky' && (
                                        <span className="cust-chip amber"><AlertTriangle size={11} /> {t('Risky')}</span>
                                    )}
                                    {kind === 'repeat' && (
                                        <span className="cust-chip green"><Repeat size={11} /> {t('Repeat')}</span>
                                    )}
                                </div>
                                <div className="cust-phone-bar">
                                    <span className="sn-mono">{customer.phone || '—'}</span>
                                    {customer.phone && (
                                        <>
                                            <a
                                                href={`tel:${String(customer.phone).replace(/[^\d+]/g, '')}`}
                                                className="cust-mini-act"
                                            >
                                                <Phone size={12} /> {t('Call')}
                                            </a>
                                            <button type="button" className="cust-mini-act" onClick={copyPhone}>
                                                {copied ? <Check size={12} /> : <Copy size={12} />}
                                                {copied ? t('Copied') : t('Copy')}
                                            </button>
                                        </>
                                    )}
                                </div>
                            </div>
                        </div>
                    </div>

                    <div className="cust-head-actions">
                        <button type="button" className="sn-btn" onClick={toggleBlacklist}>
                            {blacklisted ? <ShieldCheck size={15} /> : <Ban size={15} />}
                            {blacklisted ? t('Unblock') : t('Block customer')}
                        </button>
                        <button
                            type="button"
                            className="sn-btn hrm-btn-bad"
                            onClick={async () => {
                                if (await confirmDialog(t('Delete this customer?'))) {
                                    router.delete(`/customers/${customer.id}`);
                                }
                            }}
                        >
                            <Trash2 size={15} /> {t('Delete')}
                        </button>
                    </div>
                </div>

                {blacklisted && (
                    <div className="hrm-policy-banner red">
                        <Ban size={16} strokeWidth={2} />
                        <div>
                            <b>{t('Customer is blocked')}</b>
                            <div>{t('New orders from this phone number will be flagged in Order Review and Block List.')}</div>
                        </div>
                    </div>
                )}

                <div className="cust-kpi-grid four">
                    <div className="sn-card cust-kpi">
                        <div className="cust-kpi-top">
                            <span className="cust-kpi-lbl">{t('TOTAL ORDERS')}</span>
                            <span className="cust-kpi-ic violet"><ShoppingBag size={15} /></span>
                        </div>
                        <div className="cust-kpi-val sn-mono">{customer.orders || 0}</div>
                        <div className="cust-kpi-sub">
                            {returned > 0 ? t(':count returned', { count: returned }) : t('No returned parcels')}
                        </div>
                    </div>

                    <div className="sn-card cust-kpi">
                        <div className="cust-kpi-top">
                            <span className="cust-kpi-lbl">{t('DELIVERED')}</span>
                            <span className="cust-kpi-ic green"><CheckCircle2 size={15} /></span>
                        </div>
                        <div className="cust-kpi-val sn-mono">{customer.delivered || 0}</div>
                        <div className="cust-kpi-sub">
                            {customer.success_rate === null || customer.success_rate === undefined
                                ? t('No delivered history')
                                : `${customer.success_rate}% ${t('success')}`}
                        </div>
                    </div>

                    <div className="sn-card cust-kpi">
                        <div className="cust-kpi-top">
                            <span className="cust-kpi-lbl">{t('TOTAL SPENT')}</span>
                            <span className="cust-kpi-ic teal"><Wallet size={15} /></span>
                        </div>
                        <div className="cust-kpi-val sn-mono">{tk(customer.spent || 0)}</div>
                        <div className="cust-kpi-sub">
                            {Number(customer.due) > 0
                                ? t('Due: :amount', { amount: tk(customer.due) })
                                : t('Delivered order total')}
                        </div>
                    </div>

                    <div className="sn-card cust-kpi">
                        <div className="cust-kpi-top">
                            <span className="cust-kpi-lbl">{t('CUSTOMER SINCE')}</span>
                            <span className="cust-kpi-ic amber"><Calendar size={15} /></span>
                        </div>
                        <div className="cust-kpi-val sn-mono" style={{ fontSize: 20 }}>{customer.since || '—'}</div>
                        <div className="cust-kpi-sub">{t('Last order')}: {customer.last_order || '—'}</div>
                    </div>
                </div>

                <div className="cust-show-grid">
                    <div className="sn-card hrm-section-card">
                        <div className="hrm-card-head">
                            <div>
                                <h4>{t('Customer details')}</h4>
                                <p>{t('Keep phone, address, and area up to date for fast courier booking.')}</p>
                            </div>
                        </div>

                        <div className="cust-readonly-phone">
                            <span>{t('Phone')}</span>
                            <b className="sn-mono">{customer.phone || '—'}</b>
                        </div>

                        {savedMsg && <div className="hrm-inline-ok">{savedMsg}</div>}

                        <form onSubmit={save} className="cust-modal-form">
                            <div className="hrm-fld">
                                <label>{t('Name')}</label>
                                <input
                                    className="sn-input"
                                    value={form.data.name}
                                    onChange={(e) => form.setData('name', e.target.value)}
                                    required
                                />
                            </div>
                            <div className="hrm-fld">
                                <label>{t('Email')}</label>
                                <input
                                    className="sn-input"
                                    type="email"
                                    value={form.data.email}
                                    onChange={(e) => form.setData('email', e.target.value)}
                                    placeholder="name@example.com"
                                />
                            </div>
                            <div className="hrm-fld">
                                <label>{t('Address')}</label>
                                <input
                                    className="sn-input"
                                    value={form.data.address}
                                    onChange={(e) => form.setData('address', e.target.value)}
                                />
                            </div>
                            <div className="hrm-form-grid">
                                <div className="hrm-fld">
                                    <label>{t('District')}</label>
                                    <input
                                        className="sn-input"
                                        value={form.data.district}
                                        onChange={(e) => form.setData('district', e.target.value)}
                                    />
                                </div>
                                <div className="hrm-fld">
                                    <label>{t('Area')}</label>
                                    <input
                                        className="sn-input"
                                        value={form.data.area}
                                        onChange={(e) => form.setData('area', e.target.value)}
                                    />
                                </div>
                            </div>
                            <div className="hrm-form-actions">
                                <button className="sn-btn sn-btn-primary" type="submit" disabled={form.processing}>
                                    <Save size={15} /> {t('Save')}
                                </button>
                            </div>
                        </form>
                    </div>

                    <div className="sn-card cust-list-card">
                        <div className="hrm-payroll-head">
                            <div>
                                <h4>{t('Order history')}</h4>
                                {ordersTotal > orders.length ? (
                                    <p>
                                        {t('Showing the latest :shown of :total orders', {
                                            shown: orders.length,
                                            total: ordersTotal,
                                        })}
                                    </p>
                                ) : (
                                    <p>{t(':count orders recorded for this customer', { count: orders.length })}</p>
                                )}
                            </div>
                        </div>

                        <div className="cust-tbl-desktop">
                            <table className="sn-table cust-table">
                                <thead>
                                    <tr>
                                        <th>{t('Invoice')}</th>
                                        <th>{t('Date')}</th>
                                        <th>{t('Status')}</th>
                                        <th className="num">{t('Total')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {orders.map((o) => (
                                        <tr
                                            key={o.id}
                                            className="cust-row"
                                            onClick={() => router.get(`/orders/${o.id}`)}
                                        >
                                            <td className="sn-mono" style={{ fontWeight: 600 }}>{o.invoice}</td>
                                            <td className="sn-mono cust-muted">{o.date}</td>
                                            <td>
                                                <span className={`hrm-chip ${orderStatusTone(o.status)}`}>
                                                    {t(o.status)}
                                                </span>
                                            </td>
                                            <td className="num sn-mono" style={{ fontWeight: 600 }}>{tk(o.total)}</td>
                                        </tr>
                                    ))}
                                    {orders.length === 0 && (
                                        <tr>
                                            <td colSpan={4} className="hrm-empty-cell">{t('No orders yet')}</td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>

                        <div className="cust-mob-list">
                            {orders.map((o) => (
                                <div
                                    key={o.id}
                                    className="cust-mob-card"
                                    onClick={() => router.get(`/orders/${o.id}`)}
                                    role="button"
                                    tabIndex={0}
                                >
                                    <div className="cust-mob-top">
                                        <b className="sn-mono">{o.invoice}</b>
                                        <span className={`hrm-chip ${orderStatusTone(o.status)}`}>{t(o.status)}</span>
                                    </div>
                                    <div className="cust-mob-foot">
                                        <span className="sn-mono">{o.date}</span>
                                        <b className="sn-mono">{tk(o.total)}</b>
                                    </div>
                                </div>
                            ))}
                            {orders.length === 0 && (
                                <div className="cust-empty-inline">{t('No orders yet')}</div>
                            )}
                        </div>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
