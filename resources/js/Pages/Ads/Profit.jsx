import AppLayout from '@/Layouts/AppLayout';
import { Head, Link } from '@inertiajs/react';
import { Days, Shortcuts, Stat, tk, num } from './shared';

export default function Profit({ data }) {
    const s = data.summary;
    return (
        <AppLayout><Head title="Ad Profit" />
            <div className="adsx-head">
                <div><h1>Ad Profit</h1><p>Computed from real orders from ads minus product cost, delivery and ad spend — last {data.days} days.</p></div>
                <div className="adsx-sp"><Days base="/ads/ad-profit" days={data.days} /></div>
            </div>
            <Shortcuts />
            <div className="adsx-stats">
                <Stat label="Tracked Revenue" value={tk(s.revenue)} sub={`${num(s.orders)} orders from ads`} />
                <Stat label="Product Cost" value={tk(s.cogs)} sub="Item cost on those orders" />
                <Stat label="Delivery" value={tk(s.delivery)} sub="Delivery charge on those orders" />
                <Stat label="Ad Spend" value={tk(s.spend)} sub={`Synced ${tk(s.meta_spend)} + recorded ${tk(s.recorded_spend)}`} />
                <Stat label="Adjusted Profit" value={tk(s.profit)} sub={s.roas === null ? 'No spend yet, so no ROAS' : `True ROAS ${s.roas.toFixed(2)}x`} />
            </div>
            <div className="adsx-card">
                <h3>Day by day</h3>
                <div className="adsx-sub">Daily spend here is recorded spend; synced Meta spend is a 30-day total and is counted in the cards above, not split by day.</div>
                {data.rows.length === 0 ? (
                    <div className="adsx-empty"><b>No ad orders or recorded spend yet</b>
                        <p>Orders from Facebook, Instagram, TikTok or a tracked link will appear here with their real profit.</p>
                        <Link className="btn pri" href="/ads/record-spend">Record Ad Spend</Link></div>
                ) : (
                    <div className="adsx-tbl-wrap" style={{ marginBottom: 0 }}><table className="adsx-tbl">
                        <thead><tr><th>Date</th><th>Orders</th><th>Revenue</th><th>Product cost</th><th>Delivery</th><th>Recorded spend</th><th>Profit</th><th>ROAS</th></tr></thead>
                        <tbody>{data.rows.map((r) => (
                            <tr key={r.date}><td>{r.date}</td><td>{r.orders}</td><td>{tk(r.revenue)}</td><td>{tk(r.cogs)}</td>
                                <td>{tk(r.delivery)}</td><td>{tk(r.spend)}</td>
                                <td><b style={{ color: r.profit < 0 ? '#B42318' : '#15803D' }}>{tk(r.profit)}</b></td>
                                <td>{r.roas === null ? '—' : r.roas.toFixed(2) + 'x'}</td></tr>
                        ))}</tbody></table></div>
                )}
            </div>
        </AppLayout>
    );
}
