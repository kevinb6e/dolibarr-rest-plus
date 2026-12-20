# test/hurl/api/restplus/25_orders.hurl
# Tests for the Restplus order endpoints (list, read, create, update,
# delete, validate, close).
# Preconditions: the restplus module is deployed and enabled, the core
#   modCommande module is activated, and the runner supplies hostnport,
#   dolapikey, dolapikey_restricted, socid and runid variables. A
#   thirdparty with id {{socid}} must exist and be readable by the API
#   key user. The runid variable keeps idempotency keys unique across
#   reruns on a kept instance.
# Run with (easiest through the harness):
#   test/docker/run.sh [dolibarr-image]
#
# STATUS: RUN IN CI. Verified live on Dolibarr 20.0.4 through the docker
#   harness of test/docker/. Every pin below was confirmed against a real
#   instance, happy paths included.

# Unknown header field is rejected with a collected error list.
POST http://{{hostnport}}/api/index.php/restplus/v1/orders
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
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
POST http://{{hostnport}}/api/index.php/restplus/v1/orders
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "ref_client": "PO-1"
}
HTTP 400
[Asserts]
body contains "Validation failed"
body contains "socid"
body not contains "xdebug-error"

# Unknown line field is rejected.
POST http://{{hostnport}}/api/index.php/restplus/v1/orders
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "lines": [
    { "desc": "Line 1", "subprice": 100, "qty": 1, "tva_tx": 20, "bad_field": 1 }
  ]
}
HTTP 400
[Asserts]
body contains "Validation failed"
body contains "bad_field"
body not contains "xdebug-error"

# Money as float is rejected: minor units must be integers.
POST http://{{hostnport}}/api/index.php/restplus/v1/orders
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "lines": [
    { "desc": "Line 1", "subprice": 19.99, "qty": 1 }
  ]
}
HTTP 400
[Asserts]
body contains "Validation failed"
body contains "subprice"
body not contains "xdebug-error"

# Nonexistent thirdparty returns 404.
POST http://{{hostnport}}/api/index.php/restplus/v1/orders
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": 999999999
}
HTTP 404
[Asserts]
body contains "not found"
body not contains "xdebug-error"

# Happy path: one call creates the header and its lines atomically and
# returns the full resource with money in integer minor units.
POST http://{{hostnport}}/api/index.php/restplus/v1/orders
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "ref_client": "PO-{{runid}}",
  "lines": [
    { "desc": "Line 1", "subprice": 10000, "qty": 2, "tva_tx": 20 }
  ]
}
HTTP 201
[Captures]
orderid: jsonpath "$.id"
[Asserts]
jsonpath "$.id" exists
jsonpath "$.socid" == {{socid}}
jsonpath "$.status" == 0
jsonpath "$.ref_client" == "PO-{{runid}}"
jsonpath "$.total_ht" == 20000
jsonpath "$.total_tva" == 4000
jsonpath "$.total_ttc" == 24000
jsonpath "$.lines" count == 1
jsonpath "$.lines[0].desc" == "Line 1"
jsonpath "$.lines[0].subprice" == 10000
jsonpath "$.lines[0].total_ttc" == 24000
jsonpath "$.date_commande" matches "^\\d{4}-\\d{2}-\\d{2}T"
body not contains "xdebug-error"
body not contains "Warning:"

# The single read answers 200 with the serialized resource, lines on demand.
GET http://{{hostnport}}/api/index.php/restplus/v1/orders/{{orderid}}?include=lines,thirdparty
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.id" == {{orderid}}
jsonpath "$.socid" == {{socid}}
jsonpath "$.lines" count == 1
jsonpath "$.thirdparty.id" == {{socid}}
body not contains "xdebug-error"

# Without include, the lines stay out of the response.
GET http://{{hostnport}}/api/index.php/restplus/v1/orders/{{orderid}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.id" == {{orderid}}
jsonpath "$.lines" not exists
body not contains "xdebug-error"

# The list answers 200 with a data array and absolute paging URLs.
GET http://{{hostnport}}/api/index.php/restplus/v1/orders
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data" count >= 1
jsonpath "$.meta.paging.total" >= 1
jsonpath "$.meta.paging.firstUrl" contains "/api/index.php/restplus/v1/orders"
jsonpath "$.data[0].id" exists
jsonpath "$.data[0].total_ttc" exists
body not contains "xdebug-error"

# The status filter accepts the bridge vocabulary.
GET http://{{hostnport}}/api/index.php/restplus/v1/orders?status=draft
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.data" count >= 1
body not contains "xdebug-error"

# Unknown status value is rejected, not silently ignored.
GET http://{{hostnport}}/api/index.php/restplus/v1/orders?status=bogus
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "status"
body not contains "xdebug-error"

# Sortfield outside the whitelist is rejected before it reaches SQL.
GET http://{{hostnport}}/api/index.php/restplus/v1/orders?sortfield=bogus
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "sortfield"

# Unknown include relationship is rejected, not silently dropped.
GET http://{{hostnport}}/api/index.php/restplus/v1/orders?include=lines,linez
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "include"
body contains "linez"

# Update: header field change plus wholesale line replacement on a draft.
PUT http://{{hostnport}}/api/index.php/restplus/v1/orders/{{orderid}}
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "note_public": "Updated by CI",
  "lines": [
    { "desc": "Replaced line", "subprice": 5000, "qty": 1, "tva_tx": 20 }
  ]
}
HTTP 200
[Asserts]
jsonpath "$.id" == {{orderid}}
jsonpath "$.note_public" == "Updated by CI"
jsonpath "$.lines" count == 1
jsonpath "$.lines[0].desc" == "Replaced line"
jsonpath "$.total_ht" == 5000
jsonpath "$.total_ttc" == 6000
body not contains "xdebug-error"

# Update with an unknown field is rejected.
PUT http://{{hostnport}}/api/index.php/restplus/v1/orders/{{orderid}}
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "unknown_field_xyz": 1
}
HTTP 400
[Asserts]
body contains "Validation failed"
body contains "unknown_field_xyz"

# Validate: the draft becomes validated and keeps its lines.
POST http://{{hostnport}}/api/index.php/restplus/v1/orders/{{orderid}}/validate
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.id" == {{orderid}}
jsonpath "$.status" == 1
jsonpath "$.lines" count == 1
body not contains "xdebug-error"

# Validating again answers the current resource, safe to retry.
POST http://{{hostnport}}/api/index.php/restplus/v1/orders/{{orderid}}/validate
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.status" == 1

# Close: the validated order becomes closed.
POST http://{{hostnport}}/api/index.php/restplus/v1/orders/{{orderid}}/close
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.id" == {{orderid}}
jsonpath "$.status" == 3
body not contains "xdebug-error"

# Unknown order id returns 404 on every single order route.
GET http://{{hostnport}}/api/index.php/restplus/v1/orders/999999999
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body contains "not found"
body not contains "xdebug-error"

PUT http://{{hostnport}}/api/index.php/restplus/v1/orders/999999999
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "note_public": "Nope"
}
HTTP 404
[Asserts]
body not contains "xdebug-error"

DELETE http://{{hostnport}}/api/index.php/restplus/v1/orders/999999999
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body not contains "xdebug-error"

POST http://{{hostnport}}/api/index.php/restplus/v1/orders/999999999/validate
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body not contains "xdebug-error"

POST http://{{hostnport}}/api/index.php/restplus/v1/orders/999999999/close
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body not contains "xdebug-error"

# Delete: a fresh draft order is removed with its lines.
POST http://{{hostnport}}/api/index.php/restplus/v1/orders
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "lines": [
    { "desc": "To delete", "subprice": 1000, "qty": 1 }
  ]
}
HTTP 201
[Captures]
deleteid: jsonpath "$.id"

DELETE http://{{hostnport}}/api/index.php/restplus/v1/orders/{{deleteid}}
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.id" == {{deleteid}}
jsonpath "$.deleted" == true
body not contains "xdebug-error"

GET http://{{hostnport}}/api/index.php/restplus/v1/orders/{{deleteid}}
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body contains "not found"

# Atomicity: a rejected line leaves no partial order behind. The list
# total must not move across the failed create.
GET http://{{hostnport}}/api/index.php/restplus/v1/orders
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Captures]
total_before: jsonpath "$.meta.paging.total"

POST http://{{hostnport}}/api/index.php/restplus/v1/orders
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "lines": [
    { "desc": "Good line", "subprice": 1000, "qty": 1 },
    { "desc": "Bad line", "subprice": 1000, "qty": 1, "bad_field": 1 }
  ]
}
HTTP 400
[Asserts]
body contains "bad_field"

GET http://{{hostnport}}/api/index.php/restplus/v1/orders
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
jsonpath "$.meta.paging.total" == {{total_before}}

# Idempotency: the first request with a key creates, a retry with the
# same key and payload replays the stored response.
POST http://{{hostnport}}/api/index.php/restplus/v1/orders
DOLAPIKEY: {{dolapikey}}
Idempotency-Key: ci-{{runid}}-order-replay
Content-Type: application/json
{
  "socid": {{socid}},
  "lines": [
    { "desc": "Idempotent line", "subprice": 5000, "qty": 1 }
  ]
}
HTTP 201
[Captures]
idem_id: jsonpath "$.id"
[Asserts]
jsonpath "$.total_ht" == 5000

POST http://{{hostnport}}/api/index.php/restplus/v1/orders
DOLAPIKEY: {{dolapikey}}
Idempotency-Key: ci-{{runid}}-order-replay
Content-Type: application/json
{
  "socid": {{socid}},
  "lines": [
    { "desc": "Idempotent line", "subprice": 5000, "qty": 1 }
  ]
}
HTTP 201
[Asserts]
header "X-Restplus-Idempotent-Replay" == "true"
jsonpath "$.id" == {{idem_id}}
jsonpath "$.total_ht" == 5000

# Idempotency: the same key with a different payload is rejected.
POST http://{{hostnport}}/api/index.php/restplus/v1/orders
DOLAPIKEY: {{dolapikey}}
Idempotency-Key: ci-{{runid}}-order-replay
Content-Type: application/json
{
  "socid": {{socid}},
  "lines": [
    { "desc": "Different payload", "subprice": 9999, "qty": 1 }
  ]
}
HTTP 422
[Asserts]
body contains "Idempotency"
body not contains "xdebug-error"

# No API key at all is rejected with 401.
GET http://{{hostnport}}/api/index.php/restplus/v1/orders
HTTP 401
[Asserts]
body not contains "xdebug-error"

# An API key without the commande rights is rejected with 403.
GET http://{{hostnport}}/api/index.php/restplus/v1/orders
DOLAPIKEY: {{dolapikey_restricted}}
HTTP 403
[Asserts]
body contains "rights"
body not contains "xdebug-error"

POST http://{{hostnport}}/api/index.php/restplus/v1/orders
DOLAPIKEY: {{dolapikey_restricted}}
Content-Type: application/json
{
  "socid": {{socid}}
}
HTTP 403
[Asserts]
body contains "rights"
body not contains "xdebug-error"
