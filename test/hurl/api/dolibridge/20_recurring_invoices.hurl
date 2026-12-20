# test/hurl/api/dolibridge/20_recurring_invoices.hurl
# Tests for the Dolibridge recurring invoice endpoints.
# Preconditions: the dolibridge module is deployed and enabled, and the
#   runner supplies hostnport, dolapikey and socid variables. A thirdparty
#   with id {{socid}} must exist and be readable by the API key user.
# Run with (easiest through the harness):
#   test/docker/run.sh [dolibarr-image]
#
# STATUS: RUN IN CI. The 400/404 pins below are verified live on
#   Dolibarr 20.0.4 and 24.0.4 through the docker harness of test/docker/.
#   The 201 create pin is absent on purpose: the create insert targets
#   columns that only exist after 20.0 (rule_for_lines_dates,
#   fk_societe_rib), so the happy path fails on the oldest supported
#   version. Tracked in issue #16.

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

# TODO once the 20.0 recurring create issue is fixed: pin 201 with full
#   serialized resource including lines array, integer minor units for
#   money fields, frequency and unit_frequency echoed back, and the
#   Idempotency-Key replay header. Pin 403 for an API key without
#   facture->creer right. Pin the full lifecycle: POST create, GET one,
#   GET list, PUT update, DELETE, then GET one returns 404.
