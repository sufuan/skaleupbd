import AppLayout from '@/Layouts/AppLayout';
import { Head, router, useForm } from '@inertiajs/react';
import { t } from '@/lib/i18n';
import { confirmDialog } from '@/lib/confirm';
import { Shortcuts, num } from './shared';

export default function Index({ ads = {} }) {
    const form = useForm({ ad_account_id: '', token: '' });
    const ins = ads?.insights || {};
    const campaigns = Array.isArray(ads?.campaigns) ? ads.campaigns : [];

    const handleDisconnect = async () => {
        if (!(await confirmDialog(t('Disconnect this Meta ad account?')))) return;
        router.post('/ads/disconnect');
    };

    return (
        <AppLayout>
            <Head title={t('Meta Ads')} />
            <div className="adsx-shell">
                <div className="adsx-head">
                    <div>
                        <h1>{t('Meta Ads')}</h1>
                        <p>{t('Your own ad account, connected with your token. No Business Manager verification needed from us.')}</p>
                    </div>
                </div>
                <Shortcuts />

                {!ads?.connected ? (
                    <form
                        className="adsx-card"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post('/ads/connect', { preserveScroll: true });
                        }}
                    >
                        <h3>{t('Connect ad account')}</h3>
                        <label className="adsx-fld">
                            {t('Ad account ID')}
                            <input
                                value={form.data.ad_account_id}
                                onChange={(e) => form.setData('ad_account_id', e.target.value)}
                                placeholder="1234567890"
                            />
                        </label>
                        <label className="adsx-fld">
                            {t('Access token')}
                            <input
                                type="password"
                                autoComplete="new-password"
                                value={form.data.token}
                                onChange={(e) => form.setData('token', e.target.value)}
                            />
                        </label>
                        <button type="submit" className="btn pri" disabled={form.processing}>
                            {t('Connect')}
                        </button>
                    </form>
                ) : (
                    <>
                        <div className="adsx-card">
                            <h3>{ads.ad_account_id}</h3>
                            <p className="adsx-sub">
                                {t('Last 30 days')} — {t('Spend')}: {ins.spend ?? '—'} · {t('Impressions')}: {ins.impressions != null ? num(ins.impressions) : '—'} · {t('Clicks')}: {ins.clicks != null ? num(ins.clicks) : '—'} · CTR: {ins.ctr ?? '—'} · CPC: {ins.cpc ?? '—'}
                            </p>
                            {ads.error && <div className="adsx-feedback err">{ads.error}</div>}
                            <button type="button" className="btn" onClick={handleDisconnect}>
                                {t('Disconnect')}
                            </button>
                        </div>
                        <div className="adsx-card">
                            <h3>{t('Campaigns')}</h3>
                            {campaigns.length === 0 ? (
                                <p className="adsx-sub">{t('No campaigns yet.')}</p>
                            ) : (
                                <div className="adsx-tbl-wrap" style={{ marginBottom: 0 }}>
                                    <table className="adsx-tbl">
                                        <thead>
                                            <tr>
                                                <th>{t('Name')}</th>
                                                <th>{t('Status')}</th>
                                                <th>{t('Objective')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {campaigns.map((c) => (
                                                <tr key={c.id}>
                                                    <td>{c.name}</td>
                                                    <td>{c.status}</td>
                                                    <td>{c.objective}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </div>
                    </>
                )}
            </div>
        </AppLayout>
    );
}
