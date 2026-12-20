# test/hurl/api/dolibridge/15_invoices_read.hurl
# GET tests for the Dolibridge invoice read endpoints (list and single).
# Preconditions: the dolibridge module is deployed and enabled, and the
#   runner supplies hostnport and dolapikey variables.
# Run with:
#   hurl --variable hostnport=127.0.0.1:8080 --variable dolapikey=<key> \
#     --test test/hurl/api/dolibridge/15_invoices_read.hurl
#
# STATUS: NOT RUN. No live Dolibarr instance was available when this file
#   was written. The 400/404 pins follow directly from the endpoint code.
#   200 pins are deliberately absent until someone confirms them against a
#   live instance.

# Unknown status value is rejected, not silently ignored.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/invoices?status=bogus
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "status"
body not contains "xdebug-error"
body not contains "Warning:"
body not contains "Notice:"

# Core vocabulary (unpaid) is rejected. The bridge says validated.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/invoices?status=unpaid
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "status"

# Sortfield outside the whitelist is rejected before it reaches SQL.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/invoices?sortfield=t.rowid;%20DROP%20TABLE%20llx_facture
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "sortfield"

# Sortorder outside ASC/DESC is rejected.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/invoices?sortorder=sideways
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "sortorder"

# Unknown include relationship is rejected, not silently dropped.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/invoices?include=lines,linez
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "include"
body contains "linez"

# Nonexistent invoice returns 404.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/invoices/999999999
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body contains "not found"
body not contains "xdebug-error"

# Unknown include on the single read is rejected too.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/invoices/1?include=pdf
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "include"

# TODO after first live run: pin 200 list shape (data array, meta.paging with
#   firstUrl/previousUrl/nextUrl/lastUrl absolute URLs preserving the query
#   params), pin include=lines,thirdparty embedding, pin integer minor units
#   for money fields, pin 403 for an API key without facture->lire.
