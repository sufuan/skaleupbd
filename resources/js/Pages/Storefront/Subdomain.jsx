import { useEffect, useRef, useState } from 'react';
import { Head, useForm } from '@inertiajs/react';
import { CheckCircle2, ExternalLink, Globe, Loader2, Save, XCircle } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { PageHeader } from '@/Components/UI/DesignSystem';
import { t } from '@/lib/i18n';
import DomainLocked from './DomainLocked';

export default function Subdomain({ sf = {} }) {
    const form = useForm({ subdomain: sf.subdomain || '' });
    const [check, setCheck] = useState(null);
    const timer = useRef(null);

    useEffect(() => {
        const slug = (form.data.subdomain || '').trim().toLowerCase();
        if (!slug || slug === (sf.subdomain || '')) {
            setCheck(null);
            return undefined;
        }
        setCheck({ state: 'checking', message: 'Checking…' });
        clearTimeout(timer.current);
        timer.current = setTimeout(async () => {
            try {
                const res = await fetch(`/storefront/availability?slug=${encodeURIComponent(slug)}`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                setCheck(await res.json());
            } catch {
                setCheck({ state: 'invalid', message: 'Could not check. Try again.' });
            }
        }, 450);
        return () => clearTimeout(timer.current);
    }, [form.data.subdomain, sf.subdomain]);

    const submit = (e) => {
        e.preventDefault();
        form.post('/storefront/subdomain', { preserveScroll: true });
    };

    const statusToneClass = check?.state === 'available'
        ? 'sf-txt-ok'
        : check?.state === 'checking'
            ? 'text-[var(--mut)]'
            : 'sf-txt-danger';

    const renderStatusIcon = () => {
        if (!check) return null;
        if (check.state === 'available') return <CheckCircle2 size={15} aria-hidden="true" />;
        if (check.state === 'checking') return <Loader2 size={15} className="animate-spin" aria-hidden="true" />;
        return <XCircle size={15} aria-hidden="true" />;
    };

    return (
        <AppLayout title={t('Subdomain')}>
            <Head title={t('Subdomain')} />
            <div className="sf-page max-w-2xl">
                <PageHeader
                    title={t('Shop address')}
                    subtitle={t('Your free Scalenow storefront link that works immediately even before adding a custom domain')}
                />

                {sf.domainLocked ? (
                    <div className="grid gap-4">
                        <DomainLocked />
                        <section className="rounded-xl border border-[var(--line)] bg-[var(--surf)] p-5">
                            <p className="text-[14.5px] leading-relaxed text-[var(--mut)]">
                                {t('Once your first pack payment is confirmed, you can choose your free shop address here — yourname.')}
                                {sf.platformDomain}
                                {t(' — and connect your own domain too.')}
                            </p>
                        </section>
                    </div>
                ) : (
                    <section className="grid gap-4 rounded-xl border border-[var(--line)] bg-[var(--surf)] p-5">
                        <div className="flex items-center gap-2 border-b border-[var(--line)] pb-3">
                            <Globe size={17} className="text-[var(--pri)]" aria-hidden="true" />
                            <h2 className="text-[15.5px] font-bold text-[var(--ink)]">{t('Free subdomain')}</h2>
                        </div>

                        <p className="text-[14px] leading-relaxed text-[var(--mut)]">
                            {t('This is your free shop address. Customers open it to see your storefront and order. It keeps working even after you connect your own domain.')}
                        </p>

                        <form onSubmit={submit} className="grid gap-3">
                            <label className="text-[13px] font-semibold text-[var(--ink)]">{t('Subdomain')}</label>
                            <div className="flex flex-wrap items-center gap-2">
                                <input
                                    className="sn-input sn-mono min-w-[180px] flex-1 font-semibold"
                                    placeholder="yourshop"
                                    value={form.data.subdomain}
                                    onChange={(e) => form.setData('subdomain', e.target.value.toLowerCase().replace(/[^a-z0-9-]/g, ''))}
                                    maxLength={30}
                                    required
                                />
                                <span className="rounded-lg border border-[var(--line)] bg-[var(--surf2)] px-3 py-2 text-[14px] font-medium text-[var(--mut)] sn-mono">
                                    .{sf.platformDomain}
                                </span>
                            </div>

                            {check && (
                                <div
                                    className={`inline-flex items-center gap-1.5 text-[14px] font-semibold ${statusToneClass}`}
                                    data-availability={check.state}
                                >
                                    {renderStatusIcon()}
                                    <span>{t(check.message)}</span>
                                </div>
                            )}

                            <p className="text-[13px] text-[var(--mut)]">
                                {t('3–30 characters: lowercase letters, numbers and hyphens. Brand and platform names are reserved.')}
                            </p>

                            <div>
                                <button
                                    type="submit"
                                    className="sn-btn sn-btn-pri"
                                    disabled={form.processing || (check && check.state !== 'available' && form.data.subdomain !== sf.subdomain)}
                                >
                                    <Save size={15} aria-hidden="true" />
                                    <span>{form.processing ? t('Saving…') : t('Save address')}</span>
                                </button>
                            </div>
                        </form>

                        {sf.subdomainUrl && (
                            <div className="border-t border-[var(--line)] pt-3 text-[14.5px] text-[var(--ink)]">
                                {t('Live address:')}{' '}
                                <a
                                    href={sf.subdomainUrl}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="inline-flex items-center gap-1 font-bold text-[var(--pri)] hover:underline"
                                >
                                    <span>{sf.subdomainUrl}</span>
                                    <ExternalLink size={13} aria-hidden="true" />
                                </a>
                            </div>
                        )}
                    </section>
                )}
            </div>
        </AppLayout>
    );
}
