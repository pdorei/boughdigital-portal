import { jsonBody, queryString, workspaceRequest } from '@/api/client';

export const getInvoices = (slug, params) => workspaceRequest(slug, `/money/invoices${queryString(params)}`);
export const saveInvoice = (slug, data, id = null) => workspaceRequest(slug, `/money/invoices${id ? `/${id}` : ''}`, jsonBody(id ? 'PUT' : 'POST', data));
/** action: issue, void, remind, paid or xero. */
export const actOnInvoice = (slug, id, action, data = {}) => workspaceRequest(slug, `/money/invoices/${id}/${action}`, jsonBody('POST', data));
export const draftNextMonth = (slug) => workspaceRequest(slug, '/money/invoice-drafts', jsonBody('POST', {}));
export const invoiceWordUrl = (slug, id) => `/${slug}/api/money/invoices/${id}/word`;
export const invoicePdfUrl = (slug, id) => `/${slug}/api/money/invoices/${id}/pdf`;
export const getInvoiceChecks = (slug) => workspaceRequest(slug, '/money/invoice-checks');
export const getInvoiceDetails = (slug) => workspaceRequest(slug, '/money/invoice-details');
export const saveInvoiceDetails = (slug, data) => workspaceRequest(slug, '/money/invoice-details', jsonBody('PUT', data));
export const invoiceDocumentUrl = (slug, id) => `/${slug}/api/money/invoices/${id}/document`;
export const getRevenue = (slug, year) => workspaceRequest(slug, `/money/revenue${queryString({ year })}`);
export const getRates = (slug) => workspaceRequest(slug, '/money/rates');
export const getCosts = (slug, year) => workspaceRequest(slug, `/money/costs${queryString({ year })}`);
export const saveCost = (slug, data, id = null) => workspaceRequest(slug, `/money/costs${id ? `/${id}` : ''}`, jsonBody(id ? 'PUT' : 'POST', data));
export const deleteCost = (slug, id) => workspaceRequest(slug, `/money/costs/${id}`, { method: 'DELETE' });
export const getWriterInvoices = (slug, month) => workspaceRequest(slug, `/money/writer-invoices${queryString({ month })}`);
/** action: query, approve or xero. */
export const reviewWriterInvoice = (slug, id, action, note) => workspaceRequest(slug, `/money/writer-invoices/${id}/${action}`, jsonBody('POST', { note }));
export const approveMatchedInvoices = (slug, month) => workspaceRequest(slug, `/money/writer-invoices/approve-matched${queryString({ month })}`, { method: 'POST' });
export const writerInvoiceUrl = (slug, id) => `/${slug}/api/money/writer-invoices/${id}/download`;
export const getOwnPay = (slug, month) => workspaceRequest(slug, `/money/own-pay${queryString({ month })}`);
export const uploadOwnInvoice = (slug, month, form) => workspaceRequest(slug, `/money/own-pay${queryString({ month })}`, { method: 'POST', body: form });
