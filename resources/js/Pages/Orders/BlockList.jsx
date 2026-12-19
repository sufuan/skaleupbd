import { useMemo, useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Ban, Globe, Plus, Search, ShieldOff, Smartphone, Trash2, X } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { EmptyState, PageHeader } from '@/Components/UI/DesignSystem';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import { CopyButton, fmtInt } from './ui';

const TABS = [
    { key: 'all', label: 'All Blocks', icon: ShieldOff },
    { key: 'phone', label: 'Phone Numbers', icon: Ban },
    { key: 'ip', label: 'IP Addresses', icon: Globe },
    { key: 'device', label: 'Devices', icon: Smartphone },
];

export default function BlockList({ blocks = [] }) {
    const [activeTab, setActiveTab] = useState('all');
    const [search, setSearch] = useState('');
    const [modalOpen, setModalOpen] = useState(false);

    // Exact 4 contract useForm fields: type, value, reason, expires_days
    const form = useForm({
        type: 'phone',
        value: '',
        reason: '',
        expires_days: '',
    });

    const safeBlocks = useMemo(() => (Array.isArray(blocks) ? blocks : []), [blocks]);

    const counts = useMemo(() => {
        const c = { all: safeBlocks.length, phone: 0, ip: 0, device: 0, expired: 0 };
        for (const b of safeBlocks) {
            if (b.type === 'phone') c.phone++;
            else if (b.type === 'ip') c.ip++;
            else if (b.type === 'device') c.device++;
            if (b.expired === true) c.expired++;
        }
        return c;
    }, [safeBlocks]);

    const visibleBlocks = useMemo(() => {
        const term = search.trim().toLowerCase();
        return safeBlocks.filter((b) => {
            if (activeTab !== 'all' && b.type !== activeTab) return false;
            if (!term) return true;
            return [b.value, b.reason, b.added_by, b.type]
                .filter(Boolean)
                .some((v) => String(v).toLowerCase().includes(term));
        });
    }, [safeBlocks, activeTab, search]);

    const submitAdd = (e) => {
        e.preventDefault();
        form.post('/orders/block-list', {
            preserveScroll: true,
            onSuccess: () => {
                form.reset('value', 'reason', 'expires_days');
                setModalOpen(false);
            },
        });
    };

    const unblock = (b) => {
        router.delete(`/orders/block-list/${b.id}`, { preserveScroll: true });
    };

    const cleanup = () => {
        router.post('/orders/block-list/cleanup', {}, { preserveScroll: true });
    };

    return (
        <AppLayout title={t('Order Block List')}>
            <Head title={t('Order Block List')} />
            <div className="ord-pg">
                <PageHeader
                    title={t('Order Block List')}
                    subtitle={t('Block repeat fake buyers by phone number, IP address, or device fingerprint')}
                    action={
                        <>
                            <button type="button" className="sn-btn" onClick={cleanup}>
                                <Trash2 size={14} aria-hidden="true" />
                                <span>{t('Clean Expired')} ({fmtInt(counts.expired)})</span>
                            </button>
                            <button type="button" className="sn-btn sn-btn-pri" onClick={() => setModalOpen(true)}>
                                <Plus size={15} strokeWidth={2.2} aria-hidden="true" />
                                <span>{t('Add Block')}</span>
                            </button>
                        </>
                    }
                />

                {/* Tabs + Counts */}
                <div className="ord-tabs" role="tablist" aria-label={t('Block categories')}>
                    {TABS.map((tb) => {
                        const Icon = tb.icon;
                        const active = activeTab === tb.key;
                        return (
                            <button
                                key={tb.key}
                                type="button"
                                role="tab"
                                aria-selected={active}
                                className={`ord-tab ${active ? 'is-act' : ''}`}
                                onClick={() => setActiveTab(tb.key)}
                            >
                                <Icon size={13} aria-hidden="true" />
                                <span>{t(tb.label)}</span>
                                <span className="ord-tab-cnt sn-num">{fmtInt(counts[tb.key] || 0)}</span>
                            </button>
                        );
                    })}
                </div>

                {/* Search */}
                <div className="ord-toolbar">
                    <div className="ord-toolbar-row">
                        <div className="ord-search-wrap">
                            <Search size={15} className="ord-search-ic" aria-hidden="true" />
                            <input
                                type="search"
                                className="sn-input ord-search-inp"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder={t('Search blocked phone, IP, device ID, or reason...')}
                            />
                        </div>
                        {search && (
                            <button type="button" className="sn-btn" onClick={() => setSearch('')}>
                                {t('Clear')}
                            </button>
                        )}
                    </div>
                </div>

                {/* Block List Table + Mobile Cards */}
                <div className="ord-table-card">
                    {visibleBlocks.length === 0 ? (
                        <EmptyState
                            icon={ShieldOff}
                            title={t('No blocked entries found')}
                            description={t('Add suspicious phones, IPs, or devices to prevent fake orders automatically.')}
                            action={
                                <button type="button" className="sn-btn sn-btn-pri" onClick={() => setModalOpen(true)}>
                                    {t('Add Block')}
                                </button>
                            }
                        />
                    ) : (
                        <>
                            <div className="ord-table-wrap">
                                <table className="ord-tbl">
                                    <thead>
                                        <tr>
                                            <th>{t('Type')}</th>
                                            <th>{t('Blocked Value')}</th>
                                            <th>{t('Reason')}</th>
                                            <th>{t('Added By')}</th>
                                            <th>{t('Blocked At')}</th>
                                            <th>{t('Expiry')}</th>
                                            <th style={{ textAlign: 'right' }}>{t('Actions')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {visibleBlocks.map((b) => (
                                            <tr key={b.id}>
                                                <td>
                                                    <span className="ord-chip">
                                                        {b.type === 'ip' ? t('IP') : b.type === 'device' ? t('Device') : t('Phone')}
                                                    </span>
                                                </td>
                                                <td>
                                                    <div className="ord-inv-row">
                                                        <strong className="sn-mono">{toLocaleDigits(String(b.value ?? ''))}</strong>
                                                        <CopyButton value={b.value} label={t('Copy value')} />
                                                    </div>
                                                </td>
                                                <td>{b.reason || '—'}</td>
                                                <td>{b.added_by || '—'}</td>
                                                <td className="ord-sub sn-num">{toLocaleDigits(b.blocked_at || '—')}</td>
                                                <td>
                                                    {b.expired === true ? (
                                                        <span className="ord-chip is-bad">{t('Expired')}</span>
                                                    ) : b.expires ? (
                                                        <span className="ord-chip is-warn sn-num">{toLocaleDigits(b.expires)}</span>
                                                    ) : (
                                                        <span className="ord-chip is-ok">{t('Permanent')}</span>
                                                    )}
                                                </td>
                                                <td>
                                                    <div className="ord-acts">
                                                        <button
                                                            type="button"
                                                            className="ord-act-btn is-del"
                                                            onClick={() => unblock(b)}
                                                        >
                                                            <Trash2 size={12} aria-hidden="true" />
                                                            <span>{t('Unblock')}</span>
                                                        </button>
                                                    </div>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            <div className="ord-mobile-list">
                                {visibleBlocks.map((b) => (
                                    <article key={b.id} className="ord-mcard">
                                        <div className="ord-mcard-top">
                                            <div className="ord-inv-row">
                                                <strong className="sn-mono">{toLocaleDigits(String(b.value ?? ''))}</strong>
                                                <CopyButton value={b.value} label={t('Copy value')} />
                                            </div>
                                            {b.expired === true ? (
                                                <span className="ord-chip is-bad">{t('Expired')}</span>
                                            ) : b.expires ? (
                                                <span className="ord-chip is-warn sn-num">{toLocaleDigits(b.expires)}</span>
                                            ) : (
                                                <span className="ord-chip is-ok">{t('Permanent')}</span>
                                            )}
                                        </div>
                                        <div className="ord-sub" style={{ color: 'var(--ink)' }}>{b.reason || t('No reason provided')}</div>
                                        <div className="ord-mcard-foot">
                                            <span className="ord-sub">
                                                {b.added_by || '—'} · {toLocaleDigits(b.blocked_at || '')}
                                            </span>
                                            <button type="button" className="ord-act-btn is-del" onClick={() => unblock(b)}>
                                                <Trash2 size={12} aria-hidden="true" />
                                                <span>{t('Unblock')}</span>
                                            </button>
                                        </div>
                                    </article>
                                ))}
                            </div>
                        </>
                    )}
                </div>
            </div>

            {/* Add Block Modal */}
            {modalOpen && (
                <div className="overlay" onClick={() => setModalOpen(false)} role="presentation">
                    <div className="modal" style={{ maxWidth: 460, width: '100%' }} role="dialog" aria-modal="true" onClick={(e) => e.stopPropagation()}>
                        <div className="ord-modal-head">
                            <div>
                                <h3 className="ord-modal-title">{t('Add to Block List')}</h3>
                                <p className="ord-modal-sub">{t('Stop fake or abusive orders automatically')}</p>
                            </div>
                            <button type="button" className="ord-icon-x" onClick={() => setModalOpen(false)} aria-label={t('Close')}>
                                <X size={16} />
                            </button>
                        </div>
                        <form onSubmit={submitAdd}>
                            <div className="ord-form-grid">
                                <div className="ord-field">
                                    <label htmlFor="blk-type">{t('Block Type')}</label>
                                    <select
                                        id="blk-type"
                                        className="sn-select"
                                        value={form.data.type}
                                        onChange={(e) => form.setData('type', e.target.value)}
                                    >
                                        <option value="phone">{t('Phone Number')}</option>
                                        <option value="ip">{t('IP Address')}</option>
                                        <option value="device">{t('Device ID')}</option>
                                    </select>
                                </div>
                                <div className="ord-field">
                                    <label htmlFor="blk-exp">{t('Expires in (days)')}</label>
                                    <input
                                        id="blk-exp"
                                        type="number"
                                        min={1}
                                        className="sn-input sn-num"
                                        value={form.data.expires_days}
                                        onChange={(e) => form.setData('expires_days', e.target.value)}
                                        placeholder={t('Leave empty for permanent')}
                                    />
                                </div>
                                <div className="ord-field is-full">
                                    <label htmlFor="blk-val">{t('Value')} *</label>
                                    <input
                                        id="blk-val"
                                        className="sn-input sn-mono"
                                        required
                                        value={form.data.value}
                                        onChange={(e) => form.setData('value', e.target.value)}
                                        placeholder={form.data.type === 'ip' ? '103.112.45.88' : form.data.type === 'device' ? 'fp_98ab...' : '017XXXXXXXX'}
                                    />
                                </div>
                                <div className="ord-field is-full">
                                    <label htmlFor="blk-reason">{t('Reason')}</label>
                                    <input
                                        id="blk-reason"
                                        className="sn-input"
                                        value={form.data.reason}
                                        onChange={(e) => form.setData('reason', e.target.value)}
                                        placeholder={t('Multiple fake returns, abusive calls...')}
                                    />
                                </div>
                            </div>
                            <div className="ord-modal-foot">
                                <button type="button" className="sn-btn" onClick={() => setModalOpen(false)}>
                                    {t('Cancel')}
                                </button>
                                <button type="submit" className="sn-btn sn-btn-pri" disabled={form.processing}>
                                    <Ban size={14} aria-hidden="true" />
                                    <span>{form.processing ? t('Blocking...') : t('Block Now')}</span>
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
