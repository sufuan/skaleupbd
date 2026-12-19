import { useState } from 'react';
import { Head, router, useForm } from '@inertiajs/react';
import { Check, Copy, ExternalLink, Globe, ShieldCheck, Trash2 } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { PageHeader } from '@/Components/UI/DesignSystem';
import { confirmDialog } from '@/lib/confirm';
import { t } from '@/lib/i18n';
import DomainLocked from './DomainLocked';

const DSTATUS = {
    none: ['No custom domain', 'sf-badge-neutral'],
    pending_dns: ['Waiting for DNS', 'sf-badge-warn'],
    verified: ['Verified — being connected', 'sf-badge-info'],
    active: ['Active', 'sf-badge-ok'],
};

export default function Domains({ sf = {} }) {
    const form = useForm({ custom_domain: '' });
    const [copiedKey, setCopiedKey] = useState('');
    const [label, badgeCls] = DSTATUS[sf.domainStatus] || [sf.domainStatus || 'none', 'sf-badge-neutral'];

    const copyValue = async (key, value) => {
        try {
            await navigator.clipboard?.writeText(value);
        } catch {
            // ignore clipboard failures in restricted frames
        }
        setCopiedKey(key);
        setTimeout(() => setCopiedKey((prev) => (prev === key ? '' : prev)), 1800);
    };

    const removeDomain = async () => {
        const ok = await confirmDialog(t('Remove this custom domain?'));
        if (ok) {
            router.delete('/storefront/domains', { preserveScroll: true });
        }
    };

    const dnsRows = [
        { key: 'txt', type: 'TXT', name: '_scalenow-verify', value: sf.domainTxtToken || '' },
        { key: 'a', type: 'A', name: '@', value: sf.serverIp || '' },
        { key: 'cname', type: 'CNAME', name: 'www', value: sf.cnameTarget || '' },
    ];

    return (
        <AppLayout title={t('Domains')}>
            <Head title={t('Domains')} />
            <div className="sf-page max-w-3xl">
                <PageHeader
                    title={t('Domains')}
                    subtitle={t('Manage your free Scalenow shop address and connect your own custom domain')}
                />

                {sf.domainLocked && <DomainLocked />}

                <div className="grid gap-4">
                    <section className="rounded-xl border border-[var(--line)] bg-[var(--surf)] p-5">
                        <div className="mb-2 flex items-center justify-between gap-2">
                            <div className="flex items-center gap-2">
                                <Globe size={16} className="text-[var(--pri)]" aria-hidden="true" />
                                <h2 className="text-[15.5px] font-bold text-[var(--ink)]">{t('Free subdomain')}</h2>
                            </div>
                            {sf.subdomainUrl && (
                                <span className="sf-badge sf-badge-ok">{t('Active')}</span>
                            )}
                        </div>
                        {sf.subdomainUrl ? (
                            <a
                                href={sf.subdomainUrl}
                                target="_blank"
                                rel="noreferrer"
                                className="inline-flex items-center gap-1.5 text-[15px] font-bold text-[var(--pri)] hover:underline"
                            >
                                <span>{sf.subdomainUrl}</span>
                                <ExternalLink size={14} aria-hidden="true" />
                            </a>
                        ) : (
                            <p className="text-[14px] text-[var(--mut)]">
                                {t('Not set yet — choose it in Storefront → Subdomain.')}
                            </p>
                        )}
                    </section>

                    <section className="rounded-xl border border-[var(--line)] bg-[var(--surf)] p-5">
                        <div className="mb-3 flex flex-wrap items-center justify-between gap-2 border-b border-[var(--line)] pb-3">
                            <div className="flex items-center gap-2">
                                <ShieldCheck size={16} className="text-[var(--pri)]" aria-hidden="true" />
                                <h2 className="text-[15.5px] font-bold text-[var(--ink)]">{t('Your own domain')}</h2>
                            </div>
                            <span className={`sf-badge ${badgeCls}`}>{t(label)}</span>
                        </div>

                        {sf.domainLocked && !sf.customDomain ? (
                            <p className="text-[14px] text-[var(--mut)]">
                                {t('Custom domains unlock together with your free shop address — after your first pack payment is confirmed.')}
                            </p>
                        ) : !sf.customDomain ? (
                            <form
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    form.post('/storefront/domains', { preserveScroll: true });
                                }}
                                className="grid gap-3"
                            >
                                <p className="text-[14px] text-[var(--mut)]">
                                    {t('Connect a domain you own (e.g. yourshop.com). You keep your nameservers and email as they are — you only add three DNS records.')}
                                </p>
                                <label className="text-[13px] font-semibold text-[var(--ink)]">{t('Domain name')}</label>
                                <div className="flex flex-wrap gap-2">
                                    <input
                                        className="sn-input sn-mono min-w-[220px] flex-1"
                                        placeholder="yourshop.com"
                                        value={form.data.custom_domain}
                                        onChange={(e) => form.setData('custom_domain', e.target.value.toLowerCase())}
                                        required
                                    />
                                    <button type="submit" className="sn-btn sn-btn-pri" disabled={form.processing}>
                                        {form.processing ? t('Connecting…') : t('Connect domain')}
                                    </button>
                                </div>
                            </form>
                        ) : (
                            <div className="grid gap-4">
                                <div className="text-[16px] font-bold text-[var(--ink)] sn-mono">{sf.customDomain}</div>
                                <p className="text-[14px] text-[var(--mut)]">
                                    {t('Add these records at your domain registrar, then press Verify. DNS usually updates in minutes, sometimes a few hours (up to 48 hours).')}
                                </p>

                                <div className="overflow-x-auto rounded-lg border border-[var(--line)]">
                                    <table className="w-full min-w-[480px] border-collapse text-left text-[13.5px]">
                                        <thead>
                                            <tr className="border-b border-[var(--line)] bg-[var(--surf2)] text-[12px] uppercase tracking-wide text-[var(--mut)]">
                                                <th className="px-3 py-2.5">{t('Type')}</th>
                                                <th className="px-3 py-2.5">{t('Name')}</th>
                                                <th className="px-3 py-2.5">{t('Value')}</th>
                                                <th className="px-3 py-2.5 text-right">{t('Copy')}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {dnsRows.map((row) => (
                                                <tr key={row.key} className="border-b border-[var(--line)] last:border-b-0">
                                                    <td className="px-3 py-2.5 font-bold text-[var(--ink)]">{row.type}</td>
                                                    <td className="px-3 py-2.5 sn-mono text-[var(--ink)]">{row.name}</td>
                                                    <td className="px-3 py-2.5 sn-mono break-all text-[var(--mut)]">{row.value}</td>
                                                    <td className="px-3 py-2.5 text-right">
                                                        <button
                                                            type="button"
                                                            className="sn-btn sn-btn-sm"
                                                            onClick={() => copyValue(row.key, row.value)}
                                                        >
                                                            {copiedKey === row.key ? <Check size={13} aria-hidden="true" /> : <Copy size={13} aria-hidden="true" />}
                                                            <span>{copiedKey === row.key ? t('Copied') : t('Copy')}</span>
                                                        </button>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>

                                <div className="flex flex-wrap items-center gap-2.5">
                                    {sf.domainStatus === 'pending_dns' && (
                                        <button
                                            type="button"
                                            className="sn-btn sn-btn-pri"
                                            onClick={() => router.post('/storefront/domains/verify', {}, { preserveScroll: true })}
                                        >
                                            {t('Verify DNS')}
                                        </button>
                                    )}
                                    {sf.domainStatus === 'verified' && (
                                        <span className="text-[14px] text-[var(--ink)]">
                                            {t('Verified. Our team is connecting your domain and its SSL certificate — this can take a few hours.')}
                                        </span>
                                    )}
                                    {sf.domainStatus === 'active' && (
                                        <span className="text-[14px] text-[var(--ink)]">
                                            {t('Live at')}{' '}
                                            <a
                                                href={sf.customDomainUrl}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="inline-flex items-center gap-1 font-bold text-[var(--pri)] hover:underline"
                                            >
                                                <span>{sf.customDomainUrl}</span>
                                                <ExternalLink size={13} aria-hidden="true" />
                                            </a>
                                        </span>
                                    )}
                                    <button type="button" className="sn-btn" onClick={removeDomain}>
                                        <Trash2 size={14} aria-hidden="true" />
                                        <span>{t('Remove domain')}</span>
                                    </button>
                                </div>
                            </div>
                        )}
                    </section>
                </div>
            </div>
        </AppLayout>
    );
}
