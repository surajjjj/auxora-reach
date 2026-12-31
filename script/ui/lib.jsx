/* Shared helpers and small components. */
import React, { useState, useEffect, useCallback, useRef } from 'react';

export const api = async (name, body) => {
  const form = body instanceof FormData; let r;
  try { r = await fetch('/api/' + name, { method: 'POST', headers: { 'X-Reach': '1', ...(form ? {} : { 'Content-Type': 'application/json' }) }, body: form ? body : JSON.stringify(body || {}) }); } catch { throw new Error('No connection to the server'); }
  const j = await r.json().catch(() => ({ error: r.status === 413 ? 'The file is too large' : 'The server gave an unexpected answer' }));
  if (r.status === 401 && !['login', 'me'].includes(name)) window.location.reload();
  if (!r.ok) throw Object.assign(new Error(j.error), { status: r.status });
  return j;
};
let toastFn = () => {}; export const onToast = f => { toastFn = f; };
export const say = (t, bad) => toastFn({ t, bad });
export const act = async (fn, ok) => { try { const r = await fn(); if (ok) say(ok); return r === undefined ? true : r; } catch (e) { say(e.message, true); return null; } };
export const ctx = { cur: 'USD' };
export const n = x => Number(x || 0).toLocaleString();
export const short = x => Number(x || 0).toLocaleString(undefined, { notation: 'compact', maximumFractionDigits: 1 });
export const cash = (x, c = ctx.cur, tight) => { const v = Number(x || 0); try { return new Intl.NumberFormat(c === 'INR' ? 'en-IN' : undefined, { style: 'currency', currency: c, ...(tight ? { notation: 'compact', maximumFractionDigits: 1 } : { maximumFractionDigits: Math.abs(v) < 1000 && v % 1 ? 2 : 0 }) }).format(v); } catch { return c + ' ' + n(v); } };
export const pct = (a, b) => b ? Math.round(a / b * 100) + '%' : '0%';
const D = s => new Date(s.replace(' ', 'T'));
export const day = s => s ? D(s).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) : '-';
export const time = s => s ? D(s).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }) : '-';
export const tick = k => k.length === 7 ? new Date(k + '-02').toLocaleDateString(undefined, { month: 'short' }) : D(k + ' 00:00:00').toLocaleDateString(undefined, { day: 'numeric', month: 'short' });
export const CH = { mail: 'Mail', wa: 'WhatsApp' };
export const useLoad = (name, body) => {
  const [d, set] = useState(null), key = JSON.stringify(body || {}), seq = useRef(0);
  const load = useCallback(() => { const s = ++seq.current; return api(name, JSON.parse(key)).then(x => s === seq.current && set(x)).catch(e => say(e.message, true)); }, [name, key]);
  useEffect(() => { load(); }, [load]); return [d, load, set];
};
export const Field = ({ label, hint, children }) => <label className="f">{label}{children}{hint && <small>{hint}</small>}</label>;
export const Check = ({ on, set, children }) => <label className="ck"><input type="checkbox" checked={!!on} onChange={e => set(e.target.checked)} /><span>{children}</span></label>;
export const Empty = ({ t, children }) => <div className="empty"><b>{t}</b>{children}</div>;
export const Wait = () => <div className="empty" role="status">Loading…</div>;
export const Sheet = ({ title, close, box, children }) => {
  const ref = useRef(); useEffect(() => { const k = e => e.key === 'Escape' && close(); addEventListener('keydown', k); ref.current?.focus(); return () => removeEventListener('keydown', k); }, []);
  return <div className={'modal ' + (box ? 'c' : '')} onMouseDown={e => e.target === e.currentTarget && close()}><div className="sheet" role="dialog" aria-modal="true" aria-label={title} tabIndex="-1" ref={ref} style={{ outline: 0 }}><header><h1>{title}</h1><button className="btn s noprint" onClick={close}>Close</button></header>{children}</div></div>;
};
export const Switch = ({ on, set, label }) => <button type="button" className={'sw ' + (on ? 'on' : '')} role="switch" aria-checked={!!on} aria-label={label} onClick={() => set(!on)} />;
export const Top = ({ t, sub, children }) => <div className="top"><div><h1>{t}</h1>{sub && <p>{sub}</p>}</div><div className="row">{children}</div></div>;
export const Copy = ({ text }) => <button type="button" className="btn s" onClick={() => navigator.clipboard.writeText(text).then(() => say('Copied'), () => say('Select the text and copy it', true))}>Copy</button>;
export const Seg = ({ v, set, opts }) => <div className="seg">{opts.map(([k, l]) => <button key={k} type="button" className={v === k ? 'on' : ''} aria-pressed={v === k} onClick={() => set(k)}>{l}</button>)}</div>;
export const Range = ({ v, set }) => <Seg v={v} set={set} opts={[[7, '7 days'], [30, '30 days'], [90, '90 days'], [365, '1 year']]} />;
export const Pager = ({ page, set, total, per = 30 }) => total > per ? <div className="row" style={{ justifyContent: 'center', marginTop: 12 }}><button className="btn s" disabled={page < 2} onClick={() => set(page - 1)}>Previous</button><span className="num">{page} of {Math.ceil(total / per)}</span><button className="btn s" disabled={page * per >= total} onClick={() => set(page + 1)}>Next</button></div> : null;
export const Change = ({ a, b }) => { if (!b) return null; const c = Math.round((a - b) / b * 100); return <span className={c >= 0 ? 'up' : 'down'}>{c >= 0 ? '+' : ''}{c}%</span>; };
export const Stat = ({ t, v, k, children }) => <div className={'card stat ' + (k ? 'key' : '')}><span className="b sm">{t}</span><b className="num">{v}</b><p>{children}</p></div>;
export const I = p => <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.9" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d={p.d} /></svg>;
export const Tick = () => <I d="M5 13l4 4L19 7" />;
export const useForm = init => { const [f, set] = useState(init); return [f, set, k => e => { const v = e?.target ? (e.target.type === 'checkbox' ? e.target.checked : e.target.value) : e; set(x => ({ ...x, [k]: v })); }]; };

/* ---------- charts ---------- */
/** Top of the axis: four whole, round steps. */
const nice = m => { const s = m / 4, p = 10 ** Math.floor(Math.log10(Math.max(1, s))); return 4 * Math.ceil([1, 2, 2.5, 5, 10].map(x => x * p).find(x => x >= s && Number.isInteger(x)) || 10 * p); };
/** Stacked columns (kind "bar") or lines. data: [{k, a, b}], series: [[key, label, color]] */
export function Chart({ data, series, kind = 'bar', h = 230, fmt = n, label }) {
  const box = useRef(), [w, setW] = useState(600), [at, setAt] = useState(null);
  useEffect(() => { const ro = new ResizeObserver(e => setW(e[0].contentRect.width)); ro.observe(box.current); return () => ro.disconnect(); }, []);
  const stack = kind === 'bar', max = nice(Math.max(1, ...data.map(d => stack ? series.reduce((s, x) => s + +(d[x[0]] || 0), 0) : Math.max(...series.map(x => +(d[x[0]] || 0)))))), L = 46, B = 24, T = 8, W = Math.max(60, w - L - 4), H = h - B - T, step = W / Math.max(1, data.length), y = v => T + H - v / max * H, x = i => L + step * (i + .5), every = Math.ceil(data.length / Math.max(2, Math.floor(W / 74))), bw = Math.min(34, Math.max(2, step - Math.max(2, step * .28)));
  const move = e => { const r = box.current.getBoundingClientRect(), i = Math.floor((e.clientX - r.left - L) / step); setAt(i >= 0 && i < data.length ? i : null); };
  if (!data.length) return <div ref={box}><Empty t="Nothing to show yet" /></div>;
  return <figure className="ch" ref={box} onPointerMove={move} onPointerLeave={() => setAt(null)}>{series.length > 1 && <div className="lg">{series.map(s => <span key={s[0]}><i style={{ background: s[2] }} />{s[1]}</span>)}</div>}
    <svg height={h} role="img" aria-label={label}>{[0, .25, .5, .75, 1].map(g => <g key={g}><line className="gl" x1={L} x2={L + W} y1={y(max * g)} y2={y(max * g)} /><text x={L - 8} y={y(max * g) + 4} textAnchor="end">{short(max * g)}</text></g>)}
      {at !== null && (stack ? <rect x={L + step * at} y={T} width={step} height={H} fill="var(--mut)" opacity=".1" /> : <line x1={x(at)} x2={x(at)} y1={T} y2={T + H} stroke="var(--mut)" />)}
      {stack ? data.map((d, i) => { let s = 0; const live = series.filter(q => +d[q[0]]); return live.map((q, j) => { const v = +d[q[0]], y0 = y(s); s += v; const y1 = y(s), hh = Math.max(1, y0 - y1 - (j ? 2 : 0)), r = j === live.length - 1 ? Math.min(4, bw / 2, hh) : 0, a = x(i) - bw / 2, b = a + bw, base = y1 + hh; return <path key={q[0] + i} fill={q[2]} d={`M${a} ${base}V${y1 + r}Q${a} ${y1} ${a + r} ${y1}H${b - r}Q${b} ${y1} ${b} ${y1 + r}V${base}Z`} />; }); })
        : series.map(q => <g key={q[0]}><path d={`M${x(0)} ${T + H}` + data.map((d, i) => `L${x(i)} ${y(+d[q[0]] || 0)}`).join('') + `L${x(data.length - 1)} ${T + H}Z`} fill={q[2]} opacity={series.length > 1 ? 0 : .1} /><path d={'M' + data.map((d, i) => `${x(i)} ${y(+d[q[0]] || 0)}`).join('L')} fill="none" stroke={q[2]} strokeWidth="2" strokeLinejoin="round" />{(at !== null || data.length === 1) && <circle cx={x(at ?? 0)} cy={y(+data[at ?? 0][q[0]] || 0)} r="5" fill={q[2]} stroke="var(--card)" strokeWidth="2" />}</g>)}
      {data.map((d, i) => i % every === 0 && <text key={d.k} x={x(i)} y={h - 5} textAnchor="middle">{tick(d.k)}</text>)}</svg>
    {at !== null && <div className="tip" style={{ left: Math.min(Math.max(x(at), 80), w - 80), top: T + 34 }}><b>{tick(data[at].k)}</b>{series.map(s => <div key={s[0]}>{s[1]}: {fmt(data[at][s[0]] || 0)}</div>)}</div>}</figure>;
}
/** Fills the gaps, so a quiet day shows as zero and not as missing. */
export const fillDays = (rows, days, key = 'd') => { const m = Object.fromEntries(rows.map(r => [r[key], r])), out = [], t = new Date(); if (days > 90) for (let i = 11; i >= 0; i--) { const d = new Date(t.getFullYear(), t.getMonth() - i, 1), k = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0'); out.push({ ...m[k], k }); } else for (let i = days - 1; i >= 0; i--) { const d = new Date(t.getFullYear(), t.getMonth(), t.getDate() - i), k = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); out.push({ ...m[k], k }); } return out; };
export const Bars = ({ rows, k = 'k', v = 'n', fmt = n, color, go }) => { const m = Math.max(1, ...rows.map(r => +r[v])); return rows.length ? <div className="hb">{rows.map((r, i) => <div key={i} title={`${r[k]}: ${fmt(r[v])}`} onClick={go && (() => go(r))} style={go && { cursor: 'pointer' }}><span>{r[k]}</span><i style={{ width: r[v] / m * 100 + '%', background: color }} /><b className="num sm">{fmt(r[v])}</b></div>)}</div> : <Empty t="Nothing to show yet" />; };
export const Heat = ({ rows }) => { const m = {}, D = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']; let max = 1; rows.forEach(r => { m[r.d + '-' + r.h] = +r.n; max = Math.max(max, +r.n); }); return <div className="heat">{[1, 2, 3, 4, 5, 6, 0].map(d => <React.Fragment key={d}><span>{D[d]}</span>{Array.from({ length: 24 }, (_, h) => { const v = m[d + '-' + h] || 0; return <i key={h} title={`${D[d]} ${h}:00, ${v} orders`} style={v ? { background: `rgba(var(--heat),${.14 + .86 * v / max})` } : null} />; })}</React.Fragment>)}<span />{Array.from({ length: 24 }, (_, h) => <span key={h}>{h % 6 === 0 ? h + 'h' : ''}</span>)}</div>; };
export const SOURCES = { shopify: 'Shopify', woocommerce: 'WooCommerce', widget: 'Website widget', form: 'Signup form', import: 'Import', whatsapp: 'WhatsApp', api: 'API', claude: 'Claude', manual: 'Added by hand' };

export function PlanCard({ p, cur, period, children, now }) {
  const lim = (v, t) => (+v < 0 ? 'Unlimited' : n(v)) + ' ' + t;
  return <div className={'plan ' + (+p.popular ? 'hot' : '')}><div className="row x"><h2>{p.name}</h2>{now ? <span className="tag ok">Your plan</span> : +p.popular ? <span className="tag p">Most popular</span> : null}</div><p className="mut">{p.about}</p><div className="pr num">{cash(p[period], cur)} <small>/ {period}</small></div><ul>{[lim(p.contacts, 'contacts'), lim(p.wa, 'WhatsApp messages a month'), lim(p.mail, 'mails a month'), lim(p.automations, 'automations'), lim(p.members, 'team members'), +p.claude && 'Claude connection', +p.api && 'API access'].filter(Boolean).map(t => <li key={t}><Tick />{t}</li>)}</ul>{children}</div>;
}
export const Invoice = ({ p, seller, buyer, close }) => <Sheet box title={'Invoice ' + String(p.id).padStart(5, '0')} close={close}><div className="inv"><div className="row x" style={{ alignItems: 'start' }}><div><b>{seller.name}</b><p style={{ whiteSpace: 'pre-line' }}>{seller.address}</p>{seller.tax && <p>Tax ID: {seller.tax}</p>}</div><div className="r"><p>{day(p.paid_at || p.at)}</p><b>{p.status === 'paid' ? 'Paid' : 'Not paid'}</b></div></div><p style={{ margin: '18px 0' }}>Billed to <b>{buyer}</b></p><table><tbody><tr><td>{p.plan} plan, 1 {p.period}{p.coupon && `, coupon ${p.coupon}`}</td><td className="r num">{cash(p.amount, p.currency)}</td></tr><tr><td><b>Total</b></td><td className="r num"><b>{cash(p.amount, p.currency)}</b></td></tr></tbody></table></div><button className="btn p noprint" style={{ marginTop: 14 }} onClick={() => window.print()}>Print or save as PDF</button></Sheet>;
export function Thread({ t, send, close }) {
  const [x, set] = useState('');
  return <><div className="grid" style={{ marginBottom: 16 }}>{t.messages.map((m, i) => <div key={i} className="card" style={+m.staff ? { background: 'var(--p0)' } : null}><div className="row x sm mut"><b>{m.who}</b>{time(m.at)}</div><p style={{ whiteSpace: 'pre-wrap', marginTop: 5 }}>{m.body}</p></div>)}</div><form className="form" onSubmit={async e => { e.preventDefault(); if (await send(x)) set(''); }}><Field label="Reply"><textarea rows="4" required value={x} onChange={e => set(e.target.value)} /></Field><div className="row"><button className="btn p">Send reply</button>{close && t.status !== 'closed' && <button type="button" className="btn" onClick={close}>Close ticket</button>}</div></form></>;
}
export const TST = { open: ['Open', 'warn'], answered: ['Answered', 'ok'], closed: ['Closed', ''] };
export const PST = { paid: ['Paid', 'ok'], pending: ['Waiting', 'warn'], rejected: ['Rejected', 'bad'] };
export const Tag = ({ m, k }) => <span className={'tag ' + ((m[k] || [])[1] || '')}>{(m[k] || [k])[0]}</span>;
