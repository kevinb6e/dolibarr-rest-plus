# test/hurl/api/dolibridge/20_recurring_invoices.hurl
# Tests for the Dolibridge recurring invoice endpoints.
# Preconditions: the dolibridge module is deployed and enabled, and the
#   runner supplies hostnport and dolapikey variables. A thirdparty with
#   id {{socid}} must exist and be readable by the API key user.
# Run with:
#   hurl --variable hostnport=127.0.0.1:8080 --variable dolapikey=<key> \
#     --variable socid=1 --test test/hurl/api/dolibridge/20_recurring_invoices.hurl
#
# STATUS: NOT RUN. No live Dolibarr instance was available when this file
#   was written. The 400 pins follow directly from the endpoint code.
#   201/403/404 pins are deliberately absent until someone confirms them
#   against a live instance.

# Unknown header field is rejected with a collected error list.
POST http://{{hostnport}}/api/index.php/dolibridge/v1/recurring-invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "title": "Monthly retainer",
  "unknown_field_xyz": "should be rejected"
}
HTTP 400
[Asserts]
body contains "Validation failed"
body contains "unknown_field_xyz"
body not contains "xdebug-error"
body not contains "Warning:"
body not contains "Notice:"

# Missing required title is rejected.
POST http://{{hostnport}}/api/index.php/dolibridge/v1/recurring-invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}}
}
HTTP 400
[Asserts]
body contains "Validation failed"
body contains "title"
body not contains "xdebug-error"

# Missing required socid is rejected.
POST http://{{hostnport}}/api/index.php/dolibridge/v1/recurring-invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "title": "Monthly retainer"
}
HTTP 400
[Asserts]
body contains "Validation failed"
body contains "socid"
body not contains "xdebug-error"

# Frequency without unit is rejected, like core setFrequencyAndUnit.
POST http://{{hostnport}}/api/index.php/dolibridge/v1/recurring-invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "title": "Monthly retainer",
  "frequency": 1
}
HTTP 400
[Asserts]
body contains "Validation failed"
body contains "unit_frequency"
body not contains "xdebug-error"

# Unknown line field is rejected.
POST http://{{hostnport}}/api/index.php/dolibridge/v1/recurring-invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "title": "Monthly retainer",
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
POST http://{{hostnport}}/api/index.php/dolibridge/v1/recurring-invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": {{socid}},
  "title": "Monthly retainer",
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
POST http://{{hostnport}}/api/index.php/dolibridge/v1/recurring-invoices
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "socid": 999999999,
  "title": "Monthly retainer"
}
HTTP 404
[Asserts]
body contains "not found"
body not contains "xdebug-error"

# Unknown recurring invoice id returns 404 on GET, PUT and DELETE.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/recurring-invoices/999999999
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body not contains "xdebug-error"

PUT http://{{hostnport}}/api/index.php/dolibridge/v1/recurring-invoices/999999999
DOLAPIKEY: {{dolapikey}}
Content-Type: application/json
{
  "title": "Nope"
}
HTTP 404
[Asserts]
body not contains "xdebug-error"

DELETE http://{{hostnport}}/api/index.php/dolibridge/v1/recurring-invoices/999999999
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body not contains "xdebug-error"

# Bad status filter on the list returns 400.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/recurring-invoices?status=bogus
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "status"
body not contains "xdebug-error"

# TODO after first live run: pin 201 with full serialized resource including
#   lines array, integer minor units for money fields, frequency and
#   unit_frequency echoed back, and the Idempotency-Key replay header.
#   Pin 403 for API key without facture->creer right.
#   Pin the full lifecycle: POST create, GET one, GET list, PUT update,
#   DELETE, then GET one returns 404.
