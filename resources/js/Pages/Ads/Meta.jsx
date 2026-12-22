import AppLayout from '@/Layouts/AppLayout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import { t } from '@/lib/i18n';
import { confirmDialog } from '@/lib/confirm';
import { toLocaleDigits } from '@/lib/money';
import { filterCampaigns, validateMetaConnect } from '@/lib/step13Modules';
import {
    AlertCircle,
    CheckCircle2,
    KeyRound,
    PauseCircle,
    PlugZap,
    RefreshCw,
    Search,
    ShieldCheck,
} from 'lucide-react';
import { Days, Shortcuts, Stat, tk, num, useAdsAutoSync } from './shared';
import { MetaTokenHelp } from './ConnectHelp';

export default function Meta({ ads }) {
    const m = ads?.meta || {};
    const form = useForm({ ad_account_id: '', token: '' });
    const [manual, setManual] = useState(!m.connected);
    const [usdRate, setUsdRate] = useState(m.usd_rate || 120);
    const [billedTo, setBilledTo] = useState(m.billed_to || '');
    const [active, setActive] = useState(Boolean(m.active));
    const [financeSync, setFinanceSync] = useState(Boolean(m.finance_sync));
    const [clientErr, setClientErr] = useState('');
    const [connTest, setConnTest] = useState(null);
    const [busyAction, setBusyAction] = useState('');
    const [campStatus, setCampStatus] = useState('all');
    const [campQuery, setCampQuery] = useState('');
    const [foundAccounts, setFoundAccounts] = useState(null);
    const [finding, setFinding] = useState(false);
    const [showManualId, setShowManualId] = useState(false);
    const [connectingId, setConnectingId] = useState('');
    useAdsAutoSync(ads);

    const campaigns = Array.isArray(ads?.campaigns) ? ads.campaigns : [];
    const filteredCampaigns = useMemo(
        () => filterCampaigns(campaigns, { status: campStatus, query: campQuery }),
        [campaigns, campStatus, campQuery],
    );

    const handleSync = () => {
        setBusyAction('sync');
        router.post('/ads/sync', {}, {
            preserveScroll: true,
            onFinish: () => setBusyAction(''),
        });
    };

    const handleSaveOptions = () => {
        setBusyAction('save');
        router.post('/ads/options', { usd_rate: usdRate, billed_to: billedTo, active, finance_sync: financeSync }, {
            preserveScroll: true,
            onSuccess: () => setConnTest({ ok: true, msg: t('Account options saved.') }),
            onFinish: () => setBusyAction(''),
        });
    };

    const handleTestConnection = () => {
        setBusyAction('test');
        setConnTest(null);
        router.post('/ads/test-connection', {}, {
            preserveScroll: true,
            onSuccess: () => {
                setConnTest({
                    ok: true,
                    msg: `${t('Meta Graph API answered OK for')} ${m.name || m.ad_account_id}. ${t('ads_read permission active.')}`,
                });
            },
            onError: () => {
                setConnTest({
                    ok: false,
                    msg: t('Connection test failed. Check that your token has ads_read permission and is not expired.'),
                });
            },
            onFinish: () => setBusyAction(''),
        });
    };

    const handleDisconnect = async () => {
        if (!(await confirmDialog(t('Disconnect this Meta ad account? Synced history stays, but automatic syncing will stop.')))) {
            return;
        }
        setBusyAction('disconnect');
        router.post('/ads/disconnect', {}, {
            preserveScroll: true,
            onFinish: () => setBusyAction(''),
        });
    };

    // Token-only connect: paste the token, Meta lists the ad accounts
    // it can read, one click on the right one connects AND syncs.
    const handleFindAccounts = async () => {
        setClientErr('');
        setFoundAccounts(null);
        const token = String(form.data.token || '').trim();
        if (!token) { setClientErr(t('Paste your Meta access token with ads_read permission.')); return; }
        if (token.length < 20) { setClientErr(t('That token looks incomplete. Meta access tokens are usually over 100 characters long.')); return; }
        setFinding(true);
        try {
            const res = await fetch('/ads/accounts', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ token }),
            });
            const data = await res.json().catch(() => null);
            if (!res.ok || !data?.ok) setClientErr(data?.error || t('Meta could not be reached. Check the connection and try again.'));
            else setFoundAccounts(data.accounts || []);
        } catch {
            setClientErr(t('Meta could not be reached. Check the connection and try again.'));
        }
        setFinding(false);
    };

    const handlePickAccount = (account) => {
        setConnectingId(account.id);
        router.post('/ads/connect', { ad_account_id: account.id, token: String(form.data.token || '').trim() }, {
            preserveScroll: true,
            onSuccess: () => { form.reset('token'); setFoundAccounts(null); setManual(false); },
            onFinish: () => setConnectingId(''),
        });
    };

    const handleConnectSubmit = (e) => {
        e.preventDefault();
        setClientErr('');
        const check = validateMetaConnect({ ad_account_id: form.data.ad_account_id, token: form.data.token });
        if (!check.ok) {
            setClientErr(t(check.error));
            return;
        }
        form.post('/ads/connect', {
            preserveScroll: true,
            onSuccess: () => {
                form.reset('token');
                setManual(false);
            },
        });
    };

    return (
        <AppLayout>
            <Head title={t('Meta Ads')} />
            <div className="adsx-shell">
                <div className="adsx-head">
                    <div>
                        <span className="adsx-kicker">
                            <ShieldCheck size={13} strokeWidth={2.4} aria-hidden="true" />
                            <span>{t('Direct Account Token')}</span>
                        </span>
                        <h1>{t('Meta Ads')}</h1>
                        <p>{t('Your own ad account, connected with your token. No Business Manager verification needed from us.')}</p>
                    </div>
                    <div className="adsx-sp">
                        <Days base="/ads/meta" days={ads?.days || 30} />
                        <button type="button" className="btn pri" disabled={busyAction === 'sync'} onClick={handleSync}>
                            <RefreshCw size={15} strokeWidth={2} aria-hidden="true" />
                            <span>{busyAction === 'sync' ? t('Syncing...') : t('Sync from Meta')}</span>
                        </button>
                    </div>
                </div>

                <Shortcuts />

                <div className="adsx-card">
                    <h3>{t('Ad accounts')}</h3>
                    <div className="adsx-sub">{t('One Meta ad account per shop, billed to you by Meta directly.')}</div>

                    {m.connected ? (
                        <>
                            <div className="adsx-row">
                                <span className="adsx-k">{t('Account name')}</span>
                                <span className="adsx-v">{m.name || '—'}</span>
                                <span className={`adsx-state ${active ? 'green' : 'amber'}`}>
                                    {active ? (
                                        <CheckCircle2 size={14} strokeWidth={2.2} aria-hidden="true" />
                                    ) : (
                                        <PauseCircle size={14} strokeWidth={2.2} aria-hidden="true" />
                                    )}
                                    <span>{active ? t('Active') : t('Off')}</span>
                                </span>
                            </div>
                            <div className="adsx-row">
                                <span className="adsx-k">{t('Account ID')}</span>
                                <span className="adsx-v">{m.ad_account_id}</span>
                            </div>
                            <div className="adsx-row">
                                <span className="adsx-k">{t('Access token')}</span>
                                <span className="adsx-state green">
                                    <ShieldCheck size={14} strokeWidth={2.2} aria-hidden="true" />
                                    <span>{t('Stored encrypted — never shown again')}</span>
                                </span>
                            </div>
                            <div className="adsx-row">
                                <span className="adsx-k">{t('Billed to (optional)')}</span>
                                <input
                                    className="adsx-inline-input"
                                    value={billedTo}
                                    onChange={(e) => setBilledTo(e.target.value)}
                                    placeholder={t('Optional — name on the Meta bill, only if you want it written here')}
                                />
                            </div>
                            <div className="adsx-row">
                                <span className="adsx-k">{t('Currency')}</span>
                                <span className="adsx-v">{m.currency || '—'}</span>
                                {m.currency === 'USD' && (
                                    <span style={{ display: 'inline-flex', alignItems: 'center', gap: 6 }}>
                                        <span>{t('USD rate')} ৳</span>
                                        <input
                                            type="number"
                                            step="0.01"
                                            min="1"
                                            value={usdRate}
                                            onChange={(e) => setUsdRate(e.target.value)}
                                            className="adsx-inline-input"
                                            style={{ width: 92 }}
                                        />
                                        <span>{t('per $1')}</span>
                                    </span>
                                )}
                            </div>
                            <div className="adsx-row">
                                <span className="adsx-k">{t('Active')}</span>
                                <button
                                    type="button"
                                    aria-label={t('Active')}
                                    className={`adsx-toggle ${active ? 'on' : ''}`}
                                    onClick={() => setActive((v) => !v)}
                                />
                                <span className="adsx-sub" style={{ margin: 0 }}>
                                    {t("Off stops this account's spend counting on the dashboard.")}
                                </span>
                            </div>
                            <div className="adsx-row">
                                <span className="adsx-k">{t('Count synced Meta spend in Finance')}</span>
                                <button
                                    type="button"
                                    aria-label={t('Count synced Meta spend in Finance')}
                                    className={`adsx-toggle ${financeSync ? 'on' : ''}`}
                                    onClick={() => setFinanceSync((v) => !v)}
                                />
                                <span className="adsx-sub" style={{ margin: 0 }}>
                                    {t('Your choice. On means synced Meta spend lowers Finance profit at your USD rate, never counted twice with hand-recorded Meta spend. Off keeps it on the Ads pages only.')}
                                </span>
                            </div>
                            <div className="adsx-row">
                                <span className="adsx-k">{t('Last sync')}</span>
                                <span className="adsx-v">{m.last_sync ? toLocaleDigits(m.last_sync) : t('Never synced yet')}</span>
                            </div>
                            {m.account_extra?.balance !== null && m.account_extra?.balance !== undefined && (
                                <div className="adsx-row">
                                    <span className="adsx-k">{t('Account balance')}</span>
                                    <span className="adsx-v">{m.currency || ''} {num(m.account_extra.balance)}</span>
                                    {m.account_extra.amount_spent !== null && m.account_extra.amount_spent !== undefined && (
                                        <span className="adsx-sub" style={{ margin: 0 }}>
                                            {t('Spent in total')}: {m.currency || ''} {num(m.account_extra.amount_spent)}
                                            {Number(m.account_extra.spend_cap) > 0 ? ` · ${t('Spend cap')}: ${m.currency || ''} ${num(m.account_extra.spend_cap)}` : ''}
                                        </span>
                                    )}
                                </div>
                            )}
                            {m.account_extra?.account_status !== null && m.account_extra?.account_status !== undefined && Number(m.account_extra.account_status) !== 1 && (
                                <div className="adsx-feedback err">
                                    <AlertCircle size={16} strokeWidth={2.2} style={{ flexShrink: 0, marginTop: 1 }} aria-hidden="true" />
                                    <span>{t('Meta does not show this ad account as fully active (disabled, unsettled or under review). Check it in Meta Ads Manager — ads may not be running.')}</span>
                                </div>
                            )}

                            {connTest && (
                                <div className={`adsx-feedback ${connTest.ok ? 'ok' : 'err'}`}>
                                    {connTest.ok ? (
                                        <CheckCircle2 size={16} strokeWidth={2.2} style={{ flexShrink: 0, marginTop: 1 }} aria-hidden="true" />
                                    ) : (
                                        <AlertCircle size={16} strokeWidth={2.2} style={{ flexShrink: 0, marginTop: 1 }} aria-hidden="true" />
                                    )}
                                    <span>{connTest.msg}</span>
                                </div>
                            )}

                            <div className="adsx-actions">
                                <button type="button" className="btn pri" disabled={busyAction === 'save'} onClick={handleSaveOptions}>
                                    {t('Save')}
                                </button>
                                <button type="button" className="btn" disabled={busyAction === 'test'} onClick={handleTestConnection}>
                                    <PlugZap size={15} strokeWidth={2} aria-hidden="true" />
                                    <span>{busyAction === 'test' ? t('Testing...') : t('Test Connection')}</span>
                                </button>
                                <button type="button" className="btn" onClick={() => setManual((v) => !v)}>
                                    <KeyRound size={15} strokeWidth={2} aria-hidden="true" />
                                    <span>{t('Manual token')}</span>
                                </button>
                                <button type="button" className="btn" disabled={busyAction === 'disconnect'} onClick={handleDisconnect}>
                                    {t('Disconnect')}
                                </button>
                            </div>
                        </>
                    ) : (
                        <div className="adsx-actions" style={{ marginTop: 4 }}>
                            <button type="button" className="btn pri" onClick={() => setManual(true)}>
                                {t('Connect Facebook Ads')}
                            </button>
                            <button type="button" className="btn" onClick={() => setManual((v) => !v)}>
                                {t('Manual token')}
                            </button>
                        </div>
                    )}

                    {manual && (
                        <form style={{ marginTop: 16 }} onSubmit={handleConnectSubmit}>
                            <div className="adsx-sub">
                                {t('Paste only your access token with ads_read permission. We will show your ad accounts, you pick one, and everything syncs by itself. The token is stored encrypted and never shown again.')}
                            </div>
                            {clientErr && (
                                <div className="adsx-feedback err">
                                    <AlertCircle size={16} strokeWidth={2.2} style={{ flexShrink: 0, marginTop: 1 }} aria-hidden="true" />
                                    <span>{clientErr}</span>
                                </div>
                            )}
                            <label className="adsx-fld">
                                {t('Access token')}
                                <input
                                    type="password"
                                    autoComplete="new-password"
                                    value={form.data.token}
                                    onChange={(e) => { form.setData('token', e.target.value); setFoundAccounts(null); }}
                                    placeholder="EAAB..."
                                />
                            </label>
                            {!showManualId && (
                                <button type="button" className="btn pri" disabled={finding} onClick={handleFindAccounts}>
                                    {finding ? t('Looking for your ad accounts...') : t('Find my ad accounts')}
                                </button>
                            )}
                            {foundAccounts && foundAccounts.length > 0 && (
                                <div style={{ marginTop: 14 }}>
                                    <div className="adsx-sub">{t('Pick the ad account for this shop. Connecting syncs its campaigns and spend at once.')}</div>
                                    {foundAccounts.map((a) => (
                                        <div key={a.id} className="adsx-row">
                                            <span className="adsx-v">
                                                <b>{a.name}</b>
                                                <span style={{ display: 'block', fontSize: 12, color: 'var(--mut)' }}>
                                                    {a.id}{a.currency ? ` · ${a.currency}` : ''}{Number(a.account_status) === 1 ? ` · ${t('Active')}` : ''}
                                                </span>
                                            </span>
                                            <button
                                                type="button"
                                                className="btn pri"
                                                disabled={connectingId !== ''}
                                                onClick={() => handlePickAccount(a)}
                                            >
                                                {connectingId === a.id ? t('Connecting and syncing...') : t('Connect this account')}
                                            </button>
                                        </div>
                                    ))}
                                </div>
                            )}
                            <div className="adsx-actions">
                                <button type="button" className="btn" onClick={() => setShowManualId((v) => !v)}>
                                    {showManualId ? t('Back to token-only connect') : t('Enter the account ID myself instead')}
                                </button>
                            </div>
                            {showManualId && (
                                <>
                                    <label className="adsx-fld">
                                        {t('Ad account ID')}
                                        <input
                                            value={form.data.ad_account_id}
                                            onChange={(e) => form.setData('ad_account_id', e.target.value)}
                                            placeholder="1234567890"
                                        />
                                    </label>
                                    <button type="submit" className="btn pri" disabled={form.processing}>
                                        {form.processing ? t('Connecting and syncing...') : t('Connect Facebook Ads')}
                                    </button>
                                </>
                            )}
                            <MetaTokenHelp defaultOpen={!m.connected} />
                        </form>
                    )}
                </div>

                <div className="adsx-stats4">
                    <Stat
                        label={t('Meta Spend')}
                        value={tk(ads?.meta_spend)}
                        sub={`${m.currency || 'BDT'} ${num(ads?.meta_spend_raw)} ${t('last')} ${num(ads?.days || 30)} ${t('days synced')}`}
                    />
                    <Stat label={t('Impressions')} value={num(ads?.impressions)} sub={`${t('Last')} ${num(ads?.days || 30)} ${t('days synced')}`} />
                    <Stat label={t('Clicks')} value={num(ads?.clicks)} sub={`${t('Last')} ${num(ads?.days || 30)} ${t('days synced')}`} />
                    <Stat label={t('Orders from Ads')} value={num(ads?.orders)} sub={`${t('Tracked revenue')} ${tk(ads?.revenue)}`} />
                </div>

                {m.connected && (
                    <div className="adsx-stats4">
                        <Stat label={t('Click rate (CTR)')} value={ads?.ctr === null || ads?.ctr === undefined ? '—' : `${num(ads.ctr)}%`} sub={t('Clicks per 100 views')} />
                        <Stat label={t('Cost per click')} value={ads?.cpc === null || ads?.cpc === undefined ? '—' : tk(ads.cpc)} sub={t('Meta spend divided by clicks')} />
                        <Stat label={t('Cost per 1,000 views')} value={ads?.cpm === null || ads?.cpm === undefined ? '—' : tk(ads.cpm)} sub={t('What reaching people costs')} />
                        <Stat
                            label={t('Purchases Meta reports')}
                            value={ads?.meta_purchases === null || ads?.meta_purchases === undefined ? '—' : num(ads.meta_purchases)}
                            sub={ads?.meta_messages ? `${num(ads.meta_messages)} ${t('conversations started')}` : t('From your pixel, not our orders')}
                        />
                    </div>
                )}

                <div className="adsx-card">
                    <h3>{t('Campaigns')}</h3>
                    <div className="adsx-sub">
                        {t('Synced from Meta')}
                        {m.last_sync ? ` · ${t('last sync')} ${toLocaleDigits(m.last_sync)}` : ''}
                    </div>
                    {campaigns.length === 0 ? (
                        <div className="adsx-empty">
                            <b>{t('No campaign data yet')}</b>
                            <p>{m.connected ? t('Sync from Meta to pull your campaigns in.') : t('Connect your ad account first, then sync.')}</p>
                            <button type="button" className="btn pri" disabled={busyAction === 'sync'} onClick={handleSync}>
                                {t('Sync from Meta')}
                            </button>
                        </div>
                    ) : (
                        <>
                            <div className="adsx-toolbar">
                                <div className="adsx-seg" role="group" aria-label={t('Filter campaigns')}>
                                    {[
                                        { k: 'all', label: t('All') },
                                        { k: 'active', label: t('Active') },
                                        { k: 'paused', label: t('Paused') },
                                    ].map((tab) => (
                                        <button
                                            key={tab.k}
                                            type="button"
                                            className={campStatus === tab.k ? 'on' : ''}
                                            onClick={() => setCampStatus(tab.k)}
                                        >
                                            {tab.label}
                                        </button>
                                    ))}
                                </div>
                                <div className="adsx-search">
                                    <Search size={14} strokeWidth={2} aria-hidden="true" />
                                    <input
                                        type="search"
                                        value={campQuery}
                                        onChange={(e) => setCampQuery(e.target.value)}
                                        placeholder={t('Search campaigns...')}
                                        aria-label={t('Search campaigns')}
                                    />
                                </div>
                            </div>
                            <div className="adsx-tbl-wrap adsx-tbl-desktop" style={{ marginBottom: 0 }}>
                                <table className="adsx-tbl">
                                    <thead>
                                        <tr>
                                            <th>{t('Campaign')}</th>
                                            <th>{t('Status')}</th>
                                            <th>{t('Objective')}</th>
                                            <th className="num">{t('Spend (30 days)')}</th>
                                            <th className="num">{t('Daily budget')}</th>
                                            <th className="num">{t('Impressions')}</th>
                                            <th className="num">{t('Clicks')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {filteredCampaigns.map((c) => {
                                            const isAct = String(c.status || '').toUpperCase() === 'ACTIVE';
                                            return (
                                                <tr key={c.id}>
                                                    <td>
                                                        <span style={{ fontWeight: 600 }}>{c.name}</span>
                                                        <span style={{ display: 'block', fontSize: 12, color: 'var(--mut)' }}>{c.id}</span>
                                                    </td>
                                                    <td>
                                                        <span className={`adsx-state ${isAct ? 'green' : 'amber'}`}>
                                                            {isAct ? (
                                                                <CheckCircle2 size={14} strokeWidth={2.2} aria-hidden="true" />
                                                            ) : (
                                                                <PauseCircle size={14} strokeWidth={2.2} aria-hidden="true" />
                                                            )}
                                                            <span>{c.status || '—'}</span>
                                                        </span>
                                                    </td>
                                                    <td>{c.objective || '—'}</td>
                                                    <td className="num"><b>{tk(c.spend)}</b></td>
                                                    <td className="num">{c.daily_budget === null || c.daily_budget === undefined ? '—' : tk(c.daily_budget)}</td>
                                                    <td className="num">{num(c.impressions)}</td>
                                                    <td className="num">{num(c.clicks)}</td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                            <div className="adsx-mobile-list">
                                {filteredCampaigns.map((c) => {
                                    const isAct = String(c.status || '').toUpperCase() === 'ACTIVE';
                                    return (
                                        <div key={c.id} className="adsx-mobile-card">
                                            <div className="adsx-mobile-top">
                                                <div>
                                                    <strong style={{ fontSize: 14, display: 'block' }}>{c.name}</strong>
                                                    <small style={{ color: 'var(--mut)', fontSize: 12 }}>{c.id}</small>
                                                </div>
                                                <span className={`adsx-state ${isAct ? 'green' : 'amber'}`}>{c.status || '—'}</span>
                                            </div>
                                            <div className="adsx-mobile-meta">
                                                <span>{c.objective || '—'}</span>
                                                <span>{t('Spend (30 days)')}: {tk(c.spend)}</span>
                                                <span>{t('Daily budget')}: {c.daily_budget == null ? '—' : tk(c.daily_budget)}</span>
                                                <span>{t('Impressions')}: {num(c.impressions)}</span>
                                                <span>{t('Clicks')}: {num(c.clicks)}</span>
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </>
                    )}
                    <div className="adsx-actions">
                        <Link className="btn" href="/ads/record-spend">{t('Add spend manually')}</Link>
                        <Link className="btn" href="/ads/ad-profit">{t('Ad Profit')}</Link>
                        <Link className="btn" href="/settings?group=api&tab=website">{t('Pixel settings')}</Link>
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
