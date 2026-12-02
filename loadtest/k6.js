import http from 'k6/http';
import { check, sleep } from 'k6';
import { SharedArray } from 'k6/data';
import { Trend, Counter } from 'k6/metrics';

const data = JSON.parse(open('./tokens.json'));
const BASE = __ENV.BASE || 'http://127.0.0.1:8000/api/v1';
const bookLatency = new Trend('book_ride_ms', true);
const booked = new Counter('rides_booked');

export const options = {
  scenarios: {
    driver_pings: { executor: 'constant-vus', vus: Number(__ENV.DRIVERS || 100), duration: __ENV.DURATION || '60s', exec: 'driver' },
    riders: { executor: 'constant-vus', vus: Number(__ENV.RIDERS || 40), duration: __ENV.DURATION || '60s', exec: 'rider' },
  },
  thresholds: {
    http_req_failed: ['rate<0.01'],
    http_req_duration: ['p(95)<800'],
  },
};

const auth = (t) => ({ headers: { Authorization: `Bearer ${t}`, 'Content-Type': 'application/json', Accept: 'application/json' } });

export function driver() {
  const d = data.drivers[(__VU - 1) % data.drivers.length];
  const lat = 30.0 + Math.random() * 0.1, lng = 31.2 + Math.random() * 0.1;
  const r = http.post(`${BASE}/driver/location`, JSON.stringify({ latitude: lat, longitude: lng }), auth(d.token));
  check(r, { 'ping ok': (x) => x.status === 200 });
  sleep(3);
}

export function rider() {
  const u = data.riders[(__VU - 1) % data.riders.length];
  const body = {
    vehicle_type_id: data.vehicle_type_id,
    pickup_latitude: 30.05 + Math.random() * 0.03, pickup_longitude: 31.22 + Math.random() * 0.03, pickup_address: 'Load test pickup',
    destination_latitude: 30.02 + Math.random() * 0.03, destination_longitude: 31.20 + Math.random() * 0.03, destination_address: 'Load test destination',
    payment_method: 'cash',
  };
  const est = http.post(`${BASE}/rides/estimate-fare`, JSON.stringify(body), auth(u.token));
  check(est, { 'estimate ok': (x) => x.status === 200 });

  const key = `k6-${__VU}-${__ITER}-${Date.now()}`;
  const h = auth(u.token);
  h.headers['Idempotency-Key'] = key;
  const b = http.post(`${BASE}/rides`, JSON.stringify(body), h);
  bookLatency.add(b.timings.duration);
  // 201 = booked. 429 = our own per-user limit, expected when a VU loops fast; not counted as failure.
  if (b.status === 201) booked.add(1);
  check(b, { 'book 201 or 429': (x) => x.status === 201 || x.status === 429 });

  const cur = http.get(`${BASE}/rides/current`, auth(u.token));
  check(cur, { 'current ok': (x) => x.status === 200 });
  sleep(8);
}
