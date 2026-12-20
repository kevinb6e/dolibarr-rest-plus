# test/hurl/api/dolibridge/05_invoices_create.hurl
# POST tests for the Dolibridge invoice create-with-lines endpoint.
# Preconditions: the dolibridge module is deployed and enabled, and the
#   runner supplies hostnport, dolapikey, dolapikey_restricted, socid and
#   runid variables. A thirdparty with id {{socid}} must exist and be
#   readable by the API key user. The runid variable keeps idempotency
#   keys unique across reruns on a kept instance.
# Run with (easiest through the harness):
#   test/docker/run.sh [dolibarr-image]
#
# STATUS: RUN IN CI. Verified live on Dolibarr 20.0.4 and 24.0.4 through
#   the docker harness of test/docker/. Every pin below was confirmed
#   against a real instance.

# Unknown header field is rejected with a collected error list.
POST http://{{hostnport}}/api/index.php/dolibridge/v1/invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "type": 0,
  "unknown_field_xyz": "should be rejected"
}
HTTP 400
[Asserts]
body contains "Validation failed"
body contains "unknown_field_xyz"
body not contains "xdebug-error"
body not contains "Warning:"
body not contains "Notice:"

# Missing required socid is rejected.
POST http://{{hostnport}}/api/index.php/dolibridge/v1/invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "type": 0
}
HTTP 400
[Asserts]
body contains "Validation failed"
body contains "socid"
body not contains "xdebug-error"

# Unknown line field is rejected.
POST http://{{hostnport}}/api/index.php/dolibridge/v1/invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "type": 0,
  "lines": [
    { "desc": "Line 1", "subprice": 100, "qty": 1, "tva_tx": 20, "bad_field": 1 }
  ]
}
HTTP 400
[Asserts]
body contains "Validation failed"
body contains "bad_field"
body not contains "xdebug-error"

# Nonexistent thirdparty returns 404.
POST http://{{hostnport}}/api/index.php/dolibridge/v1/invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": 999999999,
  "type": 0
}
HTTP 404
[Asserts]
body contains "not found"
body not contains "xdebug-error"

# Happy path: one call creates the header and its lines atomically and
# returns the full resource with money in integer minor units.
POST http://{{hostnport}}/api/index.php/dolibridge/v1/invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "type": 0,
  "lines": [
    { "desc": "Line 1", "subprice": 10000, "qty": 2, "tva_tx": 20 }
  ]
}
HTTP 201
[Asserts]
jsonpath "$.id" exists
jsonpath "$.socid" == {{socid}}
jsonpath "$.total_ht" == 20000
jsonpath "$.total_tva" == 4000
jsonpath "$.total_ttc" == 24000
jsonpath "$.lines" count == 1
jsonpath "$.lines[0].desc" == "Line 1"
jsonpath "$.lines[0].subprice" == 10000
jsonpath "$.lines[0].total_ttc" == 24000
jsonpath "$.date" matches "^\\d{4}-\\d{2}-\\d{2}T"
body not contains "xdebug-error"
body not contains "Warning:"

# Atomicity: a rejected line leaves no partial invoice behind. The list
# total must not move across the failed create.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/invoices
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Captures]
total_before: jsonpath "$.meta.paging.total"

POST http://{{hostnport}}/api/index.php/dolibridge/v1/invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "type": 0,
  "lines": [
    { "desc": "Good line", "subprice": 1000, "qty": 1 },
    { "desc": "Bad line", "subprice": 1000, "qty": 1, "bad_field": 1 }
  ]
}
HTTP 400
[Asserts]
body contains "bad_field"

GET http://{{hostnport}}/api/index.php/dolibridge/v1/invoices
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.meta.paging.total" == {{total_before}}

# Idempotency: the first request with a key creates, a retry with the
# same key and payload replays the stored response.
POST http://{{hostnport}}/api/index.php/dolibridge/v1/invoices
DOLAPIKEY: {{dolapikey}}
Idempotency-Key: ci-{{runid}}-replay
Content-Type: application/json
{
  "socid": {{socid}},
  "type": 0,
  "lines": [
    { "desc": "Idempotent line", "subprice": 5000, "qty": 1 }
  ]
}
HTTP 201
[Captures]
idem_id: jsonpath "$.id"
[Asserts]
jsonpath "$.total_ht" == 5000

POST http://{{hostnport}}/api/index.php/dolibridge/v1/invoices
DOLAPIKEY: {{dolapikey}}
Idempotency-Key: ci-{{runid}}-replay
Content-Type: application/json
{
  "socid": {{socid}},
  "type": 0,
  "lines": [
    { "desc": "Idempotent line", "subprice": 5000, "qty": 1 }
  ]
}
HTTP 201
[Asserts]
header "X-Dolibridge-Idempotent-Replay" == "true"
jsonpath "$.id" == {{idem_id}}
jsonpath "$.total_ht" == 5000

# Idempotency: the same key with a different payload is rejected.
POST http://{{hostnport}}/api/index.php/dolibridge/v1/invoices
DOLAPIKEY: {{dolapikey}}
Idempotency-Key: ci-{{runid}}-replay
Content-Type: application/json
{
  "socid": {{socid}},
  "type": 0,
  "lines": [
    { "desc": "Different payload", "subprice": 9999, "qty": 1 }
  ]
}
HTTP 422
[Asserts]
body contains "Idempotency"
body not contains "xdebug-error"

# An API key without the facture create right is rejected with 403.
POST http://{{hostnport}}/api/index.php/dolibridge/v1/invoices
DOLAPIKEY: {{dolapikey_restricted}}
Content-Type: application/json
{
  "socid": {{socid}},
  "type": 0
}
HTTP 403
[Asserts]
body contains "rights"
body not contains "xdebug-error"
