import { useEffect, useRef, useState } from 'react';
import { t } from '@/lib/i18n';
import { d, money } from '@/Components/CallCenter/helpers';
import { isValidTollNumber096 } from '@/Components/CallCenter/callCenterLogic';
import AdminShell, { Badge, PageHeader, Switch, useCcaToast, useWrite } from './AdminShell';

const num = (v, min = 0) => {
    const n = Number(v);
    return Number.isFinite(n) ? Math.max(min, n) : min;
};

export default function Pricing({ counts = {}, packages = [], packs = [], settings = {} }) {
    const [set, setSet] = useState(settings);
    const [pkgs, setPkgs] = useState(packages);
    const [pks, setPks] = useState(packs);
    const write = useWrite();
    const notify = useCcaToast();
    const timers = useRef({});

    useEffect(() => { setSet(settings); }, [JSON.stringify(settings)]); // eslint-disable-line
    useEffect(() => { setPkgs(packages); }, [JSON.stringify(packages)]); // eslint-disable-line
    useEffect(() => { setPks(packs); }, [JSON.stringify(packs)]); // eslint-disable-line

    const debounce = (key, fn) => {
        clearTimeout(timers.current[key]);
        timers.current[key] = setTimeout(fn, 400);
    };

    const saveSettings = (next) => debounce('settings', () => write('put',
        '/admin/call-center/packages-pricing/settings', {
            numFee: num(next.numFee), install: num(next.install), rate: num(next.rate),
            vat: num(next.vat), minRech: num(next.minRech), bkash: next.bkash || '',
            nagad: next.nagad || '', shared: next.shared || '', late: num(next.late),
        }, { toast: 'Saved' }));

    const changeSetting = (key, value) => {
        const next = { ...set, [key]: value };
        setSet(next); saveSettings(next);
    };

    const changeShared = (value) => {
        if (!isValidTollNumber096(value)) {
            notify(t('Enter 11 digits starting with 096'), true);
            setSet((s) => ({ ...s, shared: settings.shared || '' }));
            return;
        }
        changeSetting('shared', value.trim());
    };

    const changePackage = (id, patch) => {
        const next = pkgs.map((p) => (p.id === id ? { ...p, ...patch } : p));
        setPkgs(next);
        const p = next.find((x) => x.id === id);
        debounce(`pkg-${id}`, () => write('put',
            `/admin/call-center/packages-pricing/packages/${id}`,
            { price: num(p.price), staffLimit: num(p.staffLimit, 1), isActive: !!p.isActive },
            { toast: 'Saved' }));
    };

    const changePack = (id, patch) => {
        let next = pks.map((p) => (p.id === id ? { ...p, ...patch } : p));
        if (patch.isFeatured) next = next.map((p) => ({ ...p, isFeatured: p.id === id }));
        setPks(next);
        const p = next.find((x) => x.id === id);
        debounce(`pack-${id}`, () => write('put',
            `/admin/call-center/packages-pricing/packs/${id}`,
            { amount: num(p.amount, 1), isFeatured: !!p.isFeatured, isActive: !!p.isActive },
            { toast: 'Saved' }));
    };

    const settingField = (key, label, suffix) => (
        <div key={key}>
            <label className="cca-f" htmlFor={`cca-set-${key}`}>{label}</label>
            <div className="cca-row" style={{ gap: 6 }}>
                <input id={`cca-set-${key}`} className="cca-inp" type="number" min="0"
                    value={set[key] ?? ''} onChange={(e) => changeSetting(key, e.target.value)} />
                {suffix ? <span className="cca-mut cca-sm">{suffix}</span> : null}
            </div>
        </div>
    );

    const rate = Number(set.rate) || 0;

    return (
        <AdminShell page="pricing" counts={counts}>
            <PageHeader title={t('Packages & Pricing')}
                subtitle={t('Sellers see changes right away. These are separate from website packages.')} />

            <section className="cca-card">
                <div className="cca-ch">
                    <div>
                        <h3>{t('Call packages (monthly)')}</h3>
                        <p>{t('Shown in step 1 of seller setup')}</p>
                    </div>
                </div>
                <div className="cca-cc">
                    <div className="cca-grid3">
                        {pkgs.map((p) => (
                            <div className="cca-pl" key={p.id}>
                                <div className="cca-row cca-spb">
                                    <b style={{ fontSize: 17 }}>{t(p.name)}</b>
                                    <Switch checked={p.isActive} label={t(p.name)}
                                        onChange={(v) => changePackage(p.id, { isActive: v })} />
                                </div>
                                <label className="cca-f" htmlFor={`cca-pkg-price-${p.id}`}>{t('Monthly fee (৳)')}</label>
                                <input id={`cca-pkg-price-${p.id}`} className="cca-inp" type="number" min="0"
                                    value={p.price} onChange={(e) => changePackage(p.id, { price: e.target.value })} />
                                <label className="cca-f" htmlFor={`cca-pkg-staff-${p.id}`}>{t('Max staff')}</label>
                                <input id={`cca-pkg-staff-${p.id}`} className="cca-inp" type="number" min="1"
                                    value={p.staffLimit} onChange={(e) => changePackage(p.id, { staffLimit: e.target.value })} />
                                <p className="cca-xs cca-mut" style={{ marginTop: 10 }}>
                                    {t('First-time total (own number): :amount', {
                                        amount: money(num(p.price) + num(set.numFee) + num(set.install)),
                                    })}
                                </p>
                                {!p.isActive ? (
                                    <div style={{ marginTop: 8 }}><Badge tone="mu">{t('Hidden from sellers')}</Badge></div>
                                ) : null}
                            </div>
                        ))}
                        <div className="cca-pl" style={{ background: 'var(--cca-muted)' }}>
                            <b style={{ fontSize: 17 }}>{t('Contact us')}</b>
                            <p className="cca-sm cca-mut" style={{ margin: '8px 0' }}>
                                {t('For 10+ staff. Requests land in Contact Leads.')}
                            </p>
                            <Badge tone="in">{t('Always on')}</Badge>
                        </div>
                    </div>
                </div>
            </section>

            <div className="cca-g2e">
                <section className="cca-card">
                    <div className="cca-ch"><div><h3>{t('Fees and rates')}</h3></div></div>
                    <div className="cca-cc">
                        <div className="cca-g2e">
                            {settingField('numFee', t('Number fee (default ৳)'))}
                            {settingField('install', t('Installation, one-time (৳)'))}
                            {settingField('rate', t('Rate per minute (৳)'))}
                            {settingField('vat', t('VAT (%)'))}
                            {settingField('minRech', t('Minimum recharge (min)'))}
                            {settingField('late', t('Default late time (min)'))}
                        </div>
                    </div>
                </section>
                <section className="cca-card">
                    <div className="cca-ch">
                        <div>
                            <h3>{t('Payment numbers')}</h3>
                            <p>{t('Sellers send money here')}</p>
                        </div>
                    </div>
                    <div className="cca-cc">
                        <label className="cca-f" htmlFor="cca-set-bkash">bKash</label>
                        <input id="cca-set-bkash" className="cca-inp" value={set.bkash || ''}
                            onChange={(e) => changeSetting('bkash', e.target.value)} />
                        <label className="cca-f" htmlFor="cca-set-nagad">Nagad</label>
                        <input id="cca-set-nagad" className="cca-inp" value={set.nagad || ''}
                            onChange={(e) => changeSetting('nagad', e.target.value)} />
                        <label className="cca-f" htmlFor="cca-set-shared">{t('Shared call number')}</label>
                        <input id="cca-set-shared" className="cca-inp" defaultValue={set.shared || ''}
                            key={set.shared || ''}
                            onBlur={(e) => changeShared(e.target.value)} />
                    </div>
                </section>
            </div>

            <div className="cca-tw">
                <div className="cca-twh">
                    <div>
                        <h3>{t('Minute packs')}</h3>
                        <div className="cca-xs cca-mut">
                            {t('Minutes = amount ÷ rate. Incoming calls are free.')}
                        </div>
                    </div>
                </div>
                <table className="cca-tbl">
                    <thead><tr>
                        <th>{t('Name')}</th><th>{t('Price (৳)')}</th><th>{t('Minutes')}</th>
                        <th>{t('Best seller')}</th><th>{t('On')}</th>
                    </tr></thead>
                    <tbody>
                        {pks.map((p) => (
                            <tr key={p.id}>
                                <td data-label={t('Name')}><b>{t(p.name)}</b></td>
                                <td data-label={t('Price (৳)')}>
                                    <input className="cca-inp cca-pack-input" type="number" min="1" value={p.amount}
                                        aria-label={`${t(p.name)} ${t('Price (৳)')}`}
                                        onChange={(e) => changePack(p.id, { amount: e.target.value })} />
                                </td>
                                <td data-label={t('Minutes')}>
                                    {rate > 0 ? d(Math.round(num(p.amount, 1) / rate)) : '—'}
                                </td>
                                <td data-label={t('Best seller')}>
                                    <Switch checked={p.isFeatured} label={`${t(p.name)} ${t('Best seller')}`}
                                        onChange={(v) => changePack(p.id, { isFeatured: v })} />
                                </td>
                                <td data-label={t('On')}>
                                    <Switch checked={p.isActive} label={`${t(p.name)} ${t('On')}`}
                                        onChange={(v) => changePack(p.id, { isActive: v })} />
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </AdminShell>
    );
}
