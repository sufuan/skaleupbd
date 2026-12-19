import { useMemo, useRef, useState } from 'react';
import { t } from '@/lib/i18n';
import { ago, d } from '@/Components/CallCenter/helpers';
import AdminShell, { Badge, Empty, PageHeader, Stat, Tabs, useWrite } from './AdminShell';

const STATUS = {
    new: ['New', 'in'],
    contacted: ['Contacted', 'wr'],
    closed: ['Closed', 'mu'],
};

function LeadRow({ lead }) {
    const [note, setNote] = useState(lead.note || '');
    const [savingState, setSavingState] = useState('');
    const write = useWrite();
    const timer = useRef(null);
    const [label, tone] = STATUS[lead.status] || [lead.status, 'mu'];

    const setStatus = (status) => write('post',
        `/admin/call-center/contact-leads/${lead.id}/status`, { status }, { toast: 'Updated' });

    const saveNote = (value) => {
        setNote(value);
        setSavingState('saving');
        clearTimeout(timer.current);
        timer.current = setTimeout(() => {
            write('put', `/admin/call-center/contact-leads/${lead.id}/note`, { note: value }, { toast: 'Saved' });
            setSavingState('saved');
            setTimeout(() => setSavingState(''), 1600);
        }, 400);
    };

    return (
        <div className="cca-cc" style={{ borderBottom: '1px solid var(--cca-bd)' }}>
            <div className="cca-row cca-spb" style={{ alignItems: 'flex-start', gap: 12, flexWrap: 'wrap' }}>
                <div style={{ flex: '1 1 260px', minWidth: 0 }}>
                    <div className="cca-row" style={{ gap: 8, flexWrap: 'wrap' }}>
                        <b>{lead.name}</b>
                        <Badge tone={tone}>{t(label)}</Badge>
                        {savingState === 'saving' ? <span className="cca-xs cca-mut">{t('Saving…')}</span> : null}
                        {savingState === 'saved' ? <span className="cca-xs" style={{ color: 'var(--cca-ok)' }}>{t('Saved')}</span> : null}
                    </div>
                    <div className="cca-sm cca-mut" style={{ marginTop: 2, fontVariantNumeric: 'tabular-nums' }}>
                        <a href={`tel:${lead.phone}`} style={{ color: 'inherit', fontWeight: 600 }}>{lead.phone}</a>
                        {' · '}
                        {ago(lead.agoMin)}
                    </div>
                    <input
                        className="cca-inp cca-lead-note"
                        style={{ marginTop: 8, width: '100%', maxWidth: 460 }}
                        value={note}
                        placeholder={t('Add follow-up note...')}
                        onChange={(e) => saveNote(e.target.value)}
                    />
                </div>
                <div className="cca-row" style={{ gap: 6, flexWrap: 'wrap' }}>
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
    const [query, setQuery] = useState('');

    const summary = useMemo(() => ({
        newCount: leads.filter((l) => l.status === 'new').length,
        contactedCount: leads.filter((l) => l.status === 'contacted').length,
        closedCount: leads.filter((l) => l.status === 'closed').length,
        total: leads.length,
    }), [leads]);

    const rows = useMemo(() => {
        const q = query.trim().toLowerCase();
        return leads.filter((l) => {
            if (filter !== 'all' && l.status !== filter) return false;
            if (!q) return true;
            return String(l.name || '').toLowerCase().includes(q)
                || String(l.phone || '').toLowerCase().includes(q)
                || String(l.note || '').toLowerCase().includes(q);
        });
    }, [leads, filter, query]);

    return (
        <AdminShell page="leads" counts={counts}>
            <PageHeader
                title={t('Contact Leads')}
                subtitle={t('Sellers wanting a custom package for 10+ staff')}
                action={(
                    <Tabs
                        value={filter}
                        onChange={setFilter}
                        items={[
                            ['new', `${t('New')} (${d(summary.newCount)})`],
                            ['contacted', `${t('Contacted')} (${d(summary.contactedCount)})`],
                            ['closed', `${t('Closed')} (${d(summary.closedCount)})`],
                            ['all', `${t('All')} (${d(summary.total)})`],
                        ]}
                    />
                )}
            />

            <div className="cca-grid4" style={{ marginBottom: 14 }}>
                <Stat label={t('New')} icon="msg" value={d(summary.newCount)} footer={t('Awaiting callback')} />
                <Stat label={t('Contacted')} icon="phone" value={d(summary.contactedCount)} footer={t('In discussion')} />
                <Stat label={t('Closed')} icon="check" value={d(summary.closedCount)} footer={t('Completed')} />
                <Stat label={t('Total leads')} icon="users" value={d(summary.total)} footer={t('Custom requests')} />
            </div>

            <div className="cca-card" style={{ padding: 12, marginBottom: 12 }}>
                <input
                    type="search"
                    className="cca-inp"
                    style={{ width: '100%', maxWidth: 380 }}
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    placeholder={t('Search lead name, phone, or note...')}
                />
            </div>

            <section className="cca-card" style={{ padding: 0, overflow: 'hidden' }}>
                {rows.length === 0
                    ? <Empty icon="msg" title={t('No requests')} />
                    : rows.map((lead) => <LeadRow key={lead.id} lead={lead} />)}
            </section>
        </AdminShell>
    );
}
