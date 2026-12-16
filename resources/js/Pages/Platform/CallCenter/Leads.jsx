import { useRef, useState } from 'react';
import { t } from '@/lib/i18n';
import { ago } from '@/Components/CallCenter/helpers';
import AdminShell, { Badge, Empty, PageHeader, Tabs, useWrite } from './AdminShell';

const STATUS = {
    new: ['New', 'in'],
    contacted: ['Contacted', 'wr'],
    closed: ['Closed', 'mu'],
};

function LeadRow({ lead }) {
    const [note, setNote] = useState(lead.note || '');
    const write = useWrite();
    const timer = useRef(null);
    const [label, tone] = STATUS[lead.status] || [lead.status, 'mu'];

    const setStatus = (status) => write('post',
        `/admin/call-center/contact-leads/${lead.id}/status`, { status }, { toast: 'Updated' });

    const saveNote = (value) => {
        setNote(value);
        clearTimeout(timer.current);
        timer.current = setTimeout(() => write('put',
            `/admin/call-center/contact-leads/${lead.id}/note`, { note: value }, { toast: 'Saved' }), 400);
    };

    return (
        <div className="cca-cc" style={{ borderBottom: '1px solid var(--cca-bd)' }}>
            <div className="cca-row cca-spb" style={{ alignItems: 'flex-start' }}>
                <div>
                    <div className="cca-row" style={{ gap: 8 }}>
                        <b>{lead.name}</b>
                        <Badge tone={tone}>{t(label)}</Badge>
                    </div>
                    <div className="cca-sm cca-mut">{lead.phone} · {ago(lead.agoMin)}</div>
                    <input className="cca-inp cca-lead-note" value={note} placeholder={t('Add note')}
                        onChange={(e) => saveNote(e.target.value)} />
                </div>
                <div className="cca-row" style={{ gap: 6 }}>
                    {lead.status === 'new' ? (
                        <button type="button" className="cca-btn cca-s" onClick={() => setStatus('contacted')}>
                            {t('Mark contacted')}
                        </button>
                    ) : null}
                    {lead.status !== 'closed' ? (
                        <button type="button" className="cca-btn cca-out cca-s" onClick={() => setStatus('closed')}>
                            {t('Close lead')}
                        </button>
                    ) : (
                        <button type="button" className="cca-btn cca-out cca-s" onClick={() => setStatus('new')}>
                            {t('Reopen')}
                        </button>
                    )}
                </div>
            </div>
        </div>
    );
}

export default function Leads({ counts = {}, leads = [] }) {
    const [filter, setFilter] = useState('new');
    const rows = leads.filter((l) => filter === 'all' || l.status === filter);
    return (
        <AdminShell page="leads" counts={counts}>
            <PageHeader title={t('Contact Leads')}
                subtitle={t('Sellers wanting a custom package for 10+ staff')}
                action={(
                    <Tabs value={filter} onChange={setFilter} items={[
                        ['new', t('New')], ['contacted', t('Contacted')],
                        ['closed', t('Closed')], ['all', t('All')],
                    ]} />
                )} />
            <section className="cca-card" style={{ padding: 0, overflow: 'hidden' }}>
                {rows.length === 0
                    ? <Empty icon="msg" title={t('No requests')} />
                    : rows.map((lead) => <LeadRow key={lead.id} lead={lead} />)}
            </section>
        </AdminShell>
    );
}
