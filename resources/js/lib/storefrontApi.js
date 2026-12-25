export function xsrf() {
    if (typeof document === 'undefined') return '';
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

export async function storefrontApiCall(baseUrl, method, path = '', body = undefined) {
    const res = await fetch(`${baseUrl}${path}`, {
        method,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': xsrf(),
        },
        body: body !== undefined ? JSON.stringify(body) : undefined,
    });
    let json = {};
    try {
        json = await res.json();
    } catch {
        json = {};
    }
    return { ok: res.ok, status: res.status, json };
}

export function createStorefrontApi(baseUrl) {
    return (method, path = '', body = undefined) => storefrontApiCall(baseUrl, method, path, body);
}
