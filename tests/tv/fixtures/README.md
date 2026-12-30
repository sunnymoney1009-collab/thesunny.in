# Fake Tally answers for the TVIEW connector tests

Invented data only: the company "Sample Traders Pvt Ltd" (books from 1-Dec-2026) and the customers
"Shree Ganesh Enterprises", "राम ट्रेडर्स" and "Om Sai Distributors". All files are UTF-8 without a BOM.

The server builds every Tally request (`demos/tview/app/includes/tally.php`). A fake Tally answers a request
by searching its text for markers. Rules are tried in order and the first rule whose markers all appear
wins. `map.json` holds the same rules for code (an array of `{file, all: [markers]}`). If no rule matches,
the answer is `empty.xml` (`<ENVELOPE></ENVELOPE>`).

| # | Markers (all must be in the request text) | File | Request builder → server `post` type |
|---|---|---|---|
| 1 | `<ID>TVCompanyList</ID>` | `companies.xml` | `tally_req_companies()` → `hello` |
| 2 | `<ID>TVCompanyInfo</ID>` + `GSTREGISTRATIONNUMBER` | `company_info_gst.xml` | `tally_req_company_info('gst')` → `company_info` (part gst) |
| 3 | `<ID>TVCompanyInfo</ID>` + `TVFORMALNAME` | `company_info_name.xml` | `tally_req_company_info('name')` → `company_info` (part name) |
| 4 | `<ID>TVCompanyInfo</ID>` | `company_info_basic.xml` | `tally_req_company_info('basic')` → `company_info` (part basic) |
| 5 | `<REPORTNAME>List of Accounts</REPORTNAME>` + `<ACCOUNTTYPE>Groups</ACCOUNTTYPE>` | `groups.xml` | `tally_req_list(.., 'Groups')` → `masters` (part groups) |
| 6 | `<REPORTNAME>List of Accounts</REPORTNAME>` + `<ACCOUNTTYPE>Voucher Types</ACCOUNTTYPE>` | `vouchertypes.xml` | `tally_req_list(.., 'Voucher Types')` → `masters` (part vouchertypes) |
| 7 | `<REPORTNAME>List of Accounts</REPORTNAME>` + `<ACCOUNTTYPE>Ledgers</ACCOUNTTYPE>` | `ledgers.xml` | `tally_req_list(.., 'Ledgers')` → `masters` (part ledgers) |
| 8 | `<REPORTNAME>List of Accounts</REPORTNAME>` + `<ACCOUNTTYPE>Stock Items</ACCOUNTTYPE>` | `stock_items.xml` | `tally_req_list(.., 'Stock Items')` → `inventory` (part items) |
| 9 | `<ID>TVSellerGstin</ID>` | `seller_gstin.xml` | `tally_req_seller_gstin()` → `seller_gstin` |
| 10 | `<ID>TVStockClosing</ID>` | `stock_closing.xml` | `tally_req_stock_closing()` → `inventory` (parts closing and snap) |
| 11 | `<ID>TVVouchers</ID>` | `daybook.xml` | `tally_req_vouchers_variant('C'/'D')` → `vouchers` and `probe` |
| 12 | `<REPORTNAME>Day Book</REPORTNAME>` | `daybook.xml` | `tally_req_vouchers_variant('A'/'B')` → `probe` |

Rule 4 must come after rules 2 and 3, because all three requests carry `<ID>TVCompanyInfo</ID>`.

The same `daybook.xml` answers every monthly voucher request. The server keeps only the vouchers inside
each job's date range, so the four vouchers are stored once, from the December 2026 job:

- 3 sales, `ST/001` to `ST/003`: ₹ 11,800 + ₹ 5,900 + ₹ 2,360 = ₹ 20,060;
- 1 receipt, `RC/001`: ₹ 5,000 from Shree Ganesh Enterprises against `ST/001`.

`राम ट्रेडर्स` and the narrations with `₹` check that non-ASCII text arrives byte-exact.

The `finish` job has an empty `request` and is never sent to Tally.
