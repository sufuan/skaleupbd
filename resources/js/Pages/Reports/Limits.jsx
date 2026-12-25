import React from 'react';
import { Head, Link } from '@inertiajs/react';
import { ArrowRight, Settings, MessageSquare, CreditCard, Info } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { Card, CardContent } from '@/Components/shadcn/card';
import { Alert, AlertDescription } from '@/Components/shadcn/alert';
import { ReportsShell } from './parts';

export default function LimitsReport() {
    return (
        <AppLayout title={t('Limits & balances')}>
            <Head title={t('Limits & balances')} />

            <ReportsShell
                title="Limits & balances moved"
                sub="Points, SMS credits, and shop limits now live in their own dedicated screens so nothing gets mixed up."
                base="/reports/limits"
                dateBasis="snapshot"
                hideDatePicker
            >
                <Alert variant="info">
                    <Info className="h-4 w-4 text-primary shrink-0 mt-0.5" />
                    <AlertDescription>
                        {t('Scalenow points and SMS credits are tracked separately from your shop cash and Profit & Loss.')}
                    </AlertDescription>
                </Alert>

                <div className="grid grid-cols-1 md:grid-cols-3 gap-3.5">
                    <Link href="/billing">
                        <Card className="h-full transition-shadow hover:shadow-md">
                            <CardContent className="p-5 space-y-2">
                                <div className="flex items-center justify-between text-xs text-muted-foreground">
                                    <span>{t('Points & Billing')}</span>
                                    <CreditCard className="h-4 w-4 text-primary" />
                                </div>
                                <div className="text-base font-bold text-foreground">{t('Check points left & top up')}</div>
                                <div className="text-xs text-primary font-medium inline-flex items-center gap-1">
                                    <span>{t('Open billing')}</span>
                                    <ArrowRight className="h-3.5 w-3.5" />
                                </div>
                            </CardContent>
                        </Card>
                    </Link>

                    <Link href="/marketing/sms">
                        <Card className="h-full transition-shadow hover:shadow-md">
                            <CardContent className="p-5 space-y-2">
                                <div className="flex items-center justify-between text-xs text-muted-foreground">
                                    <span>{t('SMS Balance')}</span>
                                    <MessageSquare className="h-4 w-4 text-primary" />
                                </div>
                                <div className="text-base font-bold text-foreground">{t('SMS credits & campaign logs')}</div>
                                <div className="text-xs text-primary font-medium inline-flex items-center gap-1">
                                    <span>{t('Open SMS')}</span>
                                    <ArrowRight className="h-3.5 w-3.5" />
                                </div>
                            </CardContent>
                        </Card>
                    </Link>

                    <Link href="/settings">
                        <Card className="h-full transition-shadow hover:shadow-md">
                            <CardContent className="p-5 space-y-2">
                                <div className="flex items-center justify-between text-xs text-muted-foreground">
                                    <span>{t('Shop Settings')}</span>
                                    <Settings className="h-4 w-4 text-primary" />
                                </div>
                                <div className="text-base font-bold text-foreground">{t('Shop limits & preferences')}</div>
                                <div className="text-xs text-primary font-medium inline-flex items-center gap-1">
                                    <span>{t('Open settings')}</span>
                                    <ArrowRight className="h-3.5 w-3.5" />
                                </div>
                            </CardContent>
                        </Card>
                    </Link>
                </div>
            </ReportsShell>
        </AppLayout>
    );
}
