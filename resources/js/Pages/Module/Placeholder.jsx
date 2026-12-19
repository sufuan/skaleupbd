import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, Construction } from 'lucide-react';

export default function ModulePlaceholder({ title }) {
    const label = title || t('Module');

    return (
        <AppLayout>
            <Head title={label} />
            <h1 className="page-h">{label}</h1>
            <div
                className="card"
                style={{
                    textAlign: 'center',
                    padding: '56px 22px',
                    maxWidth: 560,
                    margin: '18px auto 0',
                    background: 'var(--card)',
                    border: '1px solid var(--line)',
                    borderRadius: 16,
                }}
            >
                <div
                    style={{
                        width: 52,
                        height: 52,
                        borderRadius: 14,
                        background: 'var(--sn-acc-soft)',
                        color: 'var(--sn-acc)',
                        display: 'inline-flex',
                        alignItems: 'center',
                        justifyContent: 'center',
                        marginBottom: 14,
                    }}
                >
                    <Construction size={24} />
                </div>
                <h2 style={{ margin: 0, fontSize: 19, fontWeight: 800, color: 'var(--ink)' }}>
                    {t('Module is not developed yet')}
                </h2>
                <p className="mut" style={{ marginTop: 8, fontSize: 13.5, lineHeight: 1.55 }}>
                    {t('Coming Soon')}
                </p>
                <div style={{ marginTop: 22 }}>
                    <Link
                        href="/dashboard"
                        className="btn pri"
                        style={{ display: 'inline-flex', alignItems: 'center', gap: 6 }}
                    >
                        <ArrowLeft size={15} />
                        <span>{t('Back to Dashboard')}</span>
                    </Link>
                </div>
            </div>
        </AppLayout>
    );
}
