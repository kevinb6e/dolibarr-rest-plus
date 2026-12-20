# test/hurl/api/restplus/15_invoices_read.hurl
# GET tests for the Restplus invoice read endpoints (list and single).
# Preconditions: the restplus module is deployed and enabled, and the
#   runner supplies hostnport, dolapikey, dolapikey_restricted and
#   invoiceid variables. The harness setup script creates the invoice
#   fixture whose id is passed as {{invoiceid}}.
# Run with (easiest through the harness):
#   test/docker/run.sh [dolibarr-image]
#
# STATUS: RUN IN CI. Verified live on Dolibarr 20.0.4 and 24.0.4 through
#   the docker harness of test/docker/. Every pin below was confirmed
#   against a real instance.

# Unknown status value is rejected, not silently ignored.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices?status=bogus
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "status"
body not contains "xdebug-error"
body not contains "Warning:"
body not contains "Notice:"

# Core vocabulary (unpaid) is rejected. The bridge says validated.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices?status=unpaid
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "status"

# Sortfield outside the whitelist is rejected before it reaches SQL.
# A plain unknown name survives the core input filter on every version,
# so the 400 is deterministic.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices?sortfield=bogus
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "sortfield"

# A sortfield carrying SQL never reaches SQL. Core 24.0 empties any
# sortfield holding characters outside aZ09comma before the module sees
# it, so the answer there is 200 with the default sort. Older core
# passes the raw value to the whitelist check, which answers 400. Both
# behaviors neutralize the injection, so the pin asserts the property
# and not one exact status.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices?sortfield=t.rowid;%20DROP%20TABLE%20llx_facture
DOLAPIKEY: {{dolapikey}}
HTTP *
[Asserts]
status >= 200
status < 500
body not contains "DROP TABLE"
body not contains "SQL"
body not contains "xdebug-error"

# Sortorder outside ASC/DESC is rejected.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices?sortorder=sideways
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "sortorder"

# Unknown include relationship is rejected, not silently dropped.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices?include=lines,linez
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "include"
body contains "linez"

# Nonexistent invoice returns 404.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices/999999999
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body contains "not found"
body not contains "xdebug-error"

# Unknown include on the single read is rejected too. The fixture invoice
# exists, so the 400 comes from the include validation, not from a miss.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices/{{invoiceid}}?include=pdf
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "include"

# The list answers 200 with a data array and absolute paging URLs.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data" count >= 1
jsonpath "$.meta.paging.total" >= 1
jsonpath "$.meta.paging.firstUrl" contains "/api/index.php/restplus/v1/invoices"
jsonpath "$.data[0].id" exists
jsonpath "$.data[0].total_ttc" exists
body not contains "xdebug-error"

# The single read answers 200 with the serialized resource.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices/{{invoiceid}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.id" == {{invoiceid}}
jsonpath "$.socid" == {{socid}}
jsonpath "$.date" matches "^\\d{4}-\\d{2}-\\d{2}T"
body not contains "xdebug-error"

# No API key at all is rejected with 401.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices
HTTP 401
[Asserts]
body not contains "xdebug-error"

# An API key without the facture read right is rejected with 403.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices
DOLAPIKEY: {{dolapikey_restricted}}
HTTP 403
[Asserts]
body contains "rights"
body not contains "xdebug-error"

# The ref_ext filter matches exactly. The setup fixture carries
# ref_ext RESTPLUS-CI-EXT-001.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices?ref_ext=RESTPLUS-CI-EXT-001
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data" count >= 1
jsonpath "$.data[0].ref_ext" == "RESTPLUS-CI-EXT-001"
body not contains "xdebug-error"

# Surrounding spaces are trimmed before the match.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices?ref_ext=%20RESTPLUS-CI-EXT-001%20
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data" count >= 1

# A zero match answers 200 with an empty data array, not an error.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices?ref_ext=NO-SUCH-REF
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data" count == 0

# The ref_ext filter combines with status and thirdparty_id using AND.
# The fixture invoice is a draft on the fixture thirdparty.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices?ref_ext=RESTPLUS-CI-EXT-001&status=draft&thirdparty_id={{socid}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data" count >= 1

# Contradicting combined filters return zero rows, not an error.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices?ref_ext=RESTPLUS-CI-EXT-001&status=paid
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data" count == 0

# Array input is rejected with 400 on the raw input, like every single
# value parameter.
GET http://{{hostnport}}/api/index.php/restplus/v1/invoices?ref_ext%5B%5D=x
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "ref_ext"
body not contains "xdebug-error"
body not contains "TypeError"
