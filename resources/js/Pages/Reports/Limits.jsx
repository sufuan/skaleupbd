import React from 'react';
import { Head, Link } from '@inertiajs/react';
import { ArrowRight, Settings, MessageSquare, CreditCard, Info } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';

export default function LimitsReport() {
    return (
        <AppLayout title={t('Limits & balances')}>
            <Head title={t('Limits & balances')} />

            <div className="fin-page">
                <header className="fin-head">
                    <div>
                        <h1>{t('Limits & balances moved')}</h1>
                        <p className="muted">
                            {t('Points, SMS credits, and shop limits now live in their own dedicated screens so nothing gets mixed up.')}
                        </p>
                    </div>
                </header>

                <div className="fin-rule-note">
                    <Info size={15} strokeWidth={2} aria-hidden="true" />
                    <span>
                        {t('Scalenow points and SMS credits are tracked separately from your shop cash and Profit & Loss.')}
                    </span>
                </div>

                <section className="fin-kpi-grid fin-kpi-3">
                    <Link href="/billing" className="card fin-kpi-card">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Points & Billing')}</span>
                            <CreditCard size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-title-sm">{t('Check points left & top up')}</div>
                        <div className="fin-kpi-meta">
                            <span>{t('Open billing')}</span>
                            <ArrowRight size={13} style={{ display: 'inline', marginLeft: 4 }} />
                        </div>
                    </Link>

                    <Link href="/marketing/sms" className="card fin-kpi-card">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('SMS Balance')}</span>
                            <MessageSquare size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-title-sm">{t('SMS credits & campaign logs')}</div>
                        <div className="fin-kpi-meta">
                            <span>{t('Open SMS')}</span>
                            <ArrowRight size={13} style={{ display: 'inline', marginLeft: 4 }} />
                        </div>
                    </Link>

                    <Link href="/settings" className="card fin-kpi-card">
                        <div className="fin-kpi-top">
                            <span className="fin-kpi-label">{t('Shop Settings')}</span>
                            <Settings size={17} strokeWidth={2} />
                        </div>
                        <div className="fin-kpi-title-sm">{t('Shop limits & preferences')}</div>
                        <div className="fin-kpi-meta">
                            <span>{t('Open settings')}</span>
                            <ArrowRight size={13} style={{ display: 'inline', marginLeft: 4 }} />
                        </div>
                    </Link>
                </section>
            </div>
        </AppLayout>
    );
}
