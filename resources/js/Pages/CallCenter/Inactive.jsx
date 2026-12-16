import CallCenterShell from '@/Components/CallCenter/CallCenterShell';
import { Card, EmptyState, PageHeader } from '@/Components/CallCenter/Primitives';
import { t } from '@/lib/i18n';

export default function Inactive() {
    return (
        <CallCenterShell title={t('Call Center')} shell={{ is_owner: false, setup_done: false }}>
            <PageHeader title={t('Call Center')} />
            <Card>
                <EmptyState
                    icon="lock"
                    title={t('Not active yet')}
                    description={t('You can start working once the owner finishes call setup.')}
                />
            </Card>
        </CallCenterShell>
    );
}
