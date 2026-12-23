import React from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { Head, Link } from '@inertiajs/react';

/**
 * Step 1.2: Platform Admin-only internal Zernio status page (/admin/settings/zernio/status).
 * Never accessible by sellers (403). Strictly zero secrets displayed.
 * Reuses existing AppLayout, card, setx-card, rule-card, pill, and btn classes.
 */
export default function AdminZernioStatus({ zernio = {} }) {
    const mappings = Array.isArray(zernio.mappings) ? zernio.mappings : [];
    const byPlatform = zernio.by_platform || {};

    return (
        <AppLayout title="Zernio Internal Status">
            <Head title="Zernio Internal Status" />

            <div className="card setx-card" style={{ marginBottom: 14 }}>
                <div className="flex" style={{ alignItems: 'center', justifyContent: 'space-between', gap: 10, flexWrap: 'wrap' }}>
                    <div>
                        <h3 style={{ margin: 0 }}>Zernio Internal Transport Status (Admin Only)</h3>
                        <div className="card-sub">
                            Platform-only overview of Zernio connectivity, webhooks, 24h errors, account cap, and estimated monthly cost.
                        </div>
                    </div>
                    <Link href="/settings?group=api&tab=channels" className="btn">
                        Back to Messaging Channels
                    </Link>
                </div>

                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: 10, marginTop: 14 }}>
                    <div className="rule-card">
                        <div className="sm mut">API Key</div>
                        <div className="b" style={{ marginTop: 4 }}>
                            {zernio.api_key_set ? `Configured (••••${zernio.api_key_last4 || ''})` : 'Not configured'}
                        </div>
                    </div>
                    <div className="rule-card">
                        <div className="sm mut">Webhook Secret</div>
                        <div className="b" style={{ marginTop: 4 }}>
                            {zernio.webhook_secret_set ? `Configured (••••${zernio.webhook_secret_last4 || ''})` : 'Not configured'}
                        </div>
                    </div>
                    <div className="rule-card">
                        <div className="sm mut">Connected Accounts / Cap</div>
                        <div className="b" style={{ marginTop: 4 }}>
                            {zernio.active_connected_accounts ?? 0} / {zernio.max_connected_accounts ?? 2}
                        </div>
                    </div>
                    <div className="rule-card">
                        <div className="sm mut">Estimated Monthly Cost</div>
                        <div className="b" style={{ marginTop: 4 }}>
                            ${zernio.estimated_monthly_cost_usd ?? 0} / month
                        </div>
                    </div>
                    <div className="rule-card">
                        <div className="sm mut">Billing Status</div>
                        <div className="b" style={{ marginTop: 4 }}>
                            <span className={`pill ${zernio.billing_blocked ? 'red' : 'green'}`}>
                                {zernio.billing_blocked ? 'Billing Blocked (402)' : 'Active'}
                            </span>
                        </div>
                    </div>
                    <div className="rule-card">
                        <div className="sm mut">Errors (Last 24h)</div>
                        <div className="b" style={{ marginTop: 4 }}>
                            {zernio.errors_last_24h ?? 0}
                        </div>
                    </div>
                    <div className="rule-card">
                        <div className="sm mut">Last Webhook Received</div>
                        <div className="b" style={{ marginTop: 4 }}>
                            {zernio.webhook_last_received_at || 'Never'}
                        </div>
                    </div>
                    <div className="rule-card">
                        <div className="sm mut">By Platform</div>
                        <div className="b" style={{ marginTop: 4 }}>
                            FB: {byPlatform.facebook ?? 0} · TikTok: {byPlatform.tiktok ?? 0} · IG: {byPlatform.instagram ?? 0}
                        </div>
                    </div>
                </div>
            </div>

            <div className="card setx-card">
                <h3>Connected Accounts ({mappings.length})</h3>
                {mappings.length === 0 ? (
                    <div className="sm mut" style={{ marginTop: 8 }}>No Zernio accounts mapped yet.</div>
                ) : (
                    <div style={{ overflowX: 'auto', marginTop: 10 }}>
                        <table style={{ width: '100%', borderCollapse: 'collapse' }}>
                            <thead>
                                <tr>
                                    <th style={{ textAlign: 'left', padding: '8px 10px', borderBottom: '1px solid var(--line)' }}>Shop</th>
                                    <th style={{ textAlign: 'left', padding: '8px 10px', borderBottom: '1px solid var(--line)' }}>Platform</th>
                                    <th style={{ textAlign: 'left', padding: '8px 10px', borderBottom: '1px solid var(--line)' }}>Display Name</th>
                                    <th style={{ textAlign: 'left', padding: '8px 10px', borderBottom: '1px solid var(--line)' }}>Account ID</th>
                                    <th style={{ textAlign: 'left', padding: '8px 10px', borderBottom: '1px solid var(--line)' }}>Profile ID</th>
                                    <th style={{ textAlign: 'left', padding: '8px 10px', borderBottom: '1px solid var(--line)' }}>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                {mappings.map((m) => (
                                    <tr key={m.id}>
                                        <td className="sm b" style={{ padding: '8px 10px', borderBottom: '1px solid var(--line)' }}>{m.shop || `#${m.business_id}`}</td>
                                        <td className="sm" style={{ padding: '8px 10px', borderBottom: '1px solid var(--line)' }}>{m.platform || 'facebook'}</td>
                                        <td className="sm" style={{ padding: '8px 10px', borderBottom: '1px solid var(--line)' }}>{m.display_name || '-'}</td>
                                        <td className="sm" style={{ padding: '8px 10px', borderBottom: '1px solid var(--line)' }}><code>{m.account_id}</code></td>
                                        <td className="sm" style={{ padding: '8px 10px', borderBottom: '1px solid var(--line)' }}><code>{m.profile_id || '-'}</code></td>
                                        <td className="sm" style={{ padding: '8px 10px', borderBottom: '1px solid var(--line)' }}>
                                            <span className={`pill ${m.status === 'connected' ? 'green' : 'amber'}`}>{m.status}</span>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
