import { Head, router, useForm } from '@inertiajs/react';
import { Plus, Tag, Trash2 } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import MarketingStudioNav from '@/Components/MarketingStudioNav';
import { confirmDialog } from '@/lib/confirm';
import { fmt } from './parts';
import { t } from '@/lib/i18n';

export default function Coupons({ coupons = [] }) {
    const form = useForm({
        code: '',
        type: 'percent',
        value: '10',
        min_order: '0',
        max_uses: '',
        expires_at: '',
        description: '',
    });

    const submit = (e) => {
        e.preventDefault();
        form.post('/marketing/coupons', {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    const toggle = (c) => {
        router.patch(`/marketing/coupons/${c.id}`, { active: !c.active }, { preserveScroll: true });
    };

    const remove = async (c) => {
        if (await confirmDialog(t('Delete coupon :code?', { code: c.code }))) {
            router.delete(`/marketing/coupons/${c.id}`, { preserveScroll: true });
        }
    };

    return (
        <AppLayout title={t('Coupons')}>
            <Head title={t('Marketing - Coupons')} />
            <div className="sn-page mkt-page">
                <div className="sn-page-head">
                    <div>
                        <h1 className="sn-page-title">{t('Coupons')}</h1>
                        <p className="sn-page-sub">
                            {t('Create real discount codes for your shop. Easily add them when sending SMS, and orders using each code show up in reports automatically.')}
                        </p>
                    </div>
                </div>

                <MarketingStudioNav active="coupons" />

                <form className="sn-card mkt-step-card" onSubmit={submit}>
                    <div className="hrm-card-head">
                        <div className="hrm-dept-title-wrap">
                            <span className="hrm-dept-ic"><Tag size={16} /></span>
                            <div>
                                <h4>{t('Create New Coupon')}</h4>
                                <p>{t('Add percentage or fixed-amount discount codes.')}</p>
                            </div>
                        </div>
                    </div>
                    <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(170px, 1fr))', gap: 12 }}>
                        <div className="hrm-fld">
                            <label>{t('Coupon code')}</label>
                            <input
                                className="sn-input sn-mono"
                                value={form.data.code}
                                onChange={(e) => form.setData('code', e.target.value.toUpperCase())}
                                placeholder="EID10"
                                required
                            />
                        </div>
                        <div className="hrm-fld">
                            <label>{t('Discount type')}</label>
                            <select className="sn-input" value={form.data.type} onChange={(e) => form.setData('type', e.target.value)}>
                                <option value="percent">{t('Percentage (%)')}</option>
                                <option value="fixed">{t('Fixed amount (৳)')}</option>
                            </select>
                        </div>
                        <div className="hrm-fld">
                            <label>{t('Discount value')}</label>
                            <input className="sn-input sn-mono" type="number" min="1" value={form.data.value} onChange={(e) => form.setData('value', e.target.value)} required />
                        </div>
                        <div className="hrm-fld">
                            <label>{t('Min order (৳)')}</label>
                            <input className="sn-input sn-mono" type="number" min="0" value={form.data.min_order} onChange={(e) => form.setData('min_order', e.target.value)} />
                        </div>
                        <div className="hrm-fld">
                            <label>{t('Max uses')}</label>
                            <input className="sn-input sn-mono" type="number" min="1" value={form.data.max_uses} onChange={(e) => form.setData('max_uses', e.target.value)} placeholder={t('Unlimited')} />
                        </div>
                        <div className="hrm-fld">
                            <label>{t('Expiry date')}</label>
                            <input className="sn-input" type="date" value={form.data.expires_at} onChange={(e) => form.setData('expires_at', e.target.value)} />
                        </div>
                    </div>
                    <div className="hrm-form-actions">
                        <button type="submit" className="sn-btn sn-btn-primary" disabled={form.processing}>
                            <Plus size={15} /> {t('Create Coupon')}
                        </button>
                    </div>
                </form>

                <div className="sn-card cust-list-card">
                    <div className="hrm-payroll-head">
                        <div>
                            <h4>{t('Your coupons')}</h4>
                            <p>{t('Click status badge to pause or activate a coupon.')}</p>
                        </div>
                    </div>
                    <div className="cust-tbl-desktop sn-table-wrap">
                        <table className="sn-table cust-table">
                            <thead>
                                <tr>
                                    <th>{t('Code')}</th>
                                    <th>{t('Discount')}</th>
                                    <th className="num">{t('Min Order')}</th>
                                    <th className="num">{t('Uses')}</th>
                                    <th>{t('Expiry')}</th>
                                    <th>{t('Status')}</th>
                                    <th>{t('Action')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {coupons.map((c) => (
                                    <tr key={c.id}>
                                        <td className="sn-mono" style={{ fontWeight: 700 }}>{c.code}</td>
                                        <td><span className="hrm-chip blue">{c.discount_label}</span></td>
                                        <td className="num sn-mono">{fmt(c.min_order)}</td>
                                        <td className="num sn-mono">{c.used_count}{c.max_uses ? ` / ${c.max_uses}` : ''}</td>
                                        <td className="sn-mono">{c.expires_at || t('No expiry')}</td>
                                        <td>
                                            <button type="button" className={`sn-btn sn-btn-sm ${c.active ? 'sn-btn-publish' : ''}`} onClick={() => toggle(c)}>
                                                {c.active ? t('Active') : t('Paused')}
                                            </button>
                                        </td>
                                        <td>
                                            <button type="button" className="sn-btn sn-btn-sm hrm-btn-bad" onClick={() => remove(c)}>
                                                <Trash2 size={13} /> {t('Delete')}
                                            </button>
                                        </td>
                                    </tr>
                                ))}
                                {coupons.length === 0 && (
                                    <tr><td colSpan={7} className="hrm-empty-cell">{t('No coupons created yet. Add one above to use in SMS campaigns.')}</td></tr>
                                )}
                            </tbody>
                        </table>
                    </div>

                    <div className="cust-mob-list">
                        {coupons.map((c) => (
                            <div key={`m:${c.id}`} className="cust-mob-card">
                                <div className="cust-mob-top">
                                    <div>
                                        <b className="sn-mono">{c.code}</b>
                                        <div className="hrm-person-sub">{c.discount_label} · {c.expires_at || t('No expiry')}</div>
                                    </div>
                                    <button type="button" className={`sn-btn sn-btn-sm ${c.active ? 'sn-btn-publish' : ''}`} onClick={() => toggle(c)}>
                                        {c.active ? t('Active') : t('Paused')}
                                    </button>
                                </div>
                                <div className="cust-mob-foot">
                                    <span className="sn-mono">{t('Uses')}: {c.used_count}{c.max_uses ? `/${c.max_uses}` : ''}</span>
                                    <button type="button" className="sn-btn sn-btn-sm hrm-btn-bad" onClick={() => remove(c)}>
                                        <Trash2 size={13} /> {t('Delete')}
                                    </button>
                                </div>
                            </div>
                        ))}
                        {coupons.length === 0 && (
                            <div className="cust-empty-inline">{t('No coupons created yet.')}</div>
                        )}
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
