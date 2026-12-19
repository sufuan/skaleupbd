import { useMemo, useState } from 'react';
import { t } from '@/lib/i18n';
import { ago } from '@/Components/CallCenter/helpers';
import AdminShell, { Empty, PageHeader } from './AdminShell';

export default function Audit({ counts = {}, entries = [] }) {
    const [q, setQ] = useState('');
    const rows = useMemo(() => {
        const needle = q.trim().toLowerCase();
        if (!needle) return entries;
        return entries.filter((e) => (
            (e.text || '').toLowerCase().includes(needle)
            || (e.who || '').toLowerCase().includes(needle)
        ));
    }, [entries, q]);

    return (
        <AdminShell page="audit" counts={counts}>
            <PageHeader
                title={t('Activity Log')}
                subtitle={t('Record of every admin action')}
                action={(
                    <input
                        className="cca-inp cca-search"
                        value={q}
                        placeholder={t('Filter actions…')}
                        aria-label={t('Filter actions')}
                        onChange={(e) => setQ(e.target.value)}
                    />
                )}
            />
            <section className="cca-card" style={{ padding: 0, overflow: 'hidden' }}>
                {rows.length === 0 ? <Empty icon="log" title={t('Nothing yet')} /> : rows.map((e) => (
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
