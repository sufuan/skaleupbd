import { Link } from '@inertiajs/react';
import CallCenterShell from '@/Components/CallCenter/CallCenterShell';
import { Badge, Card, EmptyState, PageHeader } from '@/Components/CallCenter/Primitives';
import { t } from '@/lib/i18n';

const STEPS = [
    ['1', 'Owner activates a Call Center package', 'Choose minutes and staff seats in Call Center setup.'],
    ['2', 'Number and extensions are assigned', 'Each staff member receives a ready browser phone extension.'],
    ['3', 'Start confirming orders from the browser', 'Dial directly, track outcomes, and review missed callbacks.'],
];

export default function Inactive() {
    return (
        <CallCenterShell title={t('Call Center')} shell={{ is_owner: false, setup_done: false }}>
            <PageHeader
                title={t('Call Center')}
                subtitle={t('Browser calling and order confirmation desk')}
                action={<Badge tone="wr">{t('Pending setup')}</Badge>}
            />
            <div className="cc2-grid2">
                <Card>
                    <EmptyState
                        icon="lock"
                        title={t('Not active yet')}
                        description={t('You can start working once the owner finishes call setup.')}
                    />
                    <div className="cc2-row" style={{ justifyContent: 'center', marginTop: 12, flexWrap: 'wrap', gap: 8 }}>
                        <Link href="/dashboard" className="cc2-btn out">
                            {t('Back to Dashboard')}
                        </Link>
                        <Link href="/orders" className="cc2-btn">
                            {t('Open Orders')}
                        </Link>
                    </div>
                </Card>
                <Card title={t('How activation works')} description={t('No action is needed from staff right now.')}>
                    {STEPS.map(([step, title, desc]) => (
                        <div key={step} className="cc2-li" style={{ alignItems: 'flex-start', gap: 10 }}>
                            <Badge tone="in">{step}</Badge>
                            <div style={{ flex: 1 }}>
                                <b>{t(title)}</b>
                                <div className="cc2-xs cc2-mut" style={{ marginTop: 2 }}>{t(desc)}</div>
                            </div>
                        </div>
                    ))}
                </Card>
            </div>
        </CallCenterShell>
    );
}
