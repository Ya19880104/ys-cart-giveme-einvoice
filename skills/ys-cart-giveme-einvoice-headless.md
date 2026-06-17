# YS CART Giveme E-Invoice Headless Notes

Use this addon through YS CART's invoice provider flow. The addon does not add a public invoice API of its own; it registers the `giveme` provider and lets YS CART issue, void, and query invoices through the core invoice manager.

## Provider ID

- Provider manifest ID: `ys_giveme`
- Invoice provider method ID: `giveme`
- Admin page slug: `ys-provider-giveme`

## Supported Operations

- Issue B2C invoices with Giveme `addB2C`.
- Issue B2B invoices with Giveme `addB2B`.
- Void invoices with Giveme `cancelInvoice`.
- Query invoices with Giveme `query`.

## Customer File URL

The provider intentionally returns `success: false` for customer file URLs. Giveme's observed integration does not expose a safe official print/file API for YS CART's customer invoice proxy.
