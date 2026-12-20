# test/hurl/api/dolibridge/15_thirdparties_read.hurl
# GET tests for the Dolibridge thirdparty read endpoints (list and single).
# Preconditions: the dolibridge module is deployed and enabled, and the
#   runner supplies hostnport and dolapikey variables.
# Run with:
#   hurl --variable hostnport=127.0.0.1:8080 --variable dolapikey=<key> \
#     --test test/hurl/api/dolibridge/15_thirdparties_read.hurl
#
# STATUS: NOT RUN. No live Dolibarr instance was available when this file
#   was written. The 400/404 pins follow directly from the endpoint code.
#   200 pins are deliberately absent until someone confirms them against a
#   live instance.

# Unknown status value is rejected, not silently ignored.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/thirdparties?status=bogus
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "status"
body not contains "xdebug-error"
body not contains "Warning:"
body not contains "Notice:"

# The list supports no include. contacts would cost one query per row.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/thirdparties?include=contacts
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "include"

# Sortfield outside the whitelist is rejected before it reaches SQL.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/thirdparties?sortfield=t.rowid;%20DROP%20TABLE%20llx_societe
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "sortfield"

# Nonexistent thirdparty returns 404.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/thirdparties/999999999
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body contains "not found"
body not contains "xdebug-error"

# Unknown include on the single read is rejected too.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/thirdparties/1?include=invoices
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "include"

# TODO after first live run: pin 200 list shape (data array, meta.paging with
#   absolute navigation URLs), pin include=contacts embedding on the single
#   read, pin 403 for an API key without societe->lire.
