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
                        <h1 className="sn-page-title">কুপন কোড</h1>
                        <p className="sn-page-sub">
                            এখানে ছাড়ের কোড তৈরি করুন। SMS পাঠানোর সময় সহজেই যোগ করতে পারবেন, আর কোন কুপন থেকে কত অর্ডার হলো তা রিপোর্টে অটোমেটিক দেখাবে।
                        </p>
                    </div>
                </div>

                <MarketingStudioNav active="coupons" />

                <form className="sn-card" style={{ padding: 16, marginBottom: 16 }} onSubmit={submit}>
                    <h4 style={{ margin: '0 0 12px', display: 'flex', alignItems: 'center', gap: 6 }}>
                        <Tag size={15} /> {t('Create New Coupon')}
                    </h4>
                    <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(160px, 1fr))', gap: 10 }}>
                        <div className="hrm-fld">
                            <label>{t('Code')}</label>
                            <input
                                className="sn-input sn-mono"
                                value={form.data.code}
                                onChange={(e) => form.setData('code', e.target.value.toUpperCase())}
                                placeholder="EID10"
                                required
                            />
                        </div>
                        <div className="hrm-fld">
                            <label>{t('Discount Type')}</label>
                            <select className="sn-input" value={form.data.type} onChange={(e) => form.setData('type', e.target.value)}>
                                <option value="percent">{t('Percentage (%)')}</option>
                                <option value="fixed">{t('Fixed (৳)')}</option>
                            </select>
                        </div>
                        <div className="hrm-fld">
                            <label>{t('Value')}</label>
                            <input className="sn-input sn-mono" type="number" min="1" value={form.data.value} onChange={(e) => form.setData('value', e.target.value)} required />
                        </div>
                        <div className="hrm-fld">
                            <label>{t('Min Order (৳)')}</label>
                            <input className="sn-input sn-mono" type="number" min="0" value={form.data.min_order} onChange={(e) => form.setData('min_order', e.target.value)} />
                        </div>
                        <div className="hrm-fld">
                            <label>{t('Max Uses')}</label>
                            <input className="sn-input sn-mono" type="number" min="1" value={form.data.max_uses} onChange={(e) => form.setData('max_uses', e.target.value)} placeholder={t('Unlimited')} />
                        </div>
                        <div className="hrm-fld">
                            <label>{t('Expiry Date')}</label>
                            <input className="sn-input" type="date" value={form.data.expires_at} onChange={(e) => form.setData('expires_at', e.target.value)} />
                        </div>
                    </div>
                    <div style={{ display: 'flex', justifyContent: 'flex-end', marginTop: 12 }}>
                        <button type="submit" className="sn-btn sn-btn-primary" disabled={form.processing}>
                            <Plus size={14} /> {t('Create Coupon')}
                        </button>
                    </div>
                </form>

                <div className="sn-card cust-list-card">
                    <div className="cust-tbl-desktop">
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
                                            <button type="button" className={`hrm-chip ${c.active ? 'green' : 'grey'}`} style={{ border: 0, cursor: 'pointer' }} onClick={() => toggle(c)}>
                                                {c.active ? t('Active') : t('Paused')}
                                            </button>
                                        </td>
                                        <td>
                                            <button type="button" className="sn-btn sn-btn-ghost" onClick={() => remove(c)}>
                                                <Trash2 size={14} />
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
                </div>
            </div>
        </AppLayout>
    );
}
