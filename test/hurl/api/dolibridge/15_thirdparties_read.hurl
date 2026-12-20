# test/hurl/api/dolibridge/15_thirdparties_read.hurl
# GET tests for the Dolibridge thirdparty read endpoints (list and single).
# Preconditions: the dolibridge module is deployed and enabled, and the
#   runner supplies hostnport, dolapikey, dolapikey_restricted and socid
#   variables. The harness setup script creates the thirdparty fixture
#   whose id is passed as {{socid}}.
# Run with (easiest through the harness):
#   test/docker/run.sh [dolibarr-image]
#
# STATUS: RUN IN CI. Verified live on Dolibarr 20.0.4 and 24.0.4 through
#   the docker harness of test/docker/. Every pin below was confirmed
#   against a real instance.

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
# A plain unknown name survives the core input filter on every version,
# so the 400 is deterministic.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/thirdparties?sortfield=bogus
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
GET http://{{hostnport}}/api/index.php/dolibridge/v1/thirdparties?sortfield=t.rowid;%20DROP%20TABLE%20llx_societe
DOLAPIKEY: {{dolapikey}}
HTTP *
[Asserts]
status >= 200
status < 500
body not contains "DROP TABLE"
body not contains "SQL"
body not contains "xdebug-error"

# Nonexistent thirdparty returns 404.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/thirdparties/999999999
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body contains "not found"
body not contains "xdebug-error"

# Unknown include on the single read is rejected too.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/thirdparties/{{socid}}?include=invoices
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "include"

# The list answers 200 with a data array and absolute paging URLs.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/thirdparties
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data" count >= 1
jsonpath "$.meta.paging.firstUrl" contains "/api/index.php/dolibridge/v1/thirdparties"
body not contains "xdebug-error"

# The single read answers 200 with the serialized thirdparty.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/thirdparties/{{socid}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.id" == {{socid}}
jsonpath "$.nom" == "Dolibridge CI Customer"
body not contains "xdebug-error"

# An API key without the thirdparty read right is rejected with 403.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/thirdparties
DOLAPIKEY: {{dolapikey_restricted}}
HTTP 403
[Asserts]
body contains "rights"
body not contains "xdebug-error"
