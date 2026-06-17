/**
 * Small headless helper for YS CART invoice provider status workflows.
 *
 * This SDK does not call Giveme directly. It talks to YS CART REST endpoints
 * that are responsible for nonce checks, order permissions, and provider calls.
 */

export const GIVEME_PROVIDER_ID = 'giveme';

export async function fetchInvoice(restRoot, invoiceId, nonce) {
  const response = await fetch(`${restRoot.replace(/\/$/, '')}/admin/invoices/${encodeURIComponent(invoiceId)}`, {
    credentials: 'same-origin',
    headers: {
      'X-WP-Nonce': nonce,
      Accept: 'application/json',
    },
  });

  if (!response.ok) {
    throw new Error(`YS CART invoice request failed: HTTP ${response.status}`);
  }

  return response.json();
}

export function isGivemeInvoice(invoice) {
  const data = invoice && invoice.data ? invoice.data : invoice;
  return Boolean(data && data.provider === GIVEME_PROVIDER_ID);
}
