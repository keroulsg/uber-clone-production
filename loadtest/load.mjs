// Dependency-free load test (Node 18+), same scenario as k6.js. Usage: node loadtest/load.mjs
import fs from 'node:fs';
const data = JSON.parse(fs.readFileSync(new URL('./tokens.json', import.meta.url)));
const BASE = process.env.BASE || 'http://127.0.0.1:8000/api/v1';
const DRIVERS = +(process.env.DRIVERS || 100), RIDERS = +(process.env.RIDERS || 30), DURATION = +(process.env.DURATION || 45) * 1000;
const stats = {};
const rec = (k, ms, ok) => { (stats[k] ||= { t: [], bad: 0 }).t.push(ms); if (!ok) stats[k].bad++; };
const H = (t, extra = {}) => ({ Authorization: `Bearer ${t}`, 'Content-Type': 'application/json', Accept: 'application/json', ...extra });
const call = async (k, method, path, token, body, extra) => {
  const s = performance.now();
  try { const r = await fetch(BASE + path, { method, headers: H(token, extra), body: body && JSON.stringify(body) }); const txt = await r.text(); const json = txt.trim().startsWith('{'); const codes = (stats[k] ||= { t: [], bad: 0, codes: {} }); codes.codes ||= {}; codes.codes[r.status] = (codes.codes[r.status] || 0) + 1; rec(k, performance.now() - s, json && (r.status < 400 || r.status === 429)); }
  catch { rec(k, performance.now() - s, false); }
};
const end = Date.now() + DURATION, sleep = (ms) => new Promise((r) => setTimeout(r, ms));
async function driver(i) { const d = data.drivers[i % data.drivers.length]; while (Date.now() < end) { await call('driver_ping', 'POST', '/driver/location', d.token, { latitude: 30 + Math.random() * 0.1, longitude: 31.2 + Math.random() * 0.1 }); await sleep(3000); } }
async function rider(i) {
  const u = data.riders[i % data.riders.length]; let n = 0;
  while (Date.now() < end) {
    const b = { vehicle_type_id: data.vehicle_type_id, pickup_latitude: 30.05 + Math.random() * 0.03, pickup_longitude: 31.22 + Math.random() * 0.03, pickup_address: 'p', destination_latitude: 30.02 + Math.random() * 0.03, destination_longitude: 31.2 + Math.random() * 0.03, destination_address: 'd', payment_method: 'cash' };
    await call('estimate_fare', 'POST', '/rides/estimate-fare', u.token, b);
    await call('book_ride', 'POST', '/rides', u.token, b, { 'Idempotency-Key': `n-${i}-${n++}-${Date.now()}` });
    await call('current_ride', 'GET', '/rides/current', u.token);
    await sleep(8000);
  }
}
const q = (a, p) => a.slice().sort((x, y) => x - y)[Math.min(a.length - 1, Math.floor(a.length * p))];
const t0 = Date.now();
await Promise.all([...Array(DRIVERS).keys()].map(driver).concat([...Array(RIDERS).keys()].map(rider)));
let total = 0;
for (const [k, v] of Object.entries(stats)) { total += v.t.length; console.log(k.padEnd(14), 'n=' + v.t.length, 'fail=' + v.bad, 'p50=' + q(v.t, .5).toFixed(0) + 'ms', 'p95=' + q(v.t, .95).toFixed(0) + 'ms', 'max=' + Math.max(...v.t).toFixed(0) + 'ms', JSON.stringify(v.codes)); }
console.log('total requests', total, 'rate', (total / ((Date.now() - t0) / 1000)).toFixed(1) + '/s');
