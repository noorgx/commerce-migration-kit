// WooCommerce page speed: k6 run -e BASE_URL=http://localhost:8080 loadtest/woocommerce.js
// Same script before and after tuning; only the server config changes.
import http from 'k6/http';
import { check } from 'k6';

const BASE = __ENV.BASE_URL || 'http://localhost:8080';
// Inside the Docker network: BASE_URL=http://wordpress HOST=localhost:8080 (WordPress redirects other hosts).
const HEADERS = __ENV.HOST ? { Host: __ENV.HOST } : {};
export const options = {
  scenarios: {
    browse: { executor: 'constant-arrival-rate', rate: Number(__ENV.RATE || 20), timeUnit: '1s', duration: '60s', preAllocatedVUs: 60, maxVUs: 200 },
  },
  thresholds: {
    http_req_failed: ['rate<0.01'],
    // per-page lines in the summary
    'http_req_duration{page:shop}': ['p(95)<5000'],
    'http_req_duration{page:product}': ['p(95)<5000'],
    'http_req_duration{page:search}': ['p(95)<5000'],
    'http_req_duration{page:store_api}': ['p(95)<5000'],
  },
};

const pages = [
  ['shop', '/shop/'],
  ['product', '/product/copy-paper-a4-box-of-5-reams/'],
  ['search', '/?s=office&post_type=product'],
  ['store_api', '/wp-json/wc/store/v1/products?per_page=20'],
];

export default function () {
  const [name, path] = pages[__ITER % pages.length];
  const r = http.get(`${BASE}${path}`, { tags: { page: name }, redirects: 0, headers: HEADERS });
  check(r, { '200': (x) => x.status === 200 });
}
