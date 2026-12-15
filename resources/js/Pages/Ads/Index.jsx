import AppLayout from '@/Layouts/AppLayout';
import { Head, router, useForm } from '@inertiajs/react';
export default function Index({ ads }) {
  const form = useForm({ ad_account_id: '', token: '' });
  const ins = ads.insights || {};
  return (<AppLayout><Head title="Meta Ads" />
    <div className="ccx-head"><div><h1>Meta Ads</h1><p>Your own ad account, connected with your token. No Business Manager verification needed from us.</p></div></div>
    {!ads.connected ? (
      <form className="ccx-card" onSubmit={(e)=>{e.preventDefault();form.post('/ads/connect',{preserveScroll:true});}}>
        <h3>Connect ad account</h3>
        <label className="ccx-lbl">Ad account ID<input className="ccx-fld" value={form.data.ad_account_id} onChange={e=>form.setData('ad_account_id',e.target.value)} placeholder="1234567890" /></label>
        <label className="ccx-lbl">Access token<input className="ccx-fld" type="password" value={form.data.token} onChange={e=>form.setData('token',e.target.value)} /></label>
        <button className="btn pri" disabled={form.processing}>Connect</button>
      </form>) : (<>
      <div className="ccx-card"><h3>{ads.ad_account_id}</h3>
        <p className="sm">Last 30 days — Spend: {ins.spend ?? '—'} · Impressions: {ins.impressions ?? '—'} · Clicks: {ins.clicks ?? '—'} · CTR: {ins.ctr ?? '—'} · CPC: {ins.cpc ?? '—'}</p>
        {ads.error && <p className="sm" style={{color:'var(--bad)'}}>{ads.error}</p>}
        <button className="btn" onClick={()=>router.post('/ads/disconnect')}>Disconnect</button></div>
      <div className="ccx-card"><h3>Campaigns</h3>
        {(ads.campaigns||[]).length===0 ? <p className="sm mut">No campaigns yet.</p> :
        <table className="tbl"><thead><tr><th>Name</th><th>Status</th><th>Objective</th></tr></thead>
        <tbody>{ads.campaigns.map(c=><tr key={c.id}><td>{c.name}</td><td>{c.status}</td><td>{c.objective}</td></tr>)}</tbody></table>}
      </div></>)}
  </AppLayout>);
}
