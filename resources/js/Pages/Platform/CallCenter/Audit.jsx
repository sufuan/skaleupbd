import { t } from '@/lib/i18n';
import { ago } from '@/Components/CallCenter/helpers';
import AdminShell, { Empty, PageHeader } from './AdminShell';

export default function Audit({ counts = {}, entries = [] }) {
    return (
        <AdminShell page="audit" counts={counts}>
            <PageHeader title={t('Activity Log')}
                subtitle={t('Record of every admin action')} />
            <section className="cca-card" style={{ padding: 0, overflow: 'hidden' }}>
                {entries.length === 0 ? <Empty icon="log" title={t('Nothing yet')} /> : entries.map((e) => (
                    <div key={e.id} className="cca-row cca-spb"
                        style={{ padding: '12px 20px', borderBottom: '1px solid var(--cca-bd)' }}>
                        <span>{e.text}</span>
                        <span className="cca-xs cca-mut">{e.who} · {ago(e.agoMin)}</span>
                    </div>
                ))}
            </section>
        </AdminShell>
    );
}
