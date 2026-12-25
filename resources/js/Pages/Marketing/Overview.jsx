import { Head, Link } from '@inertiajs/react';
import {
    BarChart3,
    Megaphone,
    MessageSquareText,
    ShieldBan,
    ShoppingBag,
    Tag,
    TrendingUp,
    Wallet,
    Zap,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import MarketingStudioNav from '@/Components/MarketingStudioNav';
import ModuleSettingsShortcut from '@/Components/ModuleSettingsShortcut';
import { fmt, fmtNum } from './parts';
import { t } from '@/lib/i18n';

export default function Overview({ kpis = {}, recent_campaigns = [] }) {
    const showProfit = Boolean(kpis.has_complete_cost) && kpis.profit !== null;
    const headline = showProfit ? kpis.profit : kpis.sales_minus_sms;

    return (
        <AppLayout title={t('Marketing Overview')}>
            <Head title={t('Marketing - Overview')} />
            <div className="sn-page mkt-page">
                <div className="sn-page-head">
                    <div>
                        <h1 className="sn-page-title">{t('Marketing Studio')}</h1>
                        <p className="sn-page-sub">
                            {t('One place for customers, SMS campaigns, coupons, automation, and honest sales attribution.')}
                        </p>
                    </div>
                    <ModuleSettingsShortcut href="/settings?group=api&tab=sms" label={t('SMS Settings')} />
                </div>

                <MarketingStudioNav active="overview" />

                <div className="mkt-kpi-grid" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))' }}>
                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">{t('SMS Sent (This Month)')}</span>
                            <span className="hrm-kpi-ic violet"><MessageSquareText size={16} /></span>
                        </div>
                        <div className="hrm-kpi-val sn-mono">{fmtNum(kpis.sent_month)}</div>
                        <div className="hrm-kpi-sub">{kpis.channel_mode === 'platform' ? t('Scalenow SMS') : t('Own Provider')}</div>
                    </div>

                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">{t('Delivered Sales')}</span>
                            <span className="hrm-kpi-ic blue"><ShoppingBag size={16} /></span>
                        </div>
                        <div className="hrm-kpi-val sn-mono">{fmt(kpis.delivered_sales)}</div>
                        <div className="hrm-kpi-sub">{t(':count delivered orders', { count: fmtNum(kpis.delivered_orders) })}</div>
                    </div>

                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">{showProfit ? t('Net Profit') : 'SMS খরচ বাদে বিক্রি'}</span>
                            <span className="hrm-kpi-ic green"><TrendingUp size={16} /></span>
                        </div>
                        <div className="hrm-kpi-val green sn-mono">{fmt(headline)}</div>
                        <div className="hrm-kpi-sub">{t('SMS cost')}: {fmt(kpis.sms_cost)}</div>
                    </div>

                    <div className="sn-card hrm-kpi">
                        <div className="hrm-kpi-top">
                            <span className="hrm-kpi-lbl">{t('Scalenow SMS Wallet')}</span>
                            <span className="hrm-kpi-ic violet"><Wallet size={16} /></span>
                        </div>
                        <div className="hrm-kpi-val sn-mono">{fmt(kpis.wallet_balance)}</div>
                        <div className="hrm-kpi-sub">{t('Active coupons')}: {fmtNum(kpis.active_coupons)} · {t('Opt-outs')}: {fmtNum(kpis.dnd_count)}</div>
                    </div>
                </div>

                <div className="mkt-kpi-grid" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', marginTop: 14 }}>
                    <Link href="/marketing/sms" className="sn-card" style={{ padding: 16, textDecoration: 'none', color: 'inherit', display: 'flex', alignItems: 'center', gap: 12 }}>
                        <span className="hrm-kpi-ic violet"><Megaphone size={18} /></span>
                        <div>
                            <div style={{ fontWeight: 700 }}>{t('Launch SMS Campaign')}</div>
                            <div className="hrm-muted" style={{ fontSize: 12.5 }}>{t('3-step composer with live parts & cost')}</div>
                        </div>
                    </Link>
                    <Link href="/marketing/coupons" className="sn-card" style={{ padding: 16, textDecoration: 'none', color: 'inherit', display: 'flex', alignItems: 'center', gap: 12 }}>
                        <span className="hrm-kpi-ic blue"><Tag size={18} /></span>
                        <div>
                            <div style={{ fontWeight: 700 }}>{t('Manage Coupons')}</div>
                            <div className="hrm-muted" style={{ fontSize: 12.5 }}>{fmtNum(kpis.active_coupons)} {t('active codes')}</div>
                        </div>
                    </Link>
                    <Link href="/marketing/customers?segment=opted_out" className="sn-card" style={{ padding: 16, textDecoration: 'none', color: 'inherit', display: 'flex', alignItems: 'center', gap: 12 }}>
                        <span className="hrm-kpi-ic red"><ShieldBan size={18} /></span>
                        <div>
                            <div style={{ fontWeight: 700 }}>{t('Do Not Send List')}</div>
                            <div className="hrm-muted" style={{ fontSize: 12.5 }}>{fmtNum(kpis.dnd_count)} {t('opted-out numbers')}</div>
                        </div>
                    </Link>
                    <Link href="/marketing" className="sn-card" style={{ padding: 16, textDecoration: 'none', color: 'inherit', display: 'flex', alignItems: 'center', gap: 12 }}>
                        <span className="hrm-kpi-ic green"><Zap size={18} /></span>
                        <div>
                            <div style={{ fontWeight: 700 }}>{t('Automation Flows')}</div>
                            <div className="hrm-muted" style={{ fontSize: 12.5 }}>{t('Order news, reminders & win-back')}</div>
                        </div>
                    </Link>
                </div>

                <div className="sn-card cust-list-card" style={{ marginTop: 16 }}>
                    <div className="hrm-payroll-head">
                        <div>
                            <h4>{t('Recent Campaigns')}</h4>
                            <p>{t('Click any campaign to inspect who bought and who did not.')}</p>
                        </div>
                        <Link href="/marketing/report" className="sn-btn sn-btn-ghost">
                            <BarChart3 size={14} /> {t('Full Report')}
                        </Link>
                    </div>
                    <div className="cust-tbl-desktop">
                        <table className="sn-table cust-table">
                            <thead>
                                <tr>
                                    <th>{t('Campaign')}</th>
                                    <th>{t('Mode')}</th>
                                    <th className="num">{t('Sent')}</th>
                                    <th className="num">{t('Cost')}</th>
                                    <th>{t('Status')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {recent_campaigns.map((c) => (
                                    <tr key={c.id}>
                                        <td>
                                            <Link href={`/marketing/campaigns/${c.id}`} style={{ fontWeight: 600, color: '#411550', textDecoration: 'none' }}>
                                                {c.name}
                                            </Link>
                                            <div className="hrm-person-sub sn-mono">{c.date}</div>
                                        </td>
                                        <td>{c.mode === 'platform' ? t('Scalenow SMS') : t('Own Provider')}</td>
                                        <td className="num sn-mono">{fmtNum(c.recipients)}</td>
                                        <td className="num sn-mono">{c.mode === 'platform' ? fmt(c.total_cost) : t('Own bill')}</td>
                                        <td><span className="hrm-chip grey">{c.status}</span></td>
                                    </tr>
                                ))}
                                {recent_campaigns.length === 0 && (
                                    <tr><td colSpan={5} className="hrm-empty-cell">{t('No campaigns yet.')}</td></tr>
                                )}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
