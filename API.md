# Quince Offers: Admin API

Quince Offers gives an outside system (a CRM, an ERP, a sales tool) the **quotes the
shop has issued**: who asked, for which products, at which prices, and the PDF file
itself. Everything is read-only. A quote has no status and does not change after it is
issued: its prices are frozen on the day of issue.

The quotes leave the shop two ways, independently of each other:

1. as a `quote.created` event through
   [Quince Events](https://github.com/quinceproject/quince_events), when that module is
   installed (a signed webhook, push; see section 6);
2. through the read-only resource described here, for an integration that prefers
   polling.

---

## 1. Authentication

PrestaShop Admin API, OAuth2, `client_credentials`:

```bash
php bin/console prestashop:api-client create my-tool \
  --name="My tool" \
  --scopes=quince_offers_read
```

```http
POST /admin-api/access_token
Content-Type: application/x-www-form-urlencoded

grant_type=client_credentials&client_id=my-tool&client_secret=…&scope=quince_offers_read
```

| Scope | What for |
|---|---|
| `quince_offers_read` | the list, a single quote and its PDF (sections 2 to 4) |

There is no write scope because there is no write endpoint. `shopId` is required on
every request as a query parameter. Without it the list returns an empty `[]` and a
single quote or its PDF return `404`; the module does not guess the shop from the
request.

---

## 2. List: `/quince-offers/offers`

```http
GET /admin-api/quince-offers/offers?shopId=1&sinceId=0&limit=50&page=1
```

| Parameter | Meaning |
|---|---|
| `shopId` | required |
| `sinceId` | returns quotes with an `id` **greater** than this one; `0` or none means from the start |
| `limit` | 50 by default, 200 at most |
| `page` | 1 by default |

Quotes are ordered by `id`, oldest first. The cursor is the primary key, not a date, so
two quotes issued in the same second cannot be missed. **The response is a plain
array.** For the next poll take the `id` of the last quote on the page and pass it as
`sinceId`; that quote **will not come again** (the filter is strict, `>`, not `>=`). The
module marks nothing as "received"; the polling system remembers where it stopped.

---

## 3. Single quote: `/quince-offers/offers/{id}`

```http
GET /admin-api/quince-offers/offers/{id}?shopId=1
```

`404` when the `id` does not exist or belongs to another shop.

### 3.1 Response shape

The list returns an array of the same objects.

```json
{
  "id": 12,
  "shopId": 1,
  "langId": 1,
  "number": "OF/2026/12/0001",
  "issuedAt": "2026-12-04T10:42:11+01:00",
  "validUntil": "2026-12-18",
  "currency": "PLN",
  "buyer": {
    "customerId": 0,
    "email": "buyer@example.com",
    "name": "John Test",
    "phone": "+48 600 000 000",
    "partnerDomain": false,
    "newsletter": false
  },
  "items": [
    {
      "productId": 21,
      "productAttributeId": 0,
      "reference": "ABC-123",
      "name": "Oil drainer 80 l",
      "quantity": 1,
      "priceNet": 3643.2,
      "priceGross": 4481.14,
      "regularPriceNet": 3643.2,
      "regularPriceGross": 4481.14,
      "taxRate": 23,
      "discount": 0
    }
  ],
  "expert": {
    "contactId": 3,
    "name": "Mark Smith",
    "email": "mark.smith@example.com"
  },
  "totalNet": 3643.2,
  "totalGross": 4481.14,
  "pdfUrl": "https://shop.example.com/module/quince_offers/pdf?token=…"
}
```

| Field | Notes |
|---|---|
| `langId` | the customer's language when the quote was issued, which is the language to answer in |
| `number` | the number the shop gave the quote. The prefix is set by the shop; numbering restarts every month |
| `issuedAt` | ISO 8601 **with the offset of the shop server's time zone** |
| `validUntil` | a date without a time |
| `buyer.customerId` | `0` means a guest. The shop does not guess a guest's identity from the e-mail address; matching to an existing customer is up to the reading system |
| `buyer.name`, `buyer.phone` | what the customer typed in the form; empty when left blank |
| `buyer.partnerDomain` | the e-mail address belongs to a partner domain set up in the module, so the PDF carries that partner's logo. It is not a consent |
| `buyer.newsletter` | the state of the newsletter box in the form. It is the box only, without the version of the clause; the consent itself, with its version, is in [Quince CMP](https://github.com/quinceproject/quince_cmp) when that module is installed |
| `items[].productAttributeId` | always `0`: the quote form does not let the customer pick a combination |
| `items[].priceNet`, `priceGross` | the unit price the customer got in the quote, with a promotion if there was one |
| `items[].regularPriceNet`, `regularPriceGross` | the unit price without any reduction, frozen like the rest of the item. Equal to the price above when there was no promotion |
| `items[].discount` | the net difference between the two prices. A convenience field: the reading system can compute the discount itself from the two prices |
| `expert` | the shop's person who handles the quote, from [Quince Contacts](https://github.com/quinceproject/quince_contacts), chosen when the quote was issued: the expert of the products with the highest net value in it. `contactId` `0` means none: the shop has no Quince Contacts, or the quote was issued before 0.6.0. `email` is the address of the shop contact, which lets the reading system assign the quote to an employee |
| `pdfUrl` | the shop's own link to the file, with a key. Empty when the file could not be built. For a guest's quote the key is enough; for a signed-in customer's quote the link also needs that customer's session in the shop. Use section 4 to fetch the file without a session |
| `lead` | lead data for a CRM reporting to GA4, since 0.7.0; `null` for quotes issued before. `source` and `formType` are `offer`; `pageUrl` is the page the quote was sent from. The fields are described in [Quince Contacts API.md, section 5](https://github.com/quinceproject/quince_contacts/blob/main/API.md#5-the-lead-object), the shape is the same in both modules |

---

## 4. The PDF: `/quince-offers/offers/{id}/pdf`

```http
GET /admin-api/quince-offers/offers/{id}/pdf?shopId=1
```

Returns the file as binary `application/pdf`, not JSON, named after the quote number
(`OF-2026-12-0001.pdf`). Unlike `pdfUrl`, this endpoint does not need a session in the
shop: OAuth2 and `shopId` are the only checks.

`404` when the quote does not exist, belongs to another shop or has no file yet. A
missing file can be built again from the quote log in the back office.

---

## 5. Times and numbers

- Amounts are numbers, not strings. Unit prices and totals are stored as they were
  when the quote was issued; later price changes in the catalogue do not touch them.
- `issuedAt` carries an explicit offset, so it can be compared without knowing the
  shop's time zone.

---

## 6. The `quote.created` event

With [Quince Events](https://github.com/quinceproject/quince_events) installed and a
receiver set up there, every new quote is also sent as a signed webhook. The envelope
(type, shop, signature, retries) is described in the Quince Events README. The `data`
part carries enough to rebuild the quote without reading the shop:

```json
{
  "number": "OF/2026/12/0001",
  "issued_at": "2026-12-04 10:42:11",
  "valid_until": "2026-12-18",
  "currency": "PLN",
  "buyer": {
    "id_customer": 0,
    "email": "buyer@example.com",
    "name": "John Test",
    "phone": "+48 600 000 000",
    "partner_domain": false,
    "newsletter": false
  },
  "items": [
    {
      "id_product": 21,
      "reference": "ABC-123",
      "name": "Oil drainer 80 l",
      "quantity": 1,
      "price_net": 3643.2,
      "price_gross": 4481.14,
      "tax_rate": 23,
      "discount": 0
    }
  ],
  "total_net": 3643.2,
  "total_gross": 4481.14,
  "pdf_url": "https://shop.example.com/module/quince_offers/pdf?token=…"
}
```

`context.products` lists the product ids of the items. Note the differences from the
Admin API: the event uses `snake_case`, `issued_at` is the shop server's local time
without an offset, and it has no regular prices and no `expert`. For those, read the
quote through the API.

---

## 7. What the module does not do

- **No writing through the API.** Quotes cannot be created, changed or deleted through
  the Admin API; the only way in is the form on the product page.
- **No status.** The module does not know whether a quote was answered, won or lost.
  That belongs to the system that reads it.
- **No combinations.** A quote item is always the product itself, never a chosen
  combination.
