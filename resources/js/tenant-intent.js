import { router } from '@inertiajs/vue3';
import axios from 'axios';

let tenantPublicId = null;

export function setTenantPublicId(value) {
    tenantPublicId = value || null;
}

// Inertia visits and direct Axios calls must carry the portfolio shown in this tab.
router.on('before', (event) => {
    const visit = event.detail.visit;
    if (tenantPublicId && !['get', 'head'].includes(visit.method)) {
        visit.headers['X-Presto-Tenant'] = tenantPublicId;
    }
});

axios.interceptors.request.use((request) => {
    const method = (request.method || 'get').toLowerCase();
    const url = new URL(axios.getUri(request), window.location.origin);
    if (tenantPublicId && url.origin === window.location.origin && !['get', 'head'].includes(method)) {
        request.headers.set('X-Presto-Tenant', tenantPublicId);
    }
    return request;
});